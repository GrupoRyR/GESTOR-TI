<?php

/*
|--------------------------------------------------------------------------
| Daily digest
|--------------------------------------------------------------------------
|
| This is the DEFAULT time of the digest, in America/Bogota; an Admin can override it on screen
| (settings table, see App\Mail\Digest\DigestSchedule). `digest:send` runs once a day at or after
| the effective time and covers everything recorded in the audit log since the previous digest.
| The value is "HH:MM", 24 hours; anything else falls back to 06:00 (with one warning in the log).
|
*/

return [

    'time' => env('DIGEST_TIME', '06:00'),

    // Most audit entries one digest covers. A bigger backlog drains over successive runs (the e-mail says
    // how much is left), which keeps memory bounded however long the log grew before the first digest.
    'max_entries' => 2000,

];
