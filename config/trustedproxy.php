<?php

/*
 * Proxies in front of the site whose X-Forwarded-For header is believed
 * (quality review M7). Sign-in limits count attempts per visitor address, so
 * this must be right: with a proxy that is not listed, every visitor looks like
 * the proxy and one person's failures slow everyone down.
 *
 * TRUSTED_PROXIES in the settings file: empty (the default) when visitors reach
 * PHP directly; otherwise the proxy's addresses or ranges, comma separated.
 * "*" (trust anyone) is ignored on purpose: it would let any visitor choose
 * their own address. `php artisan brainbank:check` shows what sign-ins saw.
 */
$proxies = array_values(array_filter(
    array_map('trim', explode(',', (string) env('TRUSTED_PROXIES', ''))),
    fn (string $proxy) => filter_var(explode('/', $proxy, 2)[0], FILTER_VALIDATE_IP) !== false,
));

return [
    'proxies' => $proxies ?: null,
];
