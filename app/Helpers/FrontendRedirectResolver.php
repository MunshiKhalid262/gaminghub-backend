<?php

namespace App\Helpers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class FrontendRedirectResolver
{
    public static function resolveByLocale(string $locale): string
    {
        /*
        https://realorvirtual.com
https://www.realorvirtual.de
https://www.realorvirtual.fr
         */
        return match ($locale) {
            'en' => 'https://realorvirtual.com',
            'es' => 'https://realorvirtual.es',
            'it' => 'https://realorvirtual.it',
            'ro' => 'https://realorvirtual.ro',
            'de' => 'https://www.realorvirtual.de',
            'fr' => 'https://www.realorvirtual.fr',
            'local' => 'http://localhost:3000',
            default => rtrim(config('frontend.default'), '/'),
        };
    }

    public static function resolve(Request $request): string
    {
        Log::info('[FrontendResolver] Resolving frontend redirect', ['data' => [
            'request_host' => $request->getHost(),
            'origin'       => $request->headers->get('origin'),
            'referer'      => $request->headers->get('referer'),
            'query'        => $request->query(),
        ]]);

        // 1️⃣ Explicit override
        if ($frontend = $request->query('frontend')) {
            Log::info('[FrontendResolver] Using explicit frontend param', ['data' => [
                'frontend' => $frontend,
            ]]);

            return self::normalize($frontend);
        }

        // 2️⃣ Origin header
        if ($origin = $request->headers->get('origin')) {
            $resolved = self::resolveFromUrl($origin);

            Log::info('[FrontendResolver] Checked Origin header', ['data' => [
                'origin'   => $origin,
                'resolved' => $resolved,
            ]]);

            return $resolved;
        }

        // 3️⃣ Referer header
        if ($referer = $request->headers->get('referer')) {
            $resolved = self::resolveFromUrl($referer);

            Log::info('[FrontendResolver] Checked Referer header', ['data' => [
                'referer'  => $referer,
                'resolved' => $resolved,
            ]]);

            return $resolved;
        }

        // 4️⃣ Fallback
        Log::warning('[FrontendResolver] Falling back to default frontend', ['data' => [
            'default_frontend' => config('frontend.default'),
        ]]);

        return rtrim(config('frontend.default'), '/');
    }

    private static function resolveFromUrl(string $url): string
    {
        $host = parse_url($url, PHP_URL_HOST);

        Log::debug('[FrontendResolver] Resolving from URL', ['data' => [
            'url'  => $url,
            'host' => $host,
        ]]);

        if (!$host) {
            Log::warning('[FrontendResolver] URL has no host, using fallback');
            return rtrim(config('frontend.default'), '/');
        }

        $normalizedHost = preg_replace('/^www\./', '', $host);

        foreach (config('frontend.domains') as $domain => $frontendUrl) {
            if ($normalizedHost === $domain) {
                Log::info('[FrontendResolver] Domain matched', ['data' => [
                    'host'        => $normalizedHost,
                    'frontendUrl' => $frontendUrl,
                ]]);

                return rtrim($frontendUrl, '/');
            }
        }

        // Local special case
        if (in_array($normalizedHost, ['localhost', '127.0.0.1'], true)) {
            Log::info('[FrontendResolver] Localhost detected host: ' . $normalizedHost);

            return self::normalize($url);
        }

        Log::warning('[FrontendResolver] No domain match found', ['data' => [
            'host'   => $normalizedHost,
            'known' => array_keys(config('frontend.domains')),
        ]]);

        return rtrim(config('frontend.default'), '/');
    }

    private static function normalize(string $url): string
    {
        return rtrim($url, '/');
    }
}
