<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class TrustedProxies extends TrustProxies
{
    public function handle(Request $request, Closure $next): Response
    {
        $request::setTrustedProxies(self::configured(), $this->headers());

        return $next($request);
    }

    protected function proxies(): array
    {
        return self::configured();
    }

    public static function configured(): array
    {
        $proxies = config('operations.trusted_proxies', []);
        if (! is_array($proxies) || count($proxies) > 16) {
            return [];
        }
        foreach ($proxies as $proxy) {
            if (! is_string($proxy)) {
                return [];
            }
            $parts = explode('/', $proxy);
            $address = $parts[0];
            if (count($parts) > 2 || filter_var($address, FILTER_VALIDATE_IP) === false
                || (isset($parts[1]) && (preg_match('/^[0-9]{1,3}$/D', $parts[1]) !== 1 || (int) $parts[1] < 1 || (int) $parts[1] > (str_contains($address, ':') ? 128 : 32)))) {
                return [];
            }
        }

        return $proxies;
    }

    protected function headers(): int
    {
        return Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_HOST | Request::HEADER_X_FORWARDED_PORT | Request::HEADER_X_FORWARDED_PROTO;
    }
}
