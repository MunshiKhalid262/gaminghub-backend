<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Log;

class SetLocale
{
    /**
     * Handle an incoming request.
     */
    public function handle(Request $request, Closure $next)
    {
        $header = $request->header('Accept-Language', config('app.locale'));
        $supported = config('app.supported_locales', ['en', 'zh', 'de', 'fr', 'es', 'it', 'ro']);

        // Parse Accept-Language (e.g. "en-GB,en-US;q=0.9,en;q=0.8") and pick first supported
        $locale = $this->resolveLocale($header, $supported);

        App::setLocale($locale);
        Log::debug(__METHOD__ . ": Locale set to {$locale}");

        return $next($request);
    }

    /**
     * From Accept-Language header string, return first supported locale or app default.
     */
    private function resolveLocale(string $header, array $supported): string
    {
        $default = config('app.locale', 'en');
        if (empty(trim($header))) {
            return $default;
        }
        $parts = array_map('trim', explode(',', $header));
        foreach ($parts as $part) {
            $code = preg_replace('/;.*/', '', $part);
            $code = trim($code);
            if ($code === '') {
                continue;
            }
            if (in_array($code, $supported, true)) {
                return $code;
            }
            $primary = explode('-', $code)[0] ?? $code;
            if (in_array($primary, $supported, true)) {
                return $primary;
            }
        }
        return $default;
    }
}
