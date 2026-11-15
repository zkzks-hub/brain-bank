<?php

/*
 * Deploys and alerts (docs/SETUP.md, "After each deploy" and "Alerts").
 */
return [

    // Cron runs `php artisan migrate --force` when a deploy brings new
    // migrations (App\Support\Deploy). false: the site shows "updating" until
    // someone runs it over SSH, and the Super Admin is emailed.
    'auto_migrate' => (bool) env('BRAINBANK_AUTO_MIGRATE', true),

    // Optional outside check: the scheduler opens this address every minute
    // (a "cron job monitor" such as healthchecks.io). When the pings stop,
    // that service emails you, even if the whole server or both cron lines
    // are down and Brain Bank cannot send anything itself. Empty: off.
    'ping_url' => env('BRAINBANK_PING_URL'),

    // The time zone of people who did not choose their own on My profile:
    // when their weekly email goes out and where their week and month start
    // (docs/KNOWLEDGE.md "Review app, part 4"). An unknown name means UTC.
    'timezone' => env('BRAINBANK_TIMEZONE', 'America/Toronto'),

];
