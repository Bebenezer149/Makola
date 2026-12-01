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
    'supabase' => [
    'url' => env('SUPABASE_URL'),
    'service_key' => env('SUPABASE_SERVICE_KEY'),
    'bucket' => env('SUPABASE_BUCKET', 'product-images'),
],

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY', env('RESEND_KEY')),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],
   'whatsapp'=>[
    'access_token'=>env('WHATSAPP_ACCESS_TOKEN'),
    'verify_token'=>env('WHATSAPP_VERIFY_TOKEN'),
    'phone_number_id'=>env('WHATSAPP_PHONE_NUMBER_ID'),
    
   ],
   'moolre'=>[
    'api_url'=>env('MOOLRE_BASE_URL', 'https://api.moolre.com'),
    'api_user'=>env('MOOLRE_API_USER', 'bluespace0fficial'),
    'api_vaskey'=>env('MOOLRE_API_VASKEY'),
    'public_key'=>env('X-API-PUBKEY'),
    'private_key'=>env('PRIVATE'),
    'account_number'=>env('ACCOUNTNUMBER'),
    'email'=>env('MOOLRE_EMAIL'),
    'senderid'=>env('MOOLRE_SENDER_ID', 'BlueSpace'),
    'callback_url'=>env('MOOLRE_CALLBACK_URL', 'https://makola-pzk5.onrender.com/api/moolre/callback'),
   ],
   'support'=>[
    // Inbox for storefront "Contact support" and "Report abuse" messages.
    'email'=>env('SUPPORT_EMAIL'),
   ],
   'paystack'=>[
    'api_secret'=>env('PAYSTACK_TEST_SECRET_KEY'),
    'api_url'=>env('PAYSTACK_URL')
   ]
];
