<?php

$clientTexts = require __DIR__.'/client-texts.php';

return [
    'regular_card_fee_enabled' => env('WAOO_REGULAR_CARD_FEE_ENABLED', false),
    'stripe_credit_only_account' => env('WAOO_STRIPE_CREDIT_ONLY_ACCOUNT'),
    'sandbox_company' => env('WAOO_SANDBOX_COMPANY', false),
    'sandbox_history_verification' => env('WAOO_SANDBOX_HISTORY_VERIFICATION', false),
    'sandbox_anniversary' => env('WAOO_SANDBOX_ANNIVERSARY', false),
    'sandbox_analytics' => env('WAOO_SANDBOX_ANALYTICS', false),
    // Exact owner-approved wording; no transport activation or provider enrollment.
    'sms_consent_versions' => [
        'client-texts-2026-10-20-sms-es' => $clientTexts['texts']['sms_consent']['es'],
        'client-texts-2026-10-20-sms-en' => $clientTexts['texts']['sms_consent']['en'],
    ],
    'record_forms' => true,
    'sandbox_mail_bounces' => env('WAOO_SANDBOX_MAIL_BOUNCES', false),
    'postmark_bounce_username' => env('WAOO_POSTMARK_BOUNCE_USERNAME'),
    'postmark_bounce_password' => env('WAOO_POSTMARK_BOUNCE_PASSWORD'),
    'postmark_server_id' => env('WAOO_POSTMARK_SERVER_ID'),
    'postmark_message_stream' => env('WAOO_POSTMARK_MESSAGE_STREAM'),
    // Owner hold: keys/DNS/provider selection do not authorize outbound email.
    'mail_delivery_enabled' => env('WAOO_MAIL_DELIVERY_ENABLED', false),
    'mail_provider' => env('WAOO_MAIL_PROVIDER', 'disabled'),
    'mail_from_address' => env('WAOO_MAIL_FROM_ADDRESS'),
    'mail_from_name' => env('WAOO_MAIL_FROM_NAME'),
    'mail_reply_to' => env('WAOO_MAIL_REPLY_TO'),
    'sandbox_resend_webhooks' => env('WAOO_SANDBOX_RESEND_WEBHOOKS', false),
    // Owner hold (2026-10-28): no text message leaves until the owner switches this on.
    'sms_delivery_enabled' => env('TWILIO_SMS_ENABLED', false),
    'resend_webhook_secret' => env('WAOO_RESEND_WEBHOOK_SECRET'),
    // Run signed-contract PDFs and Stripe receipts right after the HTTP response (seconds) instead of waiting for the cron queue.
    // Off in the test suite (phpunit.xml): one PHP process keeps the terminating callbacks between test requests.
    'process_after_response' => env('WAOO_PROCESS_AFTER_RESPONSE', true),
    'sandbox_mail' => env('WAOO_SANDBOX_MAIL', false),
    'mail_allowlist' => [],
    // Owner 2026-12-08: who gets the «Nueva cotización» alert (comma list; each must also be an allowlisted owner/test address).
    'lead_alert_recipients' => array_values(array_filter(array_map('trim', explode(',', mb_strtolower((string) env('WAOO_LEAD_ALERT_TO', '')))))),
    // Owner 2026-11-20: test recipients set on the server (his own email/phone) — mail may go to these addresses even
    // though they are not CRM owner accounts; texts go ONLY to these numbers while the list is not empty.
    'mail_test_recipients' => array_values(array_filter(array_map('trim', explode(',', mb_strtolower((string) env('WAOO_MAIL_TEST_RECIPIENTS', '')))))),
    'sms_allowlist' => array_values(array_filter(array_map('trim', explode(',', (string) env('WAOO_SMS_ALLOWLIST', ''))))),
    'mail_templates' => \App\Support\ApprovedClientTexts::mailDefinitions($clientTexts),
    'mail_review_url' => 'https://g.page/r/CVT57MD29OwXEAE/review', // Waoo Party's public Google review link (owner 2026-10-18).
    'sandbox_web_availability' => env('WAOO_SANDBOX_WEB_AVAILABILITY', false),
    'availability_shared_secret' => env('WAOO_AVAILABILITY_SHARED_SECRET'),
    'honeybook_ical_url' => env('WAOO_HONEYBOOK_ICAL_URL'), // private HoneyBook calendar feed; its events are busy until the switch
    'sandbox_lead_intake' => env('WAOO_SANDBOX_LEAD_INTAKE', false),
    'lead_shared_secret' => env('WAOO_LEAD_SHARED_SECRET'),
    'sandbox_routes' => env('WAOO_SANDBOX_ROUTES', false),
    'google_routes_key' => env('WAOO_GOOGLE_ROUTES_KEY'),
    // Browser key (Maps JavaScript + Places New), HTTP-referrer restricted to the CRM hosts; it is visible in the page by design.
    'google_maps_browser_key' => env('WAOO_GOOGLE_MAPS_BROWSER_KEY'),
    'sandbox_tips' => env('WAOO_SANDBOX_TIPS', false),
    'sandbox_quick_stripe' => env('WAOO_SANDBOX_QUICK_STRIPE', false), // Internal leases/request preparation only; no provider or cron activation.
    'sandbox_quick_payments' => env('WAOO_SANDBOX_QUICK_PAYMENTS', false),
    'sandbox_quick_payment_notifications' => env('WAOO_SANDBOX_QUICK_PAYMENT_NOTIFICATIONS', false),
    'quick_payment_methods' => ['card', 'klarna'],
    // Owner 2026-11-03: the balance payment from the client link may also offer Klarna/Afterpay, and Zip since 2026-11-17 (comma list, card always included).
    'portal_payment_methods' => array_values(array_filter(array_map('trim', explode(',', (string) env('WAOO_PORTAL_PAYMENT_METHODS', 'card'))))),
    'quick_stripe_requested_methods' => ['card'], // Requested policy only, never verified account capability or financing activation.
    // Owner 2026-11-04: the real CRM (APP_ENV=production) only runs its features with WAOO_LIVE=true.
    'live' => env('WAOO_LIVE', false) === true || env('WAOO_LIVE') === 'true',
    'sandbox_finance' => env('WAOO_SANDBOX_FINANCE', false),
    'sandbox_changes' => env('WAOO_SANDBOX_CHANGES', false), // Owner 2026-10-29: cancel a party and refund money (card back to Stripe, Zelle recorded).
    'sandbox_history' => env('WAOO_SANDBOX_HISTORY', false),
    'sandbox_honeybook_supplement' => env('WAOO_SANDBOX_HONEYBOOK_SUPPLEMENT', false),
    'sandbox_imports' => env('WAOO_SANDBOX_IMPORTS', false),
    'sandbox_cutover' => env('WAOO_SANDBOX_CUTOVER', false), // Evidence preparation only; no transfer endpoint.
    'sandbox_cutover_bridge' => env('WAOO_SANDBOX_CUTOVER_BRIDGE', false), // Prepared source openings only; no authority to collect.
    'sandbox_cutover_transfer' => env('WAOO_SANDBOX_CUTOVER_TRANSFER', false), // C3 B4: the owner's whole-group switch and its reversal (sandbox only).
    'cutover_reconciliation_max_age_minutes' => 240, // César approved 2026-10-19; not automatic polling.
    'sandbox_quotes' => env('WAOO_SANDBOX_QUOTES', false),
    // Owner-approved outcome-specific wording; old presentations retain their frozen text.
    'quote_acceptance_consent' => ['version' => 'quote-consent-v3-2026-10-20',
        'es' => ['accepted' => $clientTexts['texts']['quote_accept']['es'], 'rejected' => $clientTexts['texts']['quote_reject']['es']],
        'en' => ['accepted' => $clientTexts['texts']['quote_accept']['en'], 'rejected' => $clientTexts['texts']['quote_reject']['en']],
    ],
    // César 2026-10-29: postal address in promotional email footers (CAN-SPAM); his registered agent's address.
    // After the HoneyBook switch only: the CRM is the only agenda (no outside calendar is read). Off = an outside calendar must answer.
    // ANNIV-01 campaign switch (off): with the general mail gate also on, "One year later" emails and day-6 reminders go out.
    'anniversary_mail_enabled' => (bool) env('WAOO_ANNIVERSARY_MAIL_ENABLED', false),
    'anniversary_clients_enabled' => (bool) env('WAOO_ANNIVERSARY_CLIENTS', false), // owner 2026-11-25: the anniversary email may reach real clients
    'whatsapp' => [ // owner 2026-11-26: own Meta app, no intermediary
        'enabled' => (bool) env('WAOO_WHATSAPP', false),
        'app_secret' => env('WHATSAPP_APP_SECRET'),
        'verify_token' => env('WHATSAPP_VERIFY_TOKEN'),
        'token' => env('WHATSAPP_TOKEN'),
        'phone_number_id' => env('WHATSAPP_PHONE_NUMBER_ID'),
        'waba_id' => env('WHATSAPP_WABA_ID'),
    ],
    'ads_sync_token_sha256' => env('WAOO_ADS_SYNC_TOKEN_SHA256'), // owner 2026-11-26: Google Ads script
    'client_messages_enabled' => (bool) env('WAOO_CLIENT_MESSAGES', false), // owner 2026-11-26: automatic messages may reach clients
    'honeybook_sync_enabled' => (bool) env('WAOO_HONEYBOOK_SYNC', false), // owner 2026-11-26: HoneyBook → CRM every 12 h
    'honeybook_sync_token_sha256' => env('WAOO_HONEYBOOK_SYNC_TOKEN_SHA256'),
    'honeybook_sync_actor_id' => (int) env('WAOO_HONEYBOOK_SYNC_ACTOR_ID', 1),
    'anniversary_font' => env('WAOO_ANNIVERSARY_FONT', 'poppins'), // owner 2026-11-25: poppins | fredoka
    'availability_crm_only' => (bool) env('WAOO_AVAILABILITY_CRM_ONLY', false),
    'postal_address' => env('WAOO_POSTAL_ADDRESS', 'Waoo Party LLC · 17350 State Hwy 249, Ste 220 · Houston, TX 77064'),
    'sandbox_extras' => (bool) env('WAOO_SANDBOX_EXTRAS', false), // EXTRAS-01: client adds extras from her link (off until César turns it on)
    'extra_character_cents' => 15000, // César 2026-10-21: each character beyond the package's included ones adds $150, any package.
    // Owner 2026-10-21: two-way Google Calendar (OAuth client from the owner's Google Cloud project; never in Git).
    'google_calendar' => ['client_id' => env('GOOGLE_CALENDAR_CLIENT_ID'), 'client_secret' => env('GOOGLE_CALENDAR_CLIENT_SECRET'), 'calendar_name' => 'Waoo Party fiestas'],
    'short_portal_links' => env('WAOO_SHORT_PORTAL_LINKS', false), // Requires log redaction before activation on a host.
    'sandbox_documents' => env('WAOO_SANDBOX_DOCUMENTS', false),
    'sandbox_immediate_contracts' => env('WAOO_SANDBOX_IMMEDIATE_CONTRACTS', false),
    'sandbox_staff' => env('WAOO_SANDBOX_STAFF', false), // STAFF-01 v2 owner link actions; read by Codex's services too.
    // Owner 2026-11-04: live Stripe only on the real CRM (WAOO_LIVE) and only with STRIPE_LIVE=true (App\\Services\\Finance\\StripeMode).
    'stripe_live' => env('STRIPE_LIVE', false) === true || env('STRIPE_LIVE') === 'true',
    'stripe_live_secret' => env('STRIPE_LIVE_SECRET'),
    'stripe_live_webhook_secret' => env('STRIPE_LIVE_WEBHOOK_SECRET'),
    'stripe_live_account' => env('STRIPE_LIVE_ACCOUNT'),
    'stripe_test_secret' => env('STRIPE_TEST_SECRET'),
    'stripe_test_webhook_secret' => env('STRIPE_TEST_WEBHOOK_SECRET'),
    'stripe_test_account' => env('STRIPE_TEST_ACCOUNT'),
];
