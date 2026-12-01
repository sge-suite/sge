<?php

$proxies = env('TRUSTED_PROXIES');

if (is_string($proxies)) {
    $proxies = trim($proxies);

    if ($proxies === '') {
        $proxies = null;
    } elseif ($proxies !== '*' && $proxies !== '**') {
        $proxies = array_values(array_filter(
            array_map('trim', explode(',', $proxies)),
            static fn (string $ip): bool => $ip !== '',
        ));

        $proxies = $proxies === [] ? null : $proxies;
    }
}

return [

    /*
    |--------------------------------------------------------------------------
    | Trusted Proxies
    |--------------------------------------------------------------------------
    |
    | Configure the reverse proxy IP addresses or CIDR ranges trusted by
    | Laravel's TrustProxies middleware (comma-separated, "REMOTE_ADDR",
    | or "*" when behind a trusted edge/proxy). Leave empty when the web
    | server serves PHP-FPM directly without a reverse proxy in front.
    |
    */

    'proxies' => $proxies,

];
