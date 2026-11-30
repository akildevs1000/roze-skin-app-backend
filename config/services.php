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
        'scheme' => 'https',
    ],

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    /*
     * The shared secret the v2 panel (v2.rozeskin.com) sends to book EMX
     * shipments through this app. The same value sits in v2's .env. Empty
     * switches the endpoint off. See EmxShipmentController.
     */
    'emx_bridge' => [
        'key' => env('EMX_BRIDGE_KEY', ''),
    ],

    /*
     * Where track:emx asks for an EMX parcel's events: the emx-order-tracker
     * service the customer tracking page uses too. See EmxTrackingService.
     */
    'emx_tracking' => [
        'url' => env('EMX_TRACKING_URL', 'https://emx.rozeskin.com/track'),
    ],

];
