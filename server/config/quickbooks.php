<?php

/*
 * -------------------------------------------
 * QuickBooks Online Extension Configuration
 * -------------------------------------------
 *
 * Fleetbase Cloud and any instance that sets QUICKBOOKS_CLIENT_ID and QUICKBOOKS_CLIENT_SECRET use
 * the Intuit app named here. A self-hosted instance that leaves them empty enters its own Intuit
 * app's keys in the console (Admin > QuickBooks Online), and Ledger keeps them encrypted.
 * The environment always wins, so an operator can lock the credentials down.
 */
return [
    'api' => [
        'version' => '0.1.0',
        'routing' => [
            'prefix'          => 'quickbooks',
            'internal_prefix' => 'int',
        ],
    ],

    'client_id'     => env('QUICKBOOKS_CLIENT_ID'),
    'client_secret' => env('QUICKBOOKS_CLIENT_SECRET'),

    // The verifier token from the Webhooks page of the Intuit app. With it, and a Ledger that takes
    // webhooks, payments recorded in QuickBooks are read back when Intuit says they changed (and
    // once a day besides). Only read when the keys above come from the environment.
    'webhook_verifier_token' => env('QUICKBOOKS_WEBHOOK_VERIFIER_TOKEN'),

    // Which of Intuit's two sets of keys these are: `production` keys reach real companies,
    // `sandbox` (Intuit calls them development keys) reach sandbox companies only. It decides
    // which API address is called. Only read when the keys above come from the environment;
    // keys saved in the console carry their own choice.
    'environment' => env('QUICKBOOKS_ENVIRONMENT', 'production'),

    // Ledger builds the redirect URI as {base}/ledger/accounting/quickbooks/callback. Set this only
    // when Intuit must send the browser somewhere else (a proxy in front of the API, say); it has
    // to be exactly what is registered in the Intuit app, and it still has to reach that route.
    'redirect_uri' => env('QUICKBOOKS_REDIRECT_URI'),

    // Intuit's endpoints. They only change for tests.
    'authorize_url' => env('QUICKBOOKS_AUTHORIZE_URL', 'https://appcenter.intuit.com/connect/oauth2'),
    'token_url'     => env('QUICKBOOKS_TOKEN_URL', 'https://oauth.platform.intuit.com/oauth2/v1/tokens/bearer'),
    'revoke_url'    => env('QUICKBOOKS_REVOKE_URL', 'https://developer.api.intuit.com/v2/oauth2/tokens/revoke'),
    'api_urls'      => [
        'production' => env('QUICKBOOKS_API_URL', 'https://quickbooks.api.intuit.com'),
        'sandbox'    => env('QUICKBOOKS_SANDBOX_API_URL', 'https://sandbox-quickbooks.api.intuit.com'),
    ],

    // Where a record opens in QuickBooks Online.
    'app_urls' => [
        'production' => 'https://app.qbo.intuit.com',
        'sandbox'    => 'https://app.sandbox.qbo.intuit.com',
    ],

    // The one permission the sync needs: read and write accounting data.
    'scopes' => ['com.intuit.quickbooks.accounting'],

    // The version of the Accounting API's fields every call asks for.
    'minor_version' => (int) env('QUICKBOOKS_MINOR_VERSION', 75),

    // Seconds to wait for QuickBooks before giving up on a call.
    'timeout' => (int) env('QUICKBOOKS_TIMEOUT', 45),

    // Seconds sync waits after QuickBooks says a company is over its limit of calls.
    'throttle_wait' => (int) env('QUICKBOOKS_THROTTLE_WAIT', 60),

    // The product or service put on every invoice line, unless a connection names its own.
    'item_name' => env('QUICKBOOKS_ITEM_NAME', 'Fleetbase services'),
];
