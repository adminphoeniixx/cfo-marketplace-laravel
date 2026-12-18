<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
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

    /*
    | Razorpay — a fallback only.
    |
    | Payment gateways are keyed and switched on in the admin panel (Payment
    | methods → Payment gateways); see `App\Services\Payments\PaymentGateways`.
    | These keys are used only when the Razorpay row is switched on there and
    | its own key fields are blank, so a marketplace configured before the
    | panel could hold keys keeps working. The timeouts below always apply.
    */
    'razorpay' => [
        'key' => env('RAZORPAY_KEY_ID'),
        'secret' => env('RAZORPAY_KEY_SECRET'),
        // Set separately in the Razorpay dashboard; without it the webhook
        // cannot be trusted and is refused rather than believed.
        'webhook_secret' => env('RAZORPAY_WEBHOOK_SECRET'),
        'currency' => env('RAZORPAY_CURRENCY', 'INR'),
        // Kept under a typical gateway timeout, so an unreachable Razorpay
        // comes back as this app's own error rather than the proxy's.
        'connect_timeout' => (int) env('RAZORPAY_CONNECT_TIMEOUT', 5),
        'timeout' => (int) env('RAZORPAY_TIMEOUT', 20),
    ],

    /*
    | Delhivery, for actually shipping things.
    |
    | A *fallback* now: credentials belong on the courier's own row in the
    | admin panel, and these are read only where that row has none. With
    | neither, the seller types a waybill in by hand — which is what happened
    | before any of this existed. `DELHIVERY_PICKUP_NAME` must match a
    | warehouse registered in the Delhivery panel, or every booking is
    | refused.
    |
    | Point `DELHIVERY_BASE_URL` at https://staging-express.delhivery.com while
    | testing; the default is production.
    */
    'delhivery' => [
        'token' => env('DELHIVERY_API_TOKEN'),
        'base_url' => env('DELHIVERY_BASE_URL', 'https://track.delhivery.com'),
        // The registered warehouse parcels are collected from.
        'pickup_name' => env('DELHIVERY_PICKUP_NAME'),
        // Printed on the label as the sender.
        'seller_name' => env('DELHIVERY_SELLER_NAME'),
        'connect_timeout' => (int) env('DELHIVERY_CONNECT_TIMEOUT', 5),
        'timeout' => (int) env('DELHIVERY_TIMEOUT', 30),
        /*
        | The secret in the push URL registered with Delhivery, which is the
        | whole authority on a webhook nobody signs. Unset refuses every push
        | rather than accepting every push, so an unconfigured marketplace
        | falls back to the fifteen-minute sync instead of to an open endpoint.
        */
        'webhook_token' => env('DELHIVERY_WEBHOOK_TOKEN'),
    ],

    /*
    | Shiprocket — an aggregator, so one login reaches most Indian couriers.
    |
    | Like Delhivery above, this is now only a *fallback*: credentials belong
    | on the courier's own row in the admin panel, where adding one is a form
    | rather than a deploy. These stay for a marketplace that set them first.
    */
    'shiprocket' => [
        'email' => env('SHIPROCKET_EMAIL'),
        'password' => env('SHIPROCKET_PASSWORD'),
        'pickup_location' => env('SHIPROCKET_PICKUP_LOCATION'),
        // Their serviceability check needs a pickup pincode to answer at all.
        'pickup_postcode' => env('SHIPROCKET_PICKUP_POSTCODE'),
        // Sent back as `x-api-key` on every push. Set on the same screen in
        // their panel as the callback URL; unset refuses every push.
        'webhook_token' => env('SHIPROCKET_WEBHOOK_TOKEN'),
    ],

    /*
    | Shadowfax — set up in the admin panel like the two above; these are only
    | a fallback. The webhook secret is the exception: it is what Shadowfax
    | 360 sends in the custom `Authorization` header (or put it in the URL as
    | `?token=`), and unset refuses every push.
    */
    'shadowfax' => [
        'token' => env('SHADOWFAX_API_TOKEN'),
        // "staging" for dale.staging.shadowfax.in; anything else is production.
        'environment' => env('SHADOWFAX_ENVIRONMENT'),
        'webhook_token' => env('SHADOWFAX_WEBHOOK_TOKEN'),
    ],

    /*
    | Shipway — an aggregator, set up in the admin panel like the others; these
    | are only a fallback. The webhook secret goes in the callback URL as
    | `?token=` (Shipway → Track → Tracking Webhooks), and unset refuses every
    | push.
    */
    'shipway' => [
        'email' => env('SHIPWAY_EMAIL'),
        'license_key' => env('SHIPWAY_LICENSE_KEY'),
        'warehouse_id' => env('SHIPWAY_WAREHOUSE_ID'),
        'webhook_token' => env('SHIPWAY_WEBHOOK_TOKEN'),
    ],

    /*
    | Text messages, which here means the sign-in code and nothing else.
    |
    | Leave `SMS_DRIVER` at `log` and codes go to the log and come back as
    | `debug_code` outside production — how the demo and the tests sign in.
    | Production must set `http` and a provider, or a shopper cannot get in.
    */
    'sms' => [
        // `log` keeps codes in the log; `http` texts them. Set automatically
        // to `http` where a key is present, so wiring a provider up is one
        // variable rather than two that have to agree.
        'driver' => env('SMS_DRIVER', env('MSG91_AUTHKEY') ? 'http' : 'log'),
        // MSG91's own names are accepted, so a key copied straight out of
        // their dashboard works without being renamed on the way in.
        'key' => env('SMS_API_KEY', env('MSG91_AUTHKEY')),
        // MSG91's OTP endpoint, not `/flow`: an OTP template posted to flow
        // answers `type: success` with a request id and delivers nothing.
        'url' => env('SMS_URL', 'https://control.msg91.com/api/v5/otp'),
        'sender' => env('SMS_SENDER', env('MSG91_SENDER')),
        'template_id' => env('SMS_TEMPLATE_ID', env('MSG91_TEMPLATE_ID')),
        // The variable the template substitutes the code into. MSG91 flow
        // templates name their own; `##OTP##` in the template body is `otp`
        // here, `##VAR1##` is `var1`, and getting it wrong sends a message
        // with a hole in it rather than an error.
        'code_variable' => env('SMS_CODE_VARIABLE', 'otp'),
        'country_code' => env('SMS_COUNTRY_CODE', '91'),
        'connect_timeout' => (int) env('SMS_CONNECT_TIMEOUT', 5),
        'timeout' => (int) env('SMS_TIMEOUT', 15),

        /*
        | One phone number that signs in with a fixed code and is never
        | texted — for App Store / Play review, whose testers cannot receive
        | an SMS on our number. Both must be set, and the code must be six
        | digits, or there is no demo login at all. Pick a number no real
        | shopper can own: whoever holds the code is that account.
        */
        'demo_phone' => env('DEMO_LOGIN_PHONE'),
        'demo_code' => env('DEMO_LOGIN_CODE'),
    ],

    'bunnycdn' => [
        'storage_zone' => env('BUNNYCDN_STORAGE_ZONE'),
        'api_key' => env('BUNNYCDN_API_KEY'),
        'region' => env('BUNNYCDN_REGION', ''),
        'host' => env('BUNNYCDN_HOST', 'storage.bunnycdn.com'),
        'pull_zone_url' => env('BUNNYCDN_PULL_ZONE_URL'),
        'token_auth_key' => env('BUNNYCDN_TOKEN_AUTH_KEY'),
        // How long a signed (token-authenticated) URL stays valid. Default 7 days.
        'url_ttl' => (int) env('BUNNYCDN_URL_TTL', 604800),
        // Everything this app uploads lives under one prefix, because the
        // storage zone is shared with other projects.
        'prefix' => env('BUNNYCDN_PREFIX', 'cfo'),
        // Kept well under a typical 60s gateway timeout, so an unreachable
        // storage zone comes back as this app's own error rather than the
        // proxy's "Service is not reachable" page.
        'connect_timeout' => (int) env('BUNNYCDN_CONNECT_TIMEOUT', 5),
        'timeout' => (int) env('BUNNYCDN_TIMEOUT', 20),
    ],

];
