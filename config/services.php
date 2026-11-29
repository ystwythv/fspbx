<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'mailgun' => [
        'domain' => env('MAILGUN_DOMAIN'),
        'secret' => env('MAILGUN_SECRET'),
        'endpoint' => env('MAILGUN_ENDPOINT', 'api.mailgun.net'),
    ],

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'openai' => [
        'api_key' => env('OPENAI_API_KEY'),
    ],

    'google' => [
        'project_id'   => env('GOOGLE_PROJECT_ID'),
        'region'       => env('GOOGLE_SPEECH_REGION', 'us-central1'),
        'model'        => env('GOOGLE_SPEECH_MODEL', 'chirp'),

        // Credentials from the Service Account JSON file
        'credentials'  => [
            'type'           => 'service_account',
            'project_id'     => env('GOOGLE_PROJECT_ID'),
            'private_key_id' => env('GOOGLE_PRIVATE_KEY_ID'),
            'private_key'    => env('GOOGLE_PRIVATE_KEY'),
            'client_email'   => env('GOOGLE_CLIENT_EMAIL'),
            'client_id'      => env('GOOGLE_CLIENT_ID'),
            'auth_uri'       => 'https://accounts.google.com/o/oauth2/auth',
            'token_uri'      => 'https://oauth2.googleapis.com/token',
            'auth_provider_x509_cert_url' => 'https://www.googleapis.com/oauth2/v1/certs',
            'client_x509_cert_url' => env('GOOGLE_CLIENT_X509_CERT_URL'),
        ],
    ],

    'azure' => [
        'api_key' => env('AZURE_API_KEY'),
        'region' => env('AZURE_SPEECH_REGION'),
    ],

    'watson' => [
        'api_key' => env('WATSON_API_KEY'),
        'url' => env('WATSON_SPEECH_URL'),
    ],

    'assemblyai' => [
        'api_key' => env('ASSEMBLYAI_API_KEY', ''),
        'region' => env('ASSEMBLYAI_REGION', 'US'),
        'base_url' => env('ASSEMBLYAI_BASE_URL', 'api.assemblyai.com'),
        'webhook_header_name'  => env('ASSEMBLYAI_WEBHOOK_HEADER', 'X-Voxra-Webhook'),
        'webhook_header_value' => env('ASSEMBLYAI_WEBHOOK_SECRET', ''),
    ],

    'voxra_internal' => [
        // Shared HMAC secret used by FreeSWITCH Lua scripts to call back into
        // Laravel for synchronous orchestration (e.g. summoning the reception
        // agent into a 3-way conference). The Lua scripts read the same value
        // from the voxra_internal_secret FreeSWITCH global var (vars.xml).
        'secret' => env('VOXRA_INTERNAL_SECRET', ''),
    ],

    'elevenlabs' => [
        'api_key'  => env('ELEVENLABS_API_KEY', ''),
        'base_url' => env('ELEVENLABS_BASE_URL', 'https://api.elevenlabs.io'),
        'timeout'  => (int) env('ELEVENLABS_TIMEOUT', 60),
        // HMAC secret for verifying tool-call webhooks coming FROM ElevenLabs
        // back to Laravel. Configured per-installation; surfaced to ElevenLabs
        // when the agent's tool definitions are registered.
        'tool_webhook_secret' => env('ELEVENLABS_TOOL_WEBHOOK_SECRET', ''),
        // Public base URL used when registering tool webhooks with ElevenLabs.
        // Falls back to APP_URL.
        'tool_webhook_base_url' => env('ELEVENLABS_TOOL_WEBHOOK_BASE_URL', env('APP_URL', '')),
        // Comma-separated list of public IPv4/CIDR blocks that ElevenLabs should
        // accept inbound SIP INVITEs from. This must contain the egress IP that
        // ElevenLabs sees on the wire — i.e. the host's public IP on bare-metal/
        // Linode, or the NAT-egress IP if the PBX sits behind NAT.
        'sip_allowed_addresses' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('ELEVENLABS_SIP_ALLOWED_ADDRESSES', ''))
        ))),
    ],

    'telnyx' => [
        'api_key'  => env('TELNYX_API_KEY', ''),
        'base_url' => env('TELNYX_BASE_URL', 'https://api.telnyx.com'),
        'timeout'  => (int) env('TELNYX_TIMEOUT', 60),
        // Fallback TTS voice for the generated prompts (Line greeting, shared
        // Voxra prompts) when ElevenLabs fails (App\Services\Tts\PromptTts).
        // Must be an azure.* or aws.polly.* voice (the ones Telnyx returns as
        // raw 16 kHz PCM). Default: Azure en-GB Sonia, British English.
        'tts_voice' => env('TELNYX_TTS_VOICE', 'Azure.en-GB-SoniaNeural'),
        // SIP attach: Telnyx derives the registration AOR/realm from the proxy
        // host, so attach_domain must be a FusionPBX directory domain whose
        // name matches the proxy host below (it is auto-created on first use).
        // Leave both empty to disable SIP attach; agents then use the public
        // assistant subdomain bridge only.
        // e.g. TELNYX_ATTACH_DOMAIN=172.236.17.39
        'attach_domain' => env('TELNYX_ATTACH_DOMAIN', ''),
        // Proxy advertised to Telnyx for UAC registration, host[:port].
        // Must resolve to / be this PBX. e.g. TELNYX_ATTACH_PROXY=172.236.17.39:5060
        'attach_proxy' => env('TELNYX_ATTACH_PROXY', ''),
    ],

    // voxraweb — customer data lives in Supabase and the reception agent's DATA
    // tools run there (voxragtm#88). Telnyx points those tools + the dynamic-
    // variables webhook at voxraweb; telephony tools stay on this PBX.
    'voxra' => [
        'app_url' => env('VOXRA_APP_URL', ''),                     // e.g. https://voxraweb.vercel.app
        'agent_tool_secret' => env('VOXRA_AGENT_TOOL_SECRET', ''), // shared secret sent on data-tool calls
        // Caller ID on the AI's warm transfer to the owner: a number on Voxra's
        // Telnyx account (an unverified caller's own number is refused, D51).
        'transfer_from' => env('VOXRA_TRANSFER_FROM', '+447457401955'),

        // Auto-order a Telnyx DID on activation + route it to the reception agent
        // (voxragtm#23). OFF by default — createOrder spends money. Enable by
        // setting VOXRA_PROVISION_ORDER_NUMBER=true once tested. The connection
        // id defaults to the voxra-pbx-inbound FQDN connection (→ sip-in.voxra.uk).
        'provision_order_number' => env('VOXRA_PROVISION_ORDER_NUMBER', false),
        'number_connection_id' => env('VOXRA_NUMBER_CONNECTION_ID', '2994981238638380563'),
        'number_messaging_profile_id' => env('VOXRA_NUMBER_MESSAGING_PROFILE_ID', ''),
        'number_country' => env('VOXRA_NUMBER_COUNTRY', 'GB'),
        'number_type' => env('VOXRA_NUMBER_TYPE', 'local'),
        'number_max_monthly_cost' => (float) env('VOXRA_NUMBER_MAX_MONTHLY_COST', 5.0),

        // Shared HMAC secret for cdr.finalized → voxraweb /api/telnyx/call-ended
        // (missed-call text-back + call durations, voxragtm#76). Same value as
        // voxraweb's VOXRA_CDR_WEBHOOK_SECRET.
        'cdr_webhook_secret' => env('VOXRA_CDR_WEBHOOK_SECRET', ''),

        // Pre-answer spam screening (voxragtm#84): every inbound destination
        // asks voxraweb /api/pbx/screen (signed with cdr_webhook_secret) before
        // routing. Fails open. Kill switch: VOXRA_SCREEN_INBOUND=false.
        'screen_inbound' => env('VOXRA_SCREEN_INBOUND', true),

        // Gateway carrying tenant outbound legs (follow-me / ring-first mobile
        // bridges, voxragtm#110). A v_gateways name or uuid — resolved at
        // provision time, never hardcoded. Defaults to the Magrathea trunk the
        // reference "Magrathea Outbound" routes bridge to.
        'outbound_gateway' => env('VOXRA_OUTBOUND_GATEWAY', 'magrathea'),

        // Voxra Complete (voxragtm#45): the SIP registrar the IQ Mobile FMC
        // platform registers the tenant's mobile extension through
        // (sim_card_config.sip_proxy). reseller.sip_hostname on iqportal;
        // SRV → lon1/eu1 :5060 (internal profile, 407-challenged).
        'fmc_registrar' => env('VOXRA_FMC_REGISTRAR', 'reg.voxra.uk'),

        // Per-tenant TTS voicemail greeting (voxragtm#110; every non-Complete
        // tenant since voxragtm#164 — it is also the AI-off fallback):
        // generated at provision time via ElevenLabs. The voice is an
        // ElevenLabs voice id — default "Alice", a stock clear UK-English
        // voice. The text template's {business} placeholder is replaced with
        // the tenant's business_name.
        'vm_greeting_voice' => env('VOXRA_VM_GREETING_VOICE', 'Xb7hH8MSUJpSbSDYk0k2'),
        'vm_greeting_text' => env(
            'VOXRA_VM_GREETING_TEXT',
            "You've reached {business}. Please leave your name, number and what you need "
                . "after the tone, and we'll call you back. "
                . "Messages are recorded and transcribed."
        ),

        // Played (then hang up) by a suspended number (voxragtm#173) — one
        // shared TTS file in the vm_greeting_voice; SIT tones if TTS fails.
        'suspended_announcement_text' => env(
            'VOXRA_SUSPENDED_ANNOUNCEMENT_TEXT',
            'This number is temporarily unavailable. Please try again later.'
        ),

        // Played to the caller before an opted-in owner answers (owner-call
        // recording, voxragtm#157) — one shared TTS file in the
        // vm_greeting_voice; a stock prompt when the file is missing.
        'owner_recording_announcement_text' => env(
            'VOXRA_OWNER_RECORDING_ANNOUNCEMENT_TEXT',
            'This call may be recorded.'
        ),

        // Call-audio retention (voxragtm#83, `voxra:purge-media`): applies to
        // Voxra customers only. Voxra tenant domains (domain_description
        // voxra-tenant:<id>) are always in scope; retention_extra_domains adds
        // any other Voxra-owned PBX domain (none today) and
        // retention_extra_assistants adds Voxra's own Telnyx assistant (the
        // "Voxra Platform Line", Voxra's own main line).
        // NOT lon1.voxra.uk / eu1.voxra.uk: those are the per-node WhatsApp
        // Business Calling digest realms (iqm-ansible whatsapp-sip.yml) for
        // IQ Mobile's and Aerix's WhatsApp numbers; their calls are IQ Mobile
        // customers' and are recorded under recordings/iqmobile.uk/. The
        // service refuses those domains even if listed here.
        // Audio (PBX recordings, voicemail audio, Telnyx AI recordings) and
        // Telnyx's conversation copies go after recording_retention_days (10,
        // per the privacy policy — confirmed 2026-09-25). Voxra's own
        // transcripts/summaries live in voxraweb and follow its account rule.
        'retention_extra_domains' => env('VOXRA_RETENTION_EXTRA_DOMAINS', ''),
        'retention_extra_assistants' => env(
            'VOXRA_RETENTION_EXTRA_ASSISTANTS',
            'assistant-1cce66d5-5e04-421c-8103-ca008fa4ad0f'
        ),
        'recording_retention_days' => (int) env('VOXRA_RECORDING_RETENTION_DAYS', 10),
        // Non-Voxra domains whose PBX recordings/voicemail the same sweep
        // purges at their own period (Telnyx untouched) — IQ Mobile keeps
        // 90 days (voxragtm#132).
        'retention_pbx_domains' => env('VOXRA_RETENTION_PBX_DOMAINS', 'iqmobile.uk'),
        'retention_pbx_days' => (int) env('VOXRA_RETENTION_PBX_DAYS', 90),
    ],

    'keygen' => [
        'api_url' => env('KEYGEN_API_URL', 'https://api.keygen.sh'),
        'account_id' => env('KEYGEN_ACCOUNT_ID', 'f2ca6242-a55c-4949-9529-d7d591d3271a'),
    ],

    'ztp' => [
        'polycom' => [
            'api_url' => env('POLYCOM_API_URL', 'https://api.ztp.poly.com/v1'),
        ]
    ],
    'iqcrm' => [
        'base_url' => env('IQCRM_API_BASE', 'https://crm.iqmobile.biz'),
        'api_key'  => env('IQCRM_API_KEY', ''),
        // Hard cap so a slow CRM lookup can't bust the APNs VoIP push wake
        // budget (we already have a tight 20s deadline before iOS kills the
        // app). 1.5s is plenty for an internal Postgres lookup; tune via env.
        'timeout'  => (float) env('IQCRM_LOOKUP_TIMEOUT', 1.5),
    ],

    'ceretax' => [
        'env' => env('CERETAX_ENV', 'sandbox'),
        'sandbox_url' => env('CERETAX_SANDBOX_URL', "https://calc.cert.ceretax.net/"),
        'prod_url' => env('CERETAX_PRODUCTION_URL', "https://calc.prod.ceretax.net/"),
        'sandbox_api_key' => env('CERETAX_SANDBOX_API_KEY', ""),
        'prod_api_key' => env('CERETAX_PROD_API_KEY', ""),
        'sandbox_client_profile_id' => env('CERETAX_SANDBOX_CLIENT_PROFILE_ID', "default"),
        'prod_client_profile_id' => env('CERETAX_PROD_CLIENT_PROFILE_ID', "default"),
    ],

];
