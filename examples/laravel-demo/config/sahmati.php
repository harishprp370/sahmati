<?php

// Sahmati configuration. Keys follow spec/config.md (spec v0.1).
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
        'account' => [
            'name' => 'Your account',
            'basis' => 'legitimate_use',
            'legitimate_use' => 'voluntary',
            'data_items' => ['name', 'email', 'phone'],
            'description' => 'Create and run your account, and contact you about it.',
        ],
        'marketing' => [
            'name' => 'Newsletter and offers',
            'basis' => 'consent',
            'data_items' => ['name', 'email'],
            'description' => 'Send you our newsletter and occasional offers.',
            'retention_days' => 30,
        ],
        'analytics' => [
            'name' => 'Personalised recommendations',
            'basis' => 'consent',
            'data_items' => ['browsing history'],
            'description' => 'Track what you view to recommend products.',
            'child_blocked' => true,
        ],
    ],

    'processors' => [
        'mailer' => ['name' => 'Example Mail Co', 'purposes' => ['marketing'], 'data_items' => ['name', 'email'], 'contract_has_security_clause' => true],
    ],

    'consent' => [
        'on_failure' => 'closed',          // closed | cache | open
        'cache_ttl_seconds' => 60,
        'record_retention_years' => 7,
    ],

    'children' => [
        'age_threshold' => 18,
    ],

    'requests' => [
        'response_days' => 30,             // 1–90 (Rule 14(3))
    ],

    'retention' => [
        'log_hold_days' => 365,            // at least 365 (Rule 8(3))
        'rules_commencement' => '2027-05-13',
        'inactivity' => [
            'enabled' => false,
            'class' => null,               // ecommerce | gaming | social_media (Third Schedule)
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


    'ui' => [
        'prefix' => 'privacy',
        'middleware' => ['web'],
        'auth_middleware' => ['auth'],
        'admin_prefix' => 'privacy-admin',
        'admin_gate' => 'sahmati.admin',
        'api_prefix' => 'api/privacy',
        'api_middleware' => ['web', 'auth'],          // demo uses the session; real apps: ['api', 'auth:sanctum']
        'layout' => 'layout',                         // use the demo's own layout
        'consent_purposes' => null,
        'banner_purposes' => ['analytics'],
        'request_types' => ['access', 'correction', 'erasure', 'grievance', 'nomination'],
        'identity_method' => 'session',
        'instant_access' => true,
    ],

    // Database table prefix for Sahmati tables.
    'table_prefix' => 'sahmati_',
];
