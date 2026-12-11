<?php

namespace Fleetbase\QuickBooks\Http\Controllers;

use Illuminate\Http\Response;
use Illuminate\Routing\Controller;

/**
 * The page Intuit sends a user to after they disconnect the app from inside QuickBooks.
 *
 * It is public and changes nothing: anyone can open it, so it does not act on what the address
 * says. Ledger learns of the disconnection from QuickBooks itself, on the next call it makes,
 * and then asks the user to reconnect.
 */
class QuickBooksPageController extends Controller
{
    public function disconnected(): Response
    {
        $html = <<<'HTML'
            <!doctype html>
            <html lang="en">
            <head>
                <meta charset="utf-8">
                <meta name="viewport" content="width=device-width, initial-scale=1">
                <meta name="robots" content="noindex">
                <title>QuickBooks disconnected</title>
                <style>
                    body { font-family: system-ui, -apple-system, "Segoe UI", sans-serif; background: #f8fafc; color: #0f172a; margin: 0; }
                    main { max-width: 32rem; margin: 12vh auto; padding: 2rem; background: #fff; border: 1px solid #e2e8f0; border-radius: 0.75rem; }
                    h1 { font-size: 1.25rem; margin: 0 0 0.75rem; }
                    p { line-height: 1.5; margin: 0 0 0.75rem; color: #334155; }
                </style>
            </head>
            <body>
                <main>
                    <h1>QuickBooks is disconnected</h1>
                    <p>Fleetbase no longer has access to this QuickBooks company. Invoices and payments stop syncing, and nothing that was already sent is removed from QuickBooks.</p>
                    <p>To connect again, open Ledger in Fleetbase, go to Settings, then Accounting sync, and choose Connect to QuickBooks.</p>
                </main>
            </body>
            </html>
            HTML;

        return new Response($html, 200, ['Content-Type' => 'text/html; charset=utf-8']);
    }
}
