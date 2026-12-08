<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SecurityHeaders
{
    /**
     * Handle an incoming request.
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        // Prevent page from being displayed in an iframe (Clickjacking protection)
        $response->headers->set('X-Frame-Options', 'SAMEORIGIN');
        
        // Prevent browser from trying to guess MIME types
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        
        // Enable basic XSS filter
        $response->headers->set('X-XSS-Protection', '1; mode=block');
        
        // Control how much referrer information is passed
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');

        // Enforce HSTS over HTTPS / production
        if ($request->secure() || app()->environment('production')) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }
        
        // SEC-007: Tightened Content Security Policy (explicit trusted CDN allowlist)
        $csp = "default-src 'self' data: blob:; " .
               "script-src 'self' 'unsafe-inline' https://cdn.jsdelivr.net https://cdnjs.cloudflare.com https://code.jquery.com https://unpkg.com https://cdn.tailwindcss.com; " .
               "script-src-elem 'self' 'unsafe-inline' https://cdn.jsdelivr.net https://cdnjs.cloudflare.com https://code.jquery.com https://unpkg.com https://cdn.tailwindcss.com; " .
               "style-src 'self' 'unsafe-inline' https://cdn.jsdelivr.net https://cdnjs.cloudflare.com https://fonts.googleapis.com https://cdn.tailwindcss.com; " .
               "style-src-elem 'self' 'unsafe-inline' https://cdn.jsdelivr.net https://cdnjs.cloudflare.com https://fonts.googleapis.com https://cdn.tailwindcss.com; " .
               "font-src 'self' data: https://cdnjs.cloudflare.com https://fonts.gstatic.com https://cdn.jsdelivr.net; " .
               "img-src 'self' data: https: blob:; " .
               "frame-src 'self' https:; " .
               "frame-ancestors 'self'; " .
               "object-src 'none'; " .
               "base-uri 'self'; " .
               "form-action 'self'; " .
               "connect-src 'self' https:;";
        
        $response->headers->set('Content-Security-Policy', $csp);

        return $response;
    }
}
