<?php
declare(strict_types=1);

namespace Rookery\Security;

use Rookery\Http\Response;

/** Security headers applied to every PHP-generated response. */
final class Headers
{
    public const CSP = "default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; "
        . "font-src 'self'; connect-src 'self'; manifest-src 'self'; worker-src 'self'; "
        . "object-src 'none'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'";

    public static function apply(Response $response, bool $secure): void
    {
        $response->headers += [
            'Content-Security-Policy' => self::CSP,
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'no-referrer',
            'X-Frame-Options' => 'DENY',
            'Cross-Origin-Opener-Policy' => 'same-origin',
            'Cross-Origin-Resource-Policy' => 'same-origin',
            'Permissions-Policy' => 'camera=(), microphone=(), geolocation=(), payment=(), usb=()',
        ];
        if ($secure) {
            $response->headers['Strict-Transport-Security'] = 'max-age=31536000; includeSubDomains';
        }
    }
}
