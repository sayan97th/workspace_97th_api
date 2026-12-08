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

    'mailgun' => [
        'domain' => env('MAILGUN_DOMAIN'),
        'secret' => env('MAILGUN_SECRET'),
        'endpoint' => env('MAILGUN_ENDPOINT', 'api.mailgun.net'),
        'scheme' => 'https',
    ],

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

    // Outgoing automation webhooks ("send a webhook"), private network hosts stay blocked unless
    // this is switched on, which only makes sense on a developer machine.
    'automation_webhooks' => [
        'allow_private_hosts' => env('AUTOMATION_WEBHOOKS_ALLOW_PRIVATE', false),
    ],

    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect' => env('GOOGLE_REDIRECT_URI'),
    ],

    // The main Slack app. Administration > Integrations > Slack can switch to other Slack
    // app credentials saved in the database, see App\Services\Slack\SlackAppCredentials.
    // The verification token is Slack's legacy check, requests are verified with the signing secret.
    'slack' => [
        // Empty means the product name, APP_NAME.
        'app_name' => env('SLACK_APP_NAME'),
        'app_id' => env('SLACK_APP_ID'),
        'client_id' => env('SLACK_CLIENT_ID'),
        'client_secret' => env('SLACK_CLIENT_SECRET'),
        'signing_secret' => env('SLACK_SIGNING_SECRET'),
        'verification_token' => env('SLACK_VERIFICATION_TOKEN'),
        'redirect_uri' => env('SLACK_REDIRECT_URI'),
    ],

];
