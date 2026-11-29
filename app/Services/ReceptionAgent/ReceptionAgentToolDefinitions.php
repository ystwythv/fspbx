<?php

namespace App\Services\ReceptionAgent;

use App\Models\AiAgent;
use App\Services\DialplanBuilderService;
use App\Services\Voxra\VoxraRoutingState;

/**
 * Provider-neutral definitions of the reception-agent tools.
 *
 * Each provider (ElevenLabs, Telnyx) renders these into its own tool schema.
 * The dispatch endpoint is a single webhook; the `tool_name` (enum) in the body
 * selects the method, and `conversation_id` ties the call to its Redis session.
 *
 * `properties` are JSON-Schema property maps; `required` lists required arg
 * names (tool_name + conversation_id are always added by the renderers).
 */
class ReceptionAgentToolDefinitions
{
    /**
     * @param array<string,bool> $enabled per-tool on/off map (agent->tools_enabled)
     * Optional keys (Telnyx only): store_as_variables (dynamic variable =>
     * response path), filler (spoken if the webhook is slow), timeout_ms.
     *
     * @param array<int,string>|null $allow only these tool names (null = all
     *   except PROPERTY_TOOLS); see forAgent() / VOXRA_RECEPTION_TOOLS
     *
     * @return array<int, array{name:string, description:string, properties:array<string,mixed>, required:array<int,string>, store_as_variables?:array<string,string>, filler?:string, timeout_ms?:int}>
     */
    public static function list(array $enabled, ?array $allow = null): array
    {
        $all = [
            [
                'name' => 'lookup_user',
                'description' => 'Find a colleague by name in the directory. Returns each match with extension, full name, and live availability: status is "available" (free to take a call), "busy" (currently on a call), "offline" (phone off/unreachable), or "unknown". Use this to answer whether someone is available before transferring or adding them.',
                'properties' => ['query' => ['type' => 'string', 'description' => 'Person name or extension to search for']],
                'required' => ['query'],
            ],
            [
                'name' => 'transfer_call',
                'description' => 'Blind-transfer the held call to an extension and exit.',
                'properties' => ['extension' => ['type' => 'string', 'description' => 'Target extension number']],
                'required' => ['extension'],
            ],
            [
                'name' => 'announced_transfer',
                'description' => 'Announced (warm) transfer: ring the target, introduce the call, then drop yourself so the original caller is connected.',
                'properties' => ['extension' => ['type' => 'string', 'description' => 'Target extension number']],
                'required' => ['extension'],
            ],
            [
                'name' => 'park_call',
                'description' => 'Park the held call to a parking slot and read back the slot number.',
                'properties' => [],
                'required' => [],
            ],
            [
                'name' => 'bring_back',
                'description' => 'Retrieve a previously parked call by slot number.',
                'properties' => ['slot' => ['type' => 'string', 'description' => 'Park slot number to retrieve']],
                'required' => ['slot'],
            ],
            [
                'name' => 'three_way_add',
                'description' => 'Add another extension to the current call as a three-way participant.',
                'properties' => ['extension' => ['type' => 'string', 'description' => 'Extension to add to the call']],
                'required' => ['extension'],
            ],
            [
                // voxragtm#122 (bloom.emergency): urgent calls must reach the
                // owner even if a transfer then fails. voxraweb records the
                // urgent lead + WhatsApp/SMS/push-alerts the owner, and only
                // then returns transfer_to, which Telnyx stores as
                // {{owner_transfer_to}} — the transfer tool's only target. So
                // the order (details → alert → transfer) is enforced in code.
                'name' => 'alert_owner',
                'description' => 'Urgent call, or the caller needs the owner now: alert the owner straight away (WhatsApp/SMS + app push) with the caller\'s name, call-back number and the problem. Call this BEFORE any transfer — the transfer only works after this succeeds. Needs the specific problem and the caller\'s name — but if they won\'t give a name, set caller_declined_name true instead of asking again. The call-back number defaults to the number they are calling from (confirm it with them). Returns transfer_available: only then may you offer to put them through.',
                'properties' => [
                    'caller_name' => ['type' => 'string', 'description' => "Caller's name (leave out if they won't give it)"],
                    'caller_declined_name' => ['type' => 'boolean', 'description' => 'true when the caller refuses to give a name — the owner is alerted with their number and the problem'],
                    // A caller said "yes, this number" and the model, with no number
                    // to pass, filled this required field with 07700 900123; the
                    // caller was told the owner would ring them on it (Ecohights,
                    // 19 Nov 2026). "same" is what it passes now; voxraweb then
                    // uses the caller ID.
                    'callback_number' => ['type' => 'string', 'description' => 'The digits of a different number the caller SAID to call them back on. If they confirmed the number they are calling from, or gave no number, pass exactly "same". Never make a number up.'],
                    'problem' => ['type' => 'string', 'description' => 'What has happened / what they need, in a sentence'],
                    'urgency' => ['type' => 'string', 'enum' => ['emergency', 'urgent'], 'description' => 'emergency = risk to health/safety or damage happening now; otherwise urgent'],
                ],
                // Name is not required (voxragtm#84 QA bloom.abuse): a caller who
                // refuses it must still get the owner alerted, not a loop.
                'required' => ['callback_number', 'problem'],
                // Telnyx store_fields_as_variables: response field → dynamic variable.
                'store_as_variables' => ['owner_transfer_to' => 'transfer_to'],
                'filler' => 'Bear with me a moment while I alert the owner.',
                // WhatsApp attempt + SMS fallback can exceed the 5s default.
                'timeout_ms' => 10000,
            ],
            [
                'name' => 'capture_lead',
                // voxragtm#194: the visit address (house number + street) and
                // an email for the booking confirmation. voxraweb checks the
                // postcode against the service area and returns out_of_area.
                'description' => 'Record who is calling and what they need — use this as you qualify a new caller. Capture their name, the job/enquiry, their postcode (and, for a job at their address, the house number or name and street) and how urgent it is. Safe to call more than once as you learn more; it updates the same lead. If the result has out_of_area true, the postcode is outside the area the business covers: say its `say` line politely and don\'t book or promise a visit. If it has postcode_invalid or callback_number_invalid, what you heard isn\'t a valid postcode / whole phone number: ask again (its `say` line) and never tell the caller you\'ve noted it. If the number has rung before, the result says so (returning_caller); what they last wanted is only included once the name the caller gave matches the name on file — the number may be a shared phone.',
                'properties' => [
                    'name' => ['type' => 'string', 'description' => "Caller's name"],
                    'caller_number' => ['type' => 'string', 'description' => "Caller's phone number (ask if not already known)"],
                    'postcode' => ['type' => 'string', 'description' => 'Job/site postcode (e.g. "LE4 6AB"), or the area if that is all they give'],
                    'address_line1' => ['type' => 'string', 'description' => 'For a job at the caller\'s address: house number or name and street (e.g. "64 Cedric Road")'],
                    'email' => ['type' => 'string', 'description' => 'Their email address, only if they give one (e.g. for a booking confirmation) — spell it back first'],
                    'job_description' => ['type' => 'string', 'description' => 'What the caller needs, in a sentence'],
                    'urgency' => ['type' => 'string', 'enum' => ['emergency', 'urgent', 'routine'], 'description' => 'How urgent the job is. urgent/emergency (per the business\'s urgent definition) alerts the owner immediately — for those use alert_owner instead.'],
                    // Estate and letting agents (voxragtm#257). Optional and
                    // additive: voxraweb ignores them for other businesses.
                    'intent' => ['type' => 'string', 'enum' => ['valuation', 'viewing', 'register', 'offer', 'progress', 'repair_emergency', 'repair', 'landlord', 'complaint', 'other'], 'description' => 'What the call is about (estate and letting agents)'],
                    'property' => ['type' => 'string', 'description' => 'The property the caller is asking about, if any'],
                ],
                'required' => ['job_description'],
            ],
            [
                'name' => 'check_availability',
                // Call review (Nov 2026): when the day has nothing free,
                // voxraweb looks ahead and returns next_available.
                'description' => 'Check which appointment slots are free on a given day before offering times to the caller. Returns available slots within business hours. If that day has nothing free it also returns next_available: the earliest free times on the following days — offer those.',
                'properties' => [
                    // Only phrasings voxraweb's date parser handles (voxragtm#175).
                    'date' => ['type' => 'string', 'description' => 'The day to check: "today", "tomorrow", a weekday ("Tuesday", "this Tuesday", "next Tuesday") or a date as YYYY-MM-DD ("2026-07-03")'],
                    // voxragtm#176/#71: a booking system (Wix Bookings, Cliniko)
                    // has different free times per service/appointment type.
                    'service' => ['type' => 'string', 'description' => 'What the caller wants booked, when known (e.g. "haircut", "follow-up"). Booking systems have different free times per service — pass the same service to book_appointment.'],
                    // Call review 29 Nov 2026: a business that visits only
                    // offers times inside its area (voxraweb checks it).
                    'postcode' => ['type' => 'string', 'description' => 'For a job at the caller\'s address: their postcode, once you have it'],
                ],
                'required' => ['date'],
                // voxragtm#175: the calendar lookup can pass Telnyx's ~5s
                // default — say something and allow longer.
                'filler' => 'Let me just check the diary.',
                'timeout_ms' => 8000,
            ],
            [
                'name' => 'book_appointment',
                // voxragtm#194: voxraweb refuses a visit without the address
                // (needs) or outside the service area (out_of_area), and texts
                // the caller a confirmation (confirmation_instruction).
                'description' => 'Book the job into the diary once the caller has agreed a time. Only book a time you have confirmed is free with check_availability. For a job at the caller\'s address, pass address_line1 and postcode — read the address back to them first. If it returns ok false with needs, ask for what it names and try again (needs date_confirmation: read the date back as its `say` line and, once they confirm, call again with date_confirmed true); with out_of_area, say its `say` line and don\'t book or promise anything; with postcode_invalid, ask for the postcode again. On success, say what confirmation_instruction tells you (usually "I\'ll text you a confirmation").',
                'properties' => [
                    'starts_at' => ['type' => 'string', 'description' => 'Start date & time, e.g. "2026-07-03 09:30" or ISO 8601'],
                    'service' => ['type' => 'string', 'description' => 'What is being booked (e.g. "boiler repair", "cut & colour")'],
                    'address_line1' => ['type' => 'string', 'description' => 'For a job at the caller\'s address: house number or name and street (e.g. "64 Cedric Road")'],
                    'postcode' => ['type' => 'string', 'description' => 'For a job at the caller\'s address: the full postcode (e.g. "LE4 6AB")'],
                    'visit' => ['type' => 'boolean', 'description' => 'true when this appointment is at the customer\'s address or on location (e.g. a home visit); false when they come to the business. Leave out if unsure.'],
                    'email' => ['type' => 'string', 'description' => 'Their email address, only if they gave one, for an email confirmation'],
                    'duration_minutes' => ['type' => 'integer', 'description' => 'Expected duration in minutes (default 60)'],
                    'customer_name' => ['type' => 'string', 'description' => "Customer's name (defaults to the captured lead)"],
                    'customer_number' => ['type' => 'string', 'description' => "Customer's phone number (defaults to the captured lead)"],
                    'deposit_amount' => ['type' => 'number', 'description' => 'Holding deposit taken, if any'],
                    // Call review (Nov 2026): a booking more than ~60 days out
                    // comes back needs date_confirmation until the caller has
                    // confirmed the date read back to them. Optional, additive.
                    'date_confirmed' => ['type' => 'boolean', 'description' => 'true once you have read the date back to the caller (weekday, date, and year if not this year) and they clearly said yes — needed for a date months away'],
                ],
                'required' => ['starts_at', 'service'],
                // Several sequential writes (booking, calendar, reminders).
                'filler' => 'Let me book that in for you.',
                'timeout_ms' => 8000,
            ],
            [
                // voxragtm#175: voxraweb cancels the booking (and its provider
                // event) and its queued reminder messages.
                'name' => 'cancel_appointment',
                'description' => "Cancel the caller's upcoming appointment. Use when the caller asks to cancel. Confirm which appointment first if they have more than one.",
                'properties' => [
                    'appointment_ref' => ['type' => 'string', 'description' => 'The booking reference, if the caller has it'],
                    'starts_at' => ['type' => 'string', 'description' => "When the appointment is, to pick the right one — ISO 8601 or natural like 'Tuesday 2pm'"],
                    'reason' => ['type' => 'string', 'description' => 'Why they are cancelling, if they say'],
                ],
                'required' => [],
                'filler' => 'Let me find that booking for you.',
                'timeout_ms' => 8000,
            ],
            [
                'name' => 'reschedule_appointment',
                'description' => "Move the caller's upcoming appointment to a new time. Check availability first (check_availability) and confirm the new time with the caller before calling.",
                'properties' => [
                    'appointment_ref' => ['type' => 'string', 'description' => 'The booking reference, if the caller has it'],
                    'starts_at' => ['type' => 'string', 'description' => "When the existing appointment is, to pick the right one — ISO 8601 or natural like 'Tuesday 2pm'"],
                    'new_starts_at' => ['type' => 'string', 'description' => "The new start date & time the caller agreed — ISO 8601 or natural like 'Tuesday 2pm'"],
                ],
                'required' => ['new_starts_at'],
                'filler' => 'Let me move that for you.',
                'timeout_ms' => 8000,
            ],
            [
                'name' => 'recall_caller',
                'description' => 'Look up what we know about the caller\'s number. The number may be a shared phone, so without confirmed_name this only returns the name on file (to ask "Am I speaking with <name>?") — never use that name or mention earlier calls until the caller confirms. Once they confirm, call again with confirmed_name to get their history (how many times they called or booked, notes, recent calls).',
                'properties' => [
                    'number' => ['type' => 'string', 'description' => "The caller's number (optional; defaults to this caller)"],
                    'confirmed_name' => ['type' => 'string', 'description' => 'The name the caller has confirmed or told you is theirs. Leave out until they have.'],
                ],
                'required' => [],
            ],
            [
                'name' => 'remember_about_caller',
                'description' => 'Save a note about this caller to their record so you and the whole team remember it next time (e.g. "prefers morning appointments", "gate code 1234", "cash only").',
                'properties' => [
                    'note' => ['type' => 'string', 'description' => 'The note to remember about the caller'],
                    'number' => ['type' => 'string', 'description' => "The caller's number (optional; defaults to this caller)"],
                ],
                'required' => ['note'],
            ],
            [
                'name' => 'remember',
                'description' => 'Remember a durable fact or preference about how THIS BUSINESS operates (e.g. "we now charge £70 call-out", "don\'t book jobs on Sundays"). For notes about a specific caller use remember_about_caller.',
                'properties' => [
                    'fact' => ['type' => 'string', 'description' => 'The business fact/preference to remember'],
                    'category' => ['type' => 'string', 'description' => 'Optional category, e.g. pricing, policy, scheduling, general'],
                ],
                'required' => ['fact'],
            ],
            [
                'name' => 'recall_business',
                'description' => 'Recall what the owner has told you about how the business operates (pricing, policies, preferences), so you can answer accurately. Optionally filter by category.',
                'properties' => [
                    'category' => ['type' => 'string', 'description' => 'Optional category to filter by'],
                ],
                'required' => [],
            ],
            [
                // voxragtm#84 (QA bloom.abuse): "warn once, then end it" counted
                // in code — voxraweb returns the warning the first time and, on
                // the next call, logs the call as abuse (no AI minutes, no
                // owner follow-ups), keeps any genuine request as a message and
                // has the PBX hang up a few seconds later.
                'name' => 'report_abuse',
                'description' => 'Call this FIRST, before replying, every time the caller insults, swears at or threatens YOU (not frustration about their own problem). Then say exactly the `say` text it returns, word for word — never warn the caller in your own words. If it returns action end_call: say that goodbye and call the hangup tool immediately; the phone system disconnects the call a few seconds later regardless. Pass genuine_need if they have a real request, so the owner can call them back.',
                'properties' => [
                    'genuine_need' => ['type' => 'string', 'description' => 'Their real request in a few words, if they have one (e.g. "refund for yesterday\'s cut"); omit if none'],
                ],
                'required' => [],
            ],
            [
                'name' => 'record_summary',
                // voxragtm#194: "Message taken, no further action needed" for a
                // caller who'd asked for a call back ASAP.
                'description' => 'At the end of the call, record a one or two sentence summary of what happened (and the outcome) to the customer\'s timeline. Say what the owner needs to do (e.g. "wants a call back today about the quote") — never "no further action" when the caller left a message or asked for a call back.',
                'properties' => [
                    'summary' => ['type' => 'string', 'description' => 'What happened on this call, briefly'],
                    'outcome' => ['type' => 'string', 'description' => 'Optional: booked | message | transferred | spam | abuse | no_action. spam/abuse ends the call automatically a few seconds later.'],
                ],
                'required' => ['summary'],
            ],
            [
                'name' => 'lookup_business_info',
                'description' => 'Check the business\'s own information BEFORE stating any price, coverage area, opening hours or policy. Returns the facts to answer from — state them exactly and add nothing they don\'t say (no implied charges or standard rules) — or grounded=false with a fixed script: then do NOT answer from general knowledge — say the `say` line, offer the transfer if offer_transfer is true, otherwise take a message.',
                'properties' => [
                    'question' => ['type' => 'string', 'description' => 'What the caller asked, in their words'],
                    'topic' => ['type' => 'string', 'enum' => ['price', 'coverage', 'hours', 'policy', 'general'], 'description' => 'What kind of fact is needed'],
                ],
                'required' => ['question', 'topic'],
            ],
            [
                'name' => 'search_memory',
                'description' => 'Search everything you know about this business and its customers for anything relevant to a question — past jobs, quotes, preferences, policies. Use it when the structured context does not obviously cover what the caller is asking.',
                'properties' => [
                    'query' => ['type' => 'string', 'description' => 'What to look up, in a few words'],
                ],
                'required' => ['query'],
            ],
            [
                'name' => 'send_payment_link',
                'description' => 'Text the caller a secure card-payment link for a deposit or upfront payment (their business Stripe). Confirm the amount out loud first. Only use when the business takes deposits and the caller agrees.',
                'properties' => [
                    // Bounds mirror voxraweb's server-side £1–£5000 validation.
                    'amount_pounds' => ['type' => 'number', 'description' => 'Amount in pounds, e.g. 40 for £40', 'minimum' => 1, 'maximum' => 5000],
                    'description' => ['type' => 'string', 'description' => 'What the payment is for, shown on the payment page'],
                ],
                'required' => ['amount_pounds', 'description'],
            ],
            // Takeaways (voxragtm#275): text the shop's own online ordering
            // link, or take a phone order and send it to the shop as a
            // ticket. Only in the allowlist for a domain provisioned with
            // sector_tools=takeaway (see allowlistFor / TAKEAWAY_TOOLS).
            [
                'name' => 'send_order_link',
                'description' => 'Text the caller the shop\'s own online ordering link (full menu and prices). Offer it first when someone wants to order; use it when they agree. Say its `say` line.',
                'properties' => [],
                'required' => [],
            ],
            [
                'name' => 'take_order',
                'description' => 'Send a phone order to the shop as a ticket, and text the caller a confirmation. Only after you have read the whole order back and the caller has agreed it. For delivery you need the house number or name, street and postcode. Say its `say` line; if it returns ok false, do what its message says.',
                'properties' => [
                    'items' => ['type' => 'string', 'description' => 'Every item exactly as the caller said it, one per line, with quantity, size and options, e.g. "2 x large margherita\n1 x garlic bread, no cheese"'],
                    'fulfilment' => ['type' => 'string', 'enum' => ['collection', 'delivery'], 'description' => 'Collection or delivery'],
                    'name' => ['type' => 'string', 'description' => "The caller's name"],
                    'address_line1' => ['type' => 'string', 'description' => 'Delivery only: house number or name and street'],
                    'postcode' => ['type' => 'string', 'description' => 'Delivery only: the postcode'],
                    'when' => ['type' => 'string', 'description' => 'When they want it, if not as soon as possible, e.g. "8pm"'],
                    'allergies' => ['type' => 'string', 'description' => 'Any food allergy in the order, in their words, or "none"'],
                    'notes' => ['type' => 'string', 'description' => 'Anything else for the shop, e.g. "ring the bell twice"'],
                ],
                'required' => ['items', 'fulfilment', 'allergies'],
                'timeout_ms' => 10000,
            ],
            // Estate and letting agents (voxragtm#256/#257): the agency's
            // listings, details packs, offers and viewing feedback. Only in
            // the allowlist for a domain provisioned with
            // sector_tools=estate_agent (see allowlistFor / PROPERTY_TOOLS).
            [
                'name' => 'find_property',
                'description' => 'Look up one of the agency\'s properties BEFORE saying anything about it: its status (available, under offer, sold STC, let agreed), price or rent, bedrooms, type, key features and what its details pack has. Answer ONLY from the result and say how current it is (its as_of line). If nothing is found or more than one property matches, don\'t guess: ask which one, or say the team will confirm.',
                'properties' => [
                    'query' => ['type' => 'string', 'description' => 'The address, street, postcode or reference as the caller said it'],
                    'channel' => ['type' => 'string', 'enum' => ['sale', 'let'], 'description' => 'For sale or to let, if the caller said'],
                    'beds' => ['type' => 'number', 'description' => 'Number of bedrooms, if the caller said'],
                ],
                'required' => ['query'],
            ],
            [
                'name' => 'send_property_details',
                'description' => 'Send the caller the details pack for a property (listing link, brochure, floorplan and EPC where available) by WhatsApp or text to the number they are calling from, or by email if they ask for it. Then offer to book a viewing — tell them first if it is under offer, sold STC or let agreed.',
                'properties' => [
                    'property' => ['type' => 'string', 'description' => 'The address or reference, as find_property returned it'],
                    'email' => ['type' => 'string', 'description' => 'Only if the caller asks for email: their email address, spelt back first'],
                ],
                'required' => ['property'],
            ],
            [
                'name' => 'record_offer',
                'description' => 'Record an offer exactly as the caller states it and pass it to the agent immediately. Read the amount and their position back first. Never negotiate, never hint at what the seller or landlord would accept, and never mention other offers or their amounts. Rentals: only the advertised rent — never invite or accept more (rental bidding is illegal).',
                'properties' => [
                    'property' => ['type' => 'string', 'description' => 'The address or reference of the property'],
                    'amount' => ['type' => 'string', 'description' => 'The amount exactly as said, e.g. "£245,000"'],
                    'buyer_name' => ['type' => 'string', 'description' => 'Who is making the offer'],
                    'position' => ['type' => 'string', 'description' => 'Their position, e.g. "first-time buyer, mortgage agreed in principle", "cash", "chain: own home under offer"'],
                    'conditions' => ['type' => 'string', 'description' => 'Any conditions they attach, in their words'],
                ],
                'required' => ['property', 'amount'],
            ],
            [
                'name' => 'record_viewing_feedback',
                'description' => 'Record what the caller thought of a property they viewed, and whether they want to make an offer, view again or not proceed. If they want to offer, use record_offer as well.',
                'properties' => [
                    'property' => ['type' => 'string', 'description' => 'The address or reference of the property they viewed'],
                    'feedback' => ['type' => 'string', 'description' => 'Their feedback, in their words'],
                    'interest' => ['type' => 'string', 'enum' => ['offer', 'second_viewing', 'interested', 'not_interested', 'undecided'], 'description' => 'Where they stand now'],
                ],
                'required' => ['property', 'feedback', 'interest'],
            ],
            [
                'name' => 'take_notes',
                'description' => 'Record a note from the call; notes are kept and included in the post-call summary.',
                'properties' => ['note' => ['type' => 'string', 'description' => 'The note text to record']],
                'required' => ['note'],
            ],
            [
                'name' => 'email_reminder',
                'description' => 'Email a reminder or summary to an address the caller gives you. Ask for the email address if you do not have it.',
                'properties' => [
                    'to' => ['type' => 'string', 'description' => 'Recipient email address'],
                    'subject' => ['type' => 'string', 'description' => 'Email subject line'],
                    'body' => ['type' => 'string', 'description' => 'Email body text'],
                ],
                'required' => ['to', 'body'],
            ],
            [
                'name' => 'complete_and_exit',
                'description' => 'Call this once you have completed the user\'s request to leave the call cleanly.',
                'properties' => ['message' => ['type' => 'string', 'description' => 'Optional final spoken message before exiting']],
                'required' => [],
            ],
            [
                'name' => 'get_time_in_city',
                'description' => 'Get the current local time in a named city.',
                'properties' => ['city' => ['type' => 'string', 'description' => 'City name (e.g. New York, Tokyo)']],
                'required' => ['city'],
            ],
            [
                'name' => 'get_weather',
                'description' => 'Get the current weather in a named city.',
                'properties' => ['city' => ['type' => 'string', 'description' => 'City name']],
                'required' => ['city'],
            ],
        ];

        return array_values(array_filter(
            $all,
            // PROPERTY_TOOLS only when an allowlist names them (an estate
            // agent's receptionist): an unrestricted *9 summon assistant
            // keeps exactly the set it had before they existed.
            fn ($t) => ($enabled[$t['name']] ?? true) && ($allow === null
                ? ! in_array($t['name'], array_merge(self::PROPERTY_TOOLS, self::TAKEAWAY_TOOLS), true)
                : in_array($t['name'], $allow, true))
        ));
    }

    /**
     * Webhook tools a Voxra tenant's inbound receptionist gets (voxragtm#140).
     * An explicit allowlist, so a tool added to list() for the *9 in-call
     * summon never reaches a small-business receptionist by default.
     *
     * Everything here is a voxraweb data tool. The PBX-side tools are left
     * out: they need the Redis session that only a *9 summon creates (Voxra
     * inbound calls get their dynamic variables from voxraweb, so the PBX
     * never bootstraps one), so on a reception call they 404 "session not
     * found" — complete_and_exit, take_notes (the note is silently lost),
     * email_reminder, transfer_call and the extension/park tools — and
     * get_weather / get_time_in_city are summon party tricks. The owner
     * transfer and ending the call use Telnyx's native `transfer` (dials
     * {{owner_transfer_to}} after alert_owner, voxragtm#122) and `hangup`
     * tools, which TelnyxConvaiService adds outside this list.
     */
    public const VOXRA_RECEPTION_TOOLS = [
        'alert_owner', 'capture_lead', 'check_availability', 'book_appointment',
        'cancel_appointment', 'reschedule_appointment',
        'recall_caller', 'remember_about_caller', 'remember', 'recall_business',
        'report_abuse', 'record_summary', 'lookup_business_info', 'search_memory',
        'send_payment_link',
    ];

    /**
     * Estate and letting agents' extra tools (voxragtm#256/#257), served by
     * voxraweb. Added to the allowlist only for a domain provisioned with
     * sector_tools=estate_agent; every other tenant's tool list is unchanged.
     */
    public const PROPERTY_TOOLS = [
        'find_property', 'send_property_details', 'record_offer', 'record_viewing_feedback',
    ];

    /**
     * Takeaways' extra tools (voxragtm#275), served by voxraweb. Added to the
     * allowlist only for a domain provisioned with sector_tools=takeaway.
     */
    public const TAKEAWAY_TOOLS = ['send_order_link', 'take_order'];

    /** Provision input sector_tools: the business type's extra tool set. */
    public const SECTOR_TOOLS_ESTATE_AGENT = 'estate_agent';
    public const SECTOR_TOOLS_TAKEAWAY = 'takeaway';
    public const SECTOR_TOOLS_NONE = 'none';

    /**
     * sector_tools from the request; omitted or unknown → the stored choice,
     * else none (never fails the provision call).
     */
    public static function resolveSectorTools(?string $requested, array $previous): string
    {
        $known = [self::SECTOR_TOOLS_ESTATE_AGENT, self::SECTOR_TOOLS_TAKEAWAY, self::SECTOR_TOOLS_NONE];
        $value = in_array($requested, $known, true) ? $requested : ($previous['sector_tools'] ?? null);

        return in_array($value, [self::SECTOR_TOOLS_ESTATE_AGENT, self::SECTOR_TOOLS_TAKEAWAY], true) ? $value : self::SECTOR_TOOLS_NONE;
    }

    /**
     * The allowlist for an agent: VOXRA_RECEPTION_TOOLS for a Voxra tenant's
     * reception agent (domain tagged "voxra-tenant:<id>"), plus
     * PROPERTY_TOOLS when the domain's stored sector_tools is estate_agent;
     * null (no restriction) for any other agent — e.g. a PBX customer's *9
     * in-call summon assistant, which keeps its full set.
     *
     * @return array<int,string>|null
     */
    public static function allowlistFor(AiAgent $agent): ?array
    {
        if (! DialplanBuilderService::isVoxraTenantDomain($agent->domain_uuid)) {
            return null;
        }
        $sector = VoxraRoutingState::load($agent->domain_uuid)['sector_tools'] ?? null;

        return match ($sector) {
            self::SECTOR_TOOLS_ESTATE_AGENT => array_merge(self::VOXRA_RECEPTION_TOOLS, self::PROPERTY_TOOLS),
            self::SECTOR_TOOLS_TAKEAWAY => array_merge(self::VOXRA_RECEPTION_TOOLS, self::TAKEAWAY_TOOLS),
            default => self::VOXRA_RECEPTION_TOOLS,
        };
    }

    /** list() for this agent: its tools_enabled toggles + allowlistFor(). */
    public static function forAgent(AiAgent $agent): array
    {
        return self::list((array) ($agent->tools_enabled ?? []), self::allowlistFor($agent));
    }

    /**
     * Tools whose handlers live in voxraweb (customer data in Supabase,
     * voxragtm#88). Telnyx points these at the voxraweb BFF; the rest (telephony)
     * stay on this PBX.
     */
    public const DATA_TOOLS = [
        'alert_owner', 'capture_lead', 'check_availability', 'book_appointment',
        'cancel_appointment', 'reschedule_appointment',
        'recall_caller', 'remember_about_caller', 'remember', 'recall_business', 'record_summary', 'search_memory',
        'send_payment_link', 'lookup_business_info', 'report_abuse',
        'find_property', 'send_property_details', 'record_offer', 'record_viewing_feedback',
        // Takeaways (voxragtm#275).
        'send_order_link', 'take_order',
    ];

    public static function isDataTool(string $name): bool
    {
        return in_array($name, self::DATA_TOOLS, true);
    }
}
