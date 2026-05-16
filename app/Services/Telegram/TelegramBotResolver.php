<?php

namespace App\Services\Telegram;

use Illuminate\Support\Facades\Log;

class TelegramBotResolver
{
    public static function resolve(string $locale): array
    {
        $bots = config('services.telegram.bots');

        if (!isset($bots[$locale])) {
            Log::warning('[TelegramBotResolver] Bot not found for locale', [
                'locale' => $locale,
                'available' => array_keys($bots),
            ]);

            throw new \RuntimeException("Telegram bot not configured for locale: {$locale}");
        }

        return $bots[$locale];
    }
}
