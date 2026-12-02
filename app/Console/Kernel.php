<?php

namespace App\Console;

use App\Jobs\DeleteOldFaxes;
use App\Models\DefaultSettings;
use App\Jobs\DeleteOldEmailLogs;
use App\Jobs\ProcessWakeupCalls;
use App\Jobs\DeleteOldVoicemails;
use App\Jobs\DeleteOldCallRecordings;
use App\Jobs\DeleteOldTranscriptions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Process;
use Illuminate\Console\Scheduling\Schedule;
use Spatie\WebhookClient\Models\WebhookCall;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

class Kernel extends ConsoleKernel
{
    /**
     * Define the application's command schedule.
     *
     * @param  \Illuminate\Console\Scheduling\Schedule  $schedule
     * @return void
     */
    protected function schedule(Schedule $schedule)
    {
        // Cache the job settings for 2 minutes (120 seconds)
        $jobSettings = Cache::remember('scheduled_jobs_settings', 120, function () {
            return DefaultSettings::where('default_setting_category', 'scheduled_jobs')
                ->where('default_setting_enabled', true)
                ->pluck('default_setting_value', 'default_setting_subcategory')
                ->toArray();
        });

        $scheduledJobsTimezone = $this->getScheduledJobsTimezone($jobSettings);
        $s3UploadTime = $this->getScheduledJobTime($jobSettings, 's3_upload_calls_time', '01:00');
        $backupTime = $this->getScheduledJobTime($jobSettings, 'backup_time', '02:00');

        // Nightly S3 archive sweeper (catches anything the per-call queue missed)
        if (
            isset($jobSettings['s3_upload_calls_' . $this->getMacAddress()])
            && $jobSettings['s3_upload_calls_' . $this->getMacAddress()] === "true"
        ) {
            $schedule->command('fs:upload-call-recordings-to-s3-storage')
                ->dailyAt($s3UploadTime)
                ->timezone($scheduledJobsTimezone);
        }

        if (isset($jobSettings['backup']) && $jobSettings['backup'] === "true") {
            $schedule->command('app:backup')
                ->dailyAt($backupTime)
                ->timezone($scheduledJobsTimezone);
        }

        // Clear the export directory
        if (isset($jobSettings['clear_export_directory']) && $jobSettings['clear_export_directory'] === "true") {
            $schedule->command('storage:clear-export-directory')->daily();
        }

        // Horizon snapshot
        if (isset($jobSettings['horizon_snapshot']) && $jobSettings['horizon_snapshot'] === "true") {
            $schedule->command('horizon:snapshot')->everyFiveMinutes();
        }

        // Horizon check status
        if (isset($jobSettings['horizon_check_status']) && $jobSettings['horizon_check_status'] === "true") {
            $schedule->command('horizon:check-status')->everyTenMinutes();
        }

        // Clear Redis cache
        if (isset($jobSettings['cache_prune_stale_tags']) && $jobSettings['cache_prune_stale_tags'] === "true") {
            $schedule->command('cache:prune-stale-tags')->hourly();
        }

        // Delete Webhooks
        if (isset($jobSettings['prune_old_webhook_requests']) && $jobSettings['prune_old_webhook_requests'] === "true") {
            $schedule->command('model:prune', [
                '--model' => [WebhookCall::class],
            ])->daily();
        }

        // Check fax service status
        if (isset($jobSettings['check_fax_service_status']) && $jobSettings['check_fax_service_status'] === "true") {
            $schedule->job(new \App\Jobs\CheckFaxServiceStatus())->everyThirtyMinutes();
        }

        // Find stale Ringotel users
        if (isset($jobSettings['audit_stale_ringotel_users']) && $jobSettings['audit_stale_ringotel_users'] === "true") {
            $schedule->job(new \App\Jobs\AuditStaleRingotelUsers())->monthlyOn(1, '00:00');
        }

        // Process scheduled jobs
        if (isset($jobSettings['wake_up_calls']) && $jobSettings['wake_up_calls'] === "true") {
            $schedule->job(new ProcessWakeupCalls())->everyMinute();
        }

        // Queue per-call S3 archive jobs for archive-enabled domains (runs on
        // both nodes; the claim row decides which one takes each file)
        if (isset($jobSettings['recording_archive']) && $jobSettings['recording_archive'] === "true") {
            $schedule->command('recordings:dispatch-archives')->everyMinute()->withoutOverlapping();
        }

        // Dispatch call recording webhooks for enabled domains
        if (isset($jobSettings['recording_webhooks']) && $jobSettings['recording_webhooks'] === "true") {
            $schedule->command('webhooks:dispatch-recordings')->everyMinute();
        }

        // Rate recent outbound CDRs against the tariff tables
        if (isset($jobSettings['cdr_rating']) && $jobSettings['cdr_rating'] === "true") {
            $schedule->command('cdr:rate')->everyFiveMinutes()->withoutOverlapping();
        }

        // Dispatch cdr.finalized webhooks for subscribed domains
        if (isset($jobSettings['cdr_webhooks']) && $jobSettings['cdr_webhooks'] === "true") {
            $schedule->command('webhooks:dispatch-cdr-events')->everyMinute();
        }

        // Every PBX: drop FusionPBX cache files older than the latest DB change,
        // so eu1 doesn't keep serving a copy cached before lon1 changed it (voxragtm#194).
        $schedule->command('voxra:expire-stale-cache')->everyMinute()->withoutOverlapping();

        // Outbound caller ID: patch the stock OUTBOUND_CALLER_ID dialplan of any
        // domain that still has it, so no domain calls out withheld. Domain
        // creation runs this too; this catches a domain whose stock dialplans
        // were written after its outbound route. No-op once all are patched.
        $schedule->command('pbx:fix-outbound-cid')->everyFiveMinutes()->withoutOverlapping();

        // Voxra call-audio retention (voxragtm#83): PBX recordings, voicemail
        // audio and Telnyx AI recordings/conversations for Voxra tenants older
        // than services.voxra.recording_retention_days (10). Always on — it's what the privacy policy promises —
        // and scoped to Voxra domains only. Runs on each node for its own
        // files; Telnyx deletes are idempotent (404 = already gone).
        $schedule->command('voxra:purge-media', ['--days' => (int) config('services.voxra.recording_retention_days', 10)])
            ->dailyAt('03:15')
            ->timezone('Europe/London')
            ->withoutOverlapping();

        // Shared Voxra TTS prompts (voxragtm#157/#173) on every node: the
        // owner-call recording announcement and the suspended-number message
        // are generated where the provision call ran; this fills in the rest.
        // Also restores each Voxra Line voicemail greeting WAV (voxragtm#162):
        // voicemail storage is node-local too.
        $schedule->command('voxra:ensure-prompts')
            ->hourly()
            ->withoutOverlapping();

        if (isset($jobSettings['delete_old_faxes']) && $jobSettings['delete_old_faxes'] === "true") {
            // Retrieve the days to keep faxes from settings or default to 90 days.
            $daysKeepFax = $jobSettings['days_keep_fax'] ?? 90;

            $schedule->job(
                (new DeleteOldFaxes((int)$daysKeepFax))
                    ->delay(now()->addSeconds(random_int(60, 600)))
            )
                ->daily();
        }

        if (isset($jobSettings['delete_old_call_recordings']) && $jobSettings['delete_old_call_recordings'] === "true") {
            // Retrieve the retention days for call recordings or default to 90 days.
            $daysKeepRecordings = $jobSettings['days_keep_call_recordings'] ?? 90;

            $schedule->job(
                (new DeleteOldCallRecordings((int)$daysKeepRecordings))
                    ->delay(now()->addSeconds(random_int(60, 600)))
            )
                ->daily();
        }

        if (isset($jobSettings['delete_old_voicemails']) && $jobSettings['delete_old_voicemails'] === "true") {
            // Retrieve the retention days for voicemails or default to 90 days.
            $daysKeepVoicemails = $jobSettings['days_keep_voicemails'] ?? 90;

            $schedule->job(
                (new DeleteOldVoicemails((int)$daysKeepVoicemails))
                    ->delay(now()->addSeconds(random_int(60, 600)))
            )
                ->daily();
        }

        if (isset($jobSettings['delete_old_email_logs']) && $jobSettings['delete_old_email_logs'] === "true") {
            // Retrieve the retention days for email logs or default to 90 days.
            $daysKeepEmailLogs = $jobSettings['days_keep_email_logs'] ?? 90;

            $schedule->job(
                (new DeleteOldEmailLogs((int)$daysKeepEmailLogs))
                    ->delay(now()->addSeconds(random_int(60, 3600)))
            )
                ->daily();
        }

        if (isset($jobSettings['delete_old_transcriptions']) && $jobSettings['delete_old_transcriptions'] === "true") {
            // Retrieve the retention days for transcriptions or default to 90 days.
            $daysKeepTranscriptions = $jobSettings['days_keep_transcriptions'] ?? 90;

            $schedule->job(
                (new DeleteOldTranscriptions((int)$daysKeepTranscriptions))
                    ->delay(now()->addSeconds(random_int(60, 3600)))
            )
                ->daily();
        }
    }

    /**
     * Register the commands for the application.
     *
     * @return void
     */
    protected $commands = [
        Commands\UploadCallRecordingsToS3Storage::class,
        Commands\MigrationShowLastBatch::class,
        Commands\MigrationDeleteLastBatch::class,
        Commands\ClearExportDirectory::class,
        Commands\VersionSetCommand::class,
        Commands\ConvertDate::class,
    ];

    protected function commands()
    {
        $this->load(__DIR__ . '/Commands');

        require base_path('routes/console.php');
    }

    public function getMacAddress()
    {
        // Run the shell command using Process
        $process = Process::run("ip link show | grep 'link/ether' | awk '{print $2}' | head -n 1");

        // Get the output from the process
        $macAddress = trim($process->output());

        return $macAddress ?: null;
    }

    protected function getScheduledJobsTimezone(array $jobSettings): string
    {
        $timezone = $jobSettings['scheduled_jobs_timezone']
            ?? config('app.timezone', 'UTC');

        return in_array($timezone, timezone_identifiers_list(), true)
            ? $timezone
            : config('app.timezone', 'UTC');
    }

    protected function getScheduledJobTime(array $jobSettings, string $key, string $default): string
    {
        $time = $jobSettings[$key] ?? $default;

        return preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $time)
            ? $time
            : $default;
    }
}
