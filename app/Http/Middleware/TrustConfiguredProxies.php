<?php

namespace App\Http\Middleware;

use App\Support\Hardening\TrustedProxies;
use Illuminate\Http\Middleware\TrustProxies;

/**
 * Laravel's proxy trust, driven by the TRUSTED_PROXIES setting (config `security.trusted_proxies`) instead of a list
 * written in bootstrap/app.php. It replaces the framework middleware in the global stack. The setting is read when the
 * request arrives, not when the stack is built, because the stack is built before the environment is loaded.
 */
class TrustConfiguredProxies extends TrustProxies
{
    /**
     * @return array<int, string>|string|null
     */
    protected function proxies()
    {
        return TrustedProxies::parse(config('security.trusted_proxies'));
    }
}
