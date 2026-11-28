<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Public pages are the same for every visitor: Cloudflare may keep them for a while, so the server
 * only builds each one once per window instead of for every visit (and every bot).
 *
 * Routes using it also drop the session (SESSION_MIDDLEWARE): a Set-Cookie on every page kept
 * Cloudflare from caching anything. Only the contact form needs a session, for its CSRF token.
 */
class PublicCache
{
    /** Seconds Cloudflare keeps a page; listings are reindexed every hour. */
    public const EDGE_SECONDS = 900;

    public const SESSION_MIDDLEWARE = [
        \Illuminate\Cookie\Middleware\EncryptCookies::class,
        \Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
        \Illuminate\Session\Middleware\StartSession::class,
        \Illuminate\View\Middleware\ShareErrorsFromSession::class,
        \Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class,
    ];

    private const CACHEABLE_STATUS = [200, 301, 404, 410];

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if ($request->isMethodCacheable()
            && in_array($response->getStatusCode(), self::CACHEABLE_STATUS, true)
            && $response->headers->getCookies() === []) {
            // Browsers revalidate every time; only the CDN keeps the copy.
            $response->headers->set('Cache-Control', 'public, max-age=0, s-maxage=' . self::EDGE_SECONDS);
            $response->headers->remove('Expires');
        }

        return $response;
    }
}
