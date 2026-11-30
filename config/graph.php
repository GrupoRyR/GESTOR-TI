<?php

/*
|--------------------------------------------------------------------------
| Outgoing mail through Microsoft Graph
|--------------------------------------------------------------------------
|
| The app sends mail as a service mailbox that lives in the Segurex Entra
| tenant, with the application permission Mail.Send (client-credentials flow;
| an Application Access Policy limits the app registration to that mailbox).
| Nothing is sent while GRAPH_MAIL_ENABLED is false: queued messages simply
| wait in the outbox. Secrets come only from the environment.
|
| GRAPH_CLIENT_ID / GRAPH_CLIENT_SECRET may belong to the same app
| registration as the sign-in one (MICROSOFT_CLIENT_ID / _SECRET), but they are
| read from their own keys so the two can be rotated or split independently.
|
*/

$requireAuth = env('GRAPH_INBOUND_REQUIRE_AUTH', true);

return [

    // Master switch. Off by default: messages stay "pending" in the outbox. Parsed as a boolean,
    // so only true-ish values (true, 1, on, yes) enable it; "off", "no" or a typo never do.
    'enabled' => filter_var(env('GRAPH_MAIL_ENABLED', false), FILTER_VALIDATE_BOOLEAN),

    // Directory (tenant) id of the Segurex tenant that owns the mailbox.
    'tenant_id' => env('GRAPH_TENANT_ID'),

    'client_id' => env('GRAPH_CLIENT_ID'),

    'client_secret' => env('GRAPH_CLIENT_SECRET'),

    // The sender address (the service mailbox). Replies go to it as well.
    'mailbox' => env('MAIL_GRAPH_MAILBOX'),

    'login_base' => 'https://login.microsoftonline.com',

    'graph_base' => 'https://graph.microsoft.com/v1.0',

    // Seconds for the whole request, and for opening the connection.
    'timeout' => 10,

    'connect_timeout' => 5,

    /*
    |--------------------------------------------------------------------------
    | Replies by e-mail (inbound)
    |--------------------------------------------------------------------------
    |
    | Replies to the app's e-mails become comments. The service mailbox is polled with
    | the application permission Mail.Read ONLY (messages are never marked as read; the
    | `inbound_messages` ledger is the memory). Nothing is read while "enabled" is false.
    |
    */
    'inbound' => [

        // Master switch, off by default. Parsed as a boolean: only true, 1, on or yes enable it.
        'enabled' => filter_var(env('GRAPH_INBOUND_ENABLED', false), FILTER_VALIDATE_BOOLEAN),

        // The mail folder to poll: `inbox`, or a Graph folder id (letters, digits, "=", "_", "-").
        // Any other well-known folder name is refused by the reader. An empty value means the inbox.
        'folder' => (string) (env('GRAPH_INBOUND_FOLDER') ?: 'inbox'),

        // A poll lists LIGHT references (id, Message-ID, date) page by page and then fetches each message the
        // ledger does not know by itself. "page_size" and "max_pages" bound the listing (100 x 20 = 2,000 ids
        // per run); "max_messages_per_run" bounds the full messages (with their bodies) fetched per run.
        'page_size' => 100,
        'max_pages' => 20,
        'max_messages_per_run' => 25,

        // Besides reading forward from its cursor, each poll also looks this many minutes BEFORE the cursor
        // for messages that were delivered late; the ledger makes the overlap harmless. A message that
        // shows up later than this is missed.
        'overlap_minutes' => 60,

        // Require the receiving server's SPF/DKIM/DMARC verdict to pass before a reply becomes a
        // comment (the From header can be forged). Fail closed: only an explicit false-ish value
        // (false, 0, off, no) turns it off; an empty or mistyped value keeps it on.
        // (env() already turns the text "false" into a boolean, hence the two checks.)
        'require_authentication' => ! (
            $requireAuth === false
            || (is_string($requireAuth) && in_array(strtolower(trim($requireAuth)), ['0', 'false', 'off', 'no'], true))
        ),

        // Comments that one sender address may create in an hour.
        'max_comments_per_sender_per_hour' => 20,

        // Seconds after which a poll stops STARTING new work (it is clamped to 30..240 so a run always ends
        // inside the 300-second lock even when its last iteration is a slow one); what is left is picked up by the next run.
        'time_budget_seconds' => 200,

    ],

];
