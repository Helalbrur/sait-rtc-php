<?php

// Settings for sait/rtc in Laravel. Other PHP projects: vendor/bin/sait-rtc init
return [
    'secret' => env('RTC_SECRET', ''),
    'url' => env('RTC_URL', 'http://localhost:6001'), // the address that browsers use for the realtime server
    'host' => env('RTC_HOST', '127.0.0.1'),
    'port' => (int) env('RTC_PORT', 6001),
    'api_url' => env('RTC_API_URL', ''), // only when the realtime server runs on another computer

    'features' => ['voice', 'video', 'chat'],
    'origins' => env('RTC_ORIGINS', ''), // websites that may connect, with commas. Empty: the website in RTC_URL, on any port. *: all
    'one_way_contacts' => false, // true: only the contacts of the person who calls or writes count
    'max_participants' => 8,
    'max_file_size' => 25 * 1024 * 1024,
    'ring_timeout' => 30, // seconds
    'rate_limit' => true,
    'recheck_login' => 0, // seconds. 0: off

    'relay_only' => (bool) env('RTC_RELAY_ONLY', false),
    'stun_url' => env('STUN_URL', ''),
    'turn_url' => env('TURN_URL', ''),
    'turn_username' => env('TURN_USERNAME', ''),
    'turn_credential' => env('TURN_CREDENTIAL', ''),
    'turn_secret' => env('TURN_SECRET', ''),

    // The address where the browser gets its token, and what runs before it
    'token_path' => 'rtc/token',
    'middleware' => ['web', 'throttle:120,1,rtc'], // each user: 120 times in a minute
];
