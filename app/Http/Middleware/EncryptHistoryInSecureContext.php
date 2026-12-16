<?php

namespace App\Http\Middleware;

use App\Support\LoopbackAddress;
use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * A page that carries a secret (a new token, a signing secret, an address
 * with a token in it) keeps its props encrypted in the browser's history,
 * unreadable once its owner signs out. A browser encrypts only in a secure
 * context: over HTTPS or on the computer itself. Elsewhere Inertia's attempt
 * fails inside its history queue and the address bar and Back stop following
 * the pages, so a plain-HTTP visit from another computer gets the page as any
 * other.
 */
final class EncryptHistoryInSecureContext
{
    /** @param  Closure(Request): Response  $next */
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isSecure() || LoopbackAddress::isBrowserLoopback($request->url())) {
            Inertia::encryptHistory();
        }

        return $next($request);
    }
}
