<?php
/*
 * App settings. Server-specific values (database, keys) come from config/env.php.
 */
/*
 * Which settings file:
 *   this Windows computer (Laragon)    → config/env.php       (local database, test fee)
 *   the live server (Hostinger, Linux) → config/env.live.php  (live database, real fees)
 * So the same folder works in both places without renaming anything.
 */
$envFile = __DIR__ . '/env.php';
if (PHP_OS_FAMILY !== 'Windows' && is_file(__DIR__ . '/env.live.php')) $envFile = __DIR__ . '/env.live.php';
if (!is_file($envFile)) {
    http_response_code(500);
    exit('Configuration missing: copy config/env.example.php to config/env.php and fill it in.');
}
$env = require $envFile;

return [
    'env_file'     => basename($envFile),
    'env'          => $env['env'] ?? 'production',
    'base_url'     => rtrim($env['base_url'] ?? '', '/'),
    'db'           => $env['db'],
    'exotel'       => $env['exotel'] ?? [],
    'crm'          => ($env['crm'] ?? []) + ['enabled' => true, 'college' => '36'],
    'payment_mode' => $env['payment_mode'] ?? 'manual',
    'razorpay'     => ($env['razorpay'] ?? []) + ['key_id' => '', 'key_secret' => '', 'webhook_secret' => ''],
    // NTT Data Payment Services (Atom AIPAY) — keys live in config/env.php
    'atom'         => ($env['atom'] ?? []) + [
        'env' => 'prod', 'merch_id' => '', 'txn_password' => '', 'product_id' => '',
        'aes_req_key' => '', 'aes_res_key' => '', 'hash_req_key' => '', 'hash_res_key' => '',
        'auth_url' => 'https://payment1.atomtech.in/ots/aipay/auth',
        'checkout_js' => 'https://psa.atomtech.in/staticdata/ots/js/atomcheckout.js',
    ],
    'mail'         => ($env['mail'] ?? []) + ['host' => 'smtp.gmail.com', 'port' => 465, 'interview_alerts' => []],

    'app_fee'          => (int) ($env['app_fee'] ?? 2500),   // ₹ (env.php may lower it, e.g. 1 while testing the gateway)
    'reg_fee'          => (int) ($env['reg_fee'] ?? 50000),  // ₹ registration fee after an offer of admission (env.php may lower it for testing)
    'cbcat_exempt_pct' => 75,     // Class 12 % at/above which the CBCAT is waived
    'cbcat_minutes'    => 60,
    'max_warnings'     => 2,      // proctoring: 2 warnings, the 3rd violation disqualifies
    'video_max_mb'     => 100,

    // interview slots students can book: every `step` minutes from `start` until `end` (last slot ends at `end`),
    // for `days` days starting today. A booked slot is locked for everyone else.
    'interview' => ['days' => 7, 'start' => '10:00', 'end' => '17:00', 'step' => 60, 'min_notice_minutes' => 60, 'minutes' => 30, 'reminder_morning' => '08:00', 'reminder_before_minutes' => 15],

    'otp' => [
        'ttl'          => 600,    // seconds a code stays valid
        'resend_after' => 30,     // seconds before another code can be requested
        'max_attempts' => 5,      // wrong guesses before the code is burned
        'per_hour'     => 6,      // codes per phone per hour
    ],

    // Consultant (partner) remuneration — MoU Annexure 1. All ₹, per eligible student. Edit the figures here.
    'consultant' => [
        'per_application'    => 1000,   // student from the consultant's link pays the application fee
        'application_payday' => 15,     // application earnings of a month are released on the 15th of the next month
        'admission_days'     => 30,     // admission payout is released within 30 days of the student's full payment
        // admission payout by programme and admission round (rounds 1 & 2, 3 & 4, 5 & 6)
        'admission' => [
            'bsc' => [1 => 115000, 2 => 115000, 3 => 110000, 4 => 110000, 5 => 100000, 6 => 100000],
            'gnm' => [1 => 115000, 2 => 115000, 3 => 110000, 4 => 110000, 5 => 100000, 6 => 100000],
            'bpt' => [1 => 115000, 2 => 115000, 3 => 110000, 4 => 110000, 5 => 100000, 6 => 100000],
        ],
        'indicative_fee' => ['bsc' => 2250000, 'gnm' => 1450000, 'bpt' => 1850000],
        // sponsored trip for consultants who reach both targets
        'trip' => ['name' => 'Thailand trip', 'applications' => 100, 'admissions' => 25],
    ],

    // website programme key => label + CRM ids (Career Buddy College in ExtraaEdge: college 36; level 46 = U.G. Course, 47 = Diploma Course)
    'programs' => [
        'bsc' => ['label' => 'BSc in Nursing (Global Track)',            'crm_level' => '46', 'crm_program' => '588', 'crm_label' => 'B.Sc Nursing (Global)'],
        'gnm' => ['label' => 'General Nursing & Midwifery — GNM',        'crm_level' => '47', 'crm_program' => '587', 'crm_label' => 'GNM (Global)'],
        'bpt' => ['label' => 'Bachelor in Physiotherapy (Global Track)', 'crm_level' => '46', 'crm_program' => '584', 'crm_label' => 'Bachelor of Physiotherapy - BPT (Global)'],
    ],
];
