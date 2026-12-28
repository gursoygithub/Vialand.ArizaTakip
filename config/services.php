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

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'resend' => [
        'key' => env('RESEND_KEY'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    // Pushes handed to GYS's Notification service over Kafka (same broker
    // account as the HR feed) instead of sending with a Firebase key.
    'gys_push' => [
        'enabled' => (bool) env('PUSH_VIA_GYS', false),
        'topic' => env('PUSH_GYS_TOPIC', 'erp.notification.requested.v1'),
        'tenant_id' => env('PUSH_GYS_TENANT_ID', 'fdd50a99-b157-4222-933c-760f69ea3b1a'),
        'template' => env('PUSH_GYS_TEMPLATE', 'ticket.push'),
        'source' => 'gys-ticketmanagement',
        // Phones: to the person's devices registered by the GYS app (UserId =
        // Keycloak id). Off: to the tokens the app sent us.
        'phones_by_person' => (bool) env('PUSH_GYS_PHONES_BY_PERSON', true),
    ],

    'firebase' => [
        'credentials' => env('FIREBASE_CREDENTIALS'),
        // Direct Firebase sending to phones; unused while GYS sends pushes (gys_push).
        'mobile_credentials' => env('FIREBASE_MOBILE_CREDENTIALS'),
        // Test sites: every phone push goes to these people only (exact names, comma separated).
        'push_only_to' => env('PUSH_ONLY_TO'),
        'api_key' => env('FIREBASE_API_KEY'),
        'auth_domain' => env('FIREBASE_AUTH_DOMAIN'),
        'project_id' => env('FIREBASE_PROJECT_ID'),
        'storage_bucket' => env('FIREBASE_STORAGE_BUCKET'),
        'messaging_sender_id' => env('FIREBASE_MESSAGING_SENDER_ID'),
        'app_id' => env('FIREBASE_APP_ID'),
        'vapid_key' => env('FIREBASE_VAPID_KEY'),
    ],

    // Our other site (test <-> production), on another server: each watches
    // the other's /health and tells when it is down.
    'peer' => [
        'url' => env('PEER_SITE_URL'),
    ],

    /*
     * Keycloak SSO (GYS). The secret lives only in the server's .env.
     */
    'keycloak' => [
        'enabled' => (bool) env('KEYCLOAK_ENABLED', false),
        'base_url' => env('KEYCLOAK_BASE_URL'),
        'realms' => env('KEYCLOAK_REALM'),
        'client_id' => env('KEYCLOAK_CLIENT_ID'),
        'client_secret' => env('KEYCLOAK_CLIENT_SECRET'),
        'redirect' => env('KEYCLOAK_REDIRECT_URI'),
    ],

];
