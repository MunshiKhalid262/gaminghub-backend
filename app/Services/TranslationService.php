<?php

namespace App\Services;

use App\Models\Translation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Exception;

class TranslationService
{
  /**
   * Get translation from lang files by key, automatically detecting language from Accept-Language header
   *
   * @param string $key Translation key (e.g., 'login_success')
   * @param string $section Section/file name (e.g., 'messages', 'auth') - defaults to 'messages'
   * @param array $replace Optional array of replacements for placeholders
   * @param string|null $fallbackLanguage Fallback language if translation not found (default: 'en')
   * @return string
   */
  public function getTranslationForApiResponse(
    string $key,
    string $section = 'messages',
    array $replace = [],
    ?string $fallbackLanguage = 'en'
  ): string {
    // Get language from Accept-Language header
    $language = $this->getLanguageFromHeader();
    Log::info(__METHOD__ . "(" . __LINE__ . "): Language detected: {$language}");
    // Validate language (only en and es supported)
    $supportedLanguages = config('app.supported_locales', ['en', 'es', 'zh', 'fr', 'de', 'it', 'ro']);
    if (!in_array($language, $supportedLanguages)) {
      Log::warning("Unsupported language from header: {$language}. Falling back to English.");
      $language = $fallbackLanguage;
    }

    // Build the translation key path: section.key
    $translationKey = "{$section}.{$key}";

    // Try to get translation for the requested language
    $translation = trans($translationKey, $replace, $language);

    // If translation not found and it's not the fallback language, try fallback
    if ($translation === $translationKey && $language !== $fallbackLanguage) {
      Log::debug("Translation not found for {$language}:{$translationKey}, trying fallback {$fallbackLanguage}");
      $translation = trans($translationKey, $replace, $fallbackLanguage);
    }

    // If still not found, return the key itself
    if ($translation === $translationKey) {
      Log::warning("Translation not found for key: {$translationKey} in language: {$language}");
      return $key; // Return just the key name as fallback
    }

    return $translation;
  }

  /**
   * Extract language code from Accept-Language header
   * Handles formats like: "en-US,en;q=0.9,es;q=0.8" or "es" or "en-US"
   *
   * @return string Language code (e.g., 'en', 'es')
   */
  protected function getLanguageFromHeader(): string
  {
    $request = request();
    $acceptLanguage = $request->header('Accept-Language', config('app.locale'));


    // Parse Accept-Language header
    // Format: "en-US,en;q=0.9,es;q=0.8" or "es" or "en-US"
    $languages = explode(',', $acceptLanguage);

    if (empty($languages)) {
      return 'en';
    }

    // Get the first language preference
    $primaryLanguage = trim($languages[0]);

    // Remove quality value if present (e.g., "en;q=0.9" -> "en")
    if (strpos($primaryLanguage, ';') !== false) {
      $primaryLanguage = trim(explode(';', $primaryLanguage)[0]);
    }

    // Extract base language code (e.g., "en-US" -> "en", "de-DE" -> "de")
    $languageCode = strtolower(explode('-', $primaryLanguage)[0]);

    // Validate and return supported language or default to 'en'
    $supportedLanguages = config('app.supported_locales', ['en', 'es', 'zh', 'fr', 'de', 'it', 'ro']);
    if (in_array($languageCode, $supportedLanguages)) {
      return $languageCode;
    }

    // If not supported, check if current app locale is supported
    $currentLocale = App::getLocale();
    if (in_array($currentLocale, $supportedLanguages)) {
      return $currentLocale;
    }

    return config('app.locale', 'en');
  }
}
