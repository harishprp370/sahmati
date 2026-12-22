<?php

// Sahmati configuration. Keys follow spec/config.md (spec v0.2).
// Not legal advice: check these values against the DPDP Act and Rules for your case.

return [

    // Contact shown in notices and every rights-request response (Rule 9, s.6(3)).
    'contact' => env('SAHMATI_CONTACT'),

    // Links used in notices (Rule 3(c)).
    'urls' => [
        'withdraw' => env('SAHMATI_WITHDRAW_URL'),
        'rights' => env('SAHMATI_RIGHTS_URL'),
    ],

    'complaint_info' => 'You can complain to the Data Protection Board of India.',

    'locale' => 'en',

    /*
     | Purposes: why you process personal data.
     | basis: 'consent' or 'legitimate_use' (then set 'legitimate_use' to a s.7 reason:
     | voluntary, state_benefit, state_function, legal_obligation, court_order,
     | medical_emergency, public_health, disaster, employment).
     */
    'purposes' => [
        // 'account' => [
        //     'name' => 'Your account',
        //     'basis' => 'legitimate_use',
        //     'legitimate_use' => 'voluntary',
        //     'data_items' => ['name', 'email', 'phone'],
        //     'description' => 'Create and run your account.',
        // ],
        // 'marketing' => [
        //     'name' => 'Marketing emails',
        //     'basis' => 'consent',
        //     'data_items' => ['email', 'name'],
        //     'description' => 'Send offers and product news.',
        //     'retention_days' => 30,
        // ],
    ],

    // Vendors who process data for you (s.8(2)).
    'processors' => [
        // 'mailer' => [
        //     'name' => 'Mail Co', 'purposes' => ['marketing'], 'data_items' => ['email'], 'contract_has_security_clause' => true,
        //     // Optional: tell them automatically on withdrawal and erasure (queued, retried, logged).
        //     'notify' => ['webhook' => 'https://mailco.example/hooks/privacy', 'secret' => env('MAILCO_WEBHOOK_SECRET')],
        //     // or: 'notify' => ['class' => App\Privacy\TellMailCo::class],   // implements Sahmati\Laravel\Processors\Notifier
        // ],
    ],

    'consent' => [
        'on_failure' => 'closed',          // closed | cache | open
        'cache_ttl_seconds' => 60,
        'record_retention_years' => 7,     // not used yet: consent records are kept until you prune them
    ],

    'children' => [
        'age_threshold' => 18,             // not used yet: mark children with Sahmati::principals()->markChild()
    ],

    'requests' => [
        'response_days' => 30,             // 1–90 (Rule 14(3))
        'max_open' => 10,                  // most requests one person may have open at once (R-9)
        'max_per_day' => 20,               // most requests one person may open in 24 hours
        'export_days' => 30,               // access exports read as "expired" after this many days
    ],

    'retention' => [
        'log_hold_days' => 365,            // at least 365 (Rule 8(3))
        'rules_commencement' => '2027-05-13',
        'prune_after_days' => null,        // null = keep; else delete old logs, closed requests (not erasures), sent notifications, ended holds; >= log_hold_days
        'inactivity' => [
            'enabled' => false,
            'class' => null,               // not used yet (recorded for the future); ecommerce | gaming | social_media (Third Schedule)
            'period_days' => 1095,
            'notice_hours' => 48,
        ],
    ],

    'breach' => [
        'report_hours' => 72,
    ],

    'erasure' => [
        'mode' => 'anonymise',             // anonymise | delete
    ],

    // Ready-made screens: Route::sahmati() and Route::sahmatiApi() (optional).
    'ui' => [
        'prefix' => 'privacy',                       // privacy centre for signed-in people
        'middleware' => ['web'],
        'auth_middleware' => ['auth'],
        'admin_prefix' => 'privacy-admin',           // staff console
        'admin_gate' => 'sahmati.admin',             // define this Gate; denied until you do
        'api_prefix' => 'api/privacy',
        'api_middleware' => ['api', 'auth:sanctum'],
        'layout' => null,                            // null = Sahmati's own page; or a view name with @yield('content')
        'consent_purposes' => null,                  // purposes shown on the privacy page; null = all consent-based
        'banner_purposes' => [],                     // purposes on the cookie/tracking banner, e.g. ['analytics']
        'request_types' => ['access', 'correction', 'erasure', 'grievance', 'nomination'],
        'identity_method' => 'session',              // recorded on requests made while signed in
        'instant_access' => true,                    // answer access requests at once with the export
        // Rate limits per route group: any middleware string (a named limiter works too), or null for none.
        // Keyed by the signed-in user, else the IP: behind a proxy, configure TrustProxies.
        // Per minute, per person (user id, or IP for guests), counted separately for each
        // bucket. null = no limit; a string = your own middleware (e.g. 'throttle:my-limiter').
        'throttle' => [
            'requests' => 10,                        // opening requests
            'banner' => 30,                          // saving banner choices
            'consents' => 30,                        // changing a consent
            'reads' => 120,                          // GET banner (guests)
        ],
    ],

    // Database table prefix for Sahmati tables.
    'table_prefix' => 'sahmati_',
];
