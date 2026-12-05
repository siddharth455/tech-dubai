<?php
/*
 * Copy this file to config/env.php and fill in the values for the server it runs on.
 * config/env.php is private (blocked from the web and kept out of git).
 */
return [
    // 'local' = your computer (demo tools visible, OTP shown on screen if WhatsApp isn't set up)
    // 'production' = live website (no demo tools, real OTP only)
    'env' => 'production',

    // Full address of the website, no trailing slash. Used in admin links.
    'base_url' => 'https://careerbuddycollege.com',

    'db' => [
        'host'     => 'localhost',
        'port'     => 3306,
        'name'     => 'cbc_admissions',
        'user'     => 'db_user',
        'password' => 'db_password',
    ],

    // Exotel WhatsApp (sign-up / login OTP)
    'exotel' => [
        'api_key'    => '',   // from the Exotel API URL: https://API_KEY:API_TOKEN@api.exotel.com/v2/accounts/ACCOUNT_SID/messages
        'api_token'  => '',
        'sid'        => '',
        'subdomain'  => 'api.exotel.com',
        'from'       => '+917456000100', // WhatsApp Business sender number
        'template'   => 'otp_reg',       // approved OTP template (code in body + copy-code button)
        'language'   => 'en',
        'copy_button'=> true, // true if the template has a "Copy code" button
    ],

    // ExtraaEdge CRM
    'crm' => [
        'endpoint'    => 'https://thirdpartyapi.extraaedge.com/api/SaveRequest',
        'auth_token'  => '',
        'source'      => 'applycbc',
        'college'     => '36',          // ExtraaEdge College ID (Career Buddy College); Level + Program IDs are per course in config.php
        'campaign'    => '2',
        'lead_source' => '129',
    ],

    // Email (Google Workspace SMTP — use a Google "app password", not the normal password)
    'mail' => [
        'host'      => 'smtp.gmail.com',
        'port'      => 465,
        'username'  => 'no-reply@careerbuddyclub.com',
        'password'  => '',
        'from'      => 'no-reply@careerbuddyclub.com',
        'from_name' => 'Career Buddy College+ Admissions',
        'interview_alerts' => ['director.ops@careerbuddyclub.com', 'saithjeet@careerbuddyclub.com', 'avantika@careerbuddyclub.com'],
    ],

    // Razorpay (dashboard → Account & Settings → API Keys). Test keys start rzp_test_, live keys rzp_live_.
    // webhook_secret: the secret you type when adding the webhook (Settings → Webhooks).
    'razorpay' => [
        'key_id'         => '',
        'key_secret'     => '',
        'webhook_secret' => '',
    ],

    // NTT Data Payment Services (Atom AIPAY) — values from the NTT Data onboarding sheet.
    'atom' => [
        'env'          => 'prod',   // 'uat' for NTT Data's test server
        'merch_id'     => '',
        'txn_password' => '',
        'product_id'   => '',
        'hash_req_key' => '',
        'hash_res_key' => '',
        'aes_req_key'  => '',
        'aes_res_key'  => '',
    ],
    // 'app_fee' => 1,   // optional: override the ₹2500 application fee (e.g. ₹1 while testing the gateway)

    // 'atom' = students pay online through NTT Data (fill in the atom keys above)
    // 'razorpay' = students pay online (fill in the razorpay keys above)
    // 'demo' = Pay button marks the fee as paid (for testing only)
    // 'manual' = students are asked to pay the admissions team; an admin marks the fee as paid
    'payment_mode' => 'manual',
];
