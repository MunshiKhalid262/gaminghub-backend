<?php

namespace App\Models\Traits;

use App\Models\Translation;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Log;

trait Translatable
{
    // Models should define protected array $translatable = ['name','description',...];

    public static function bootTranslatable()
    {


        static::saved(function ($model) {
            $fields = $model->translatable ?? [];
            if (empty($fields))
                return;

            $locale = config('translatable.default_locale', 'en');

            // Create translations after commit for new model
            if ($model->wasRecentlyCreated) {
                $model->getConnection()->afterCommit(function () use ($model, $fields, $locale) {
                    $translation = $model->translations()->firstOrCreate([], ['literals' => []]);
                    $literals = $translation->literals ?? [];
                    $literals[$locale] = $literals[$locale] ?? [];

                    foreach ($fields as $f) {
                        $value = $model->$f ?? $model->getOriginal($f);
                        if (!is_null($value)) {
                            $literals[$locale][$f] = $value;
                        }
                    }

                    $translation->update(['literals' => $literals]);
                    Log::debug('[Translatable][CREATE] Translations saved', ['id' => $model->id, 'literals' => $literals]);
                });
                return;
            }

            // UPDATE translations immediately inside transaction
            try {
                $translation = $model->translations()->firstOrCreate([], ['literals' => []]);
                $literals = $translation->literals ?? [];
                $literals[$locale] = $literals[$locale] ?? [];

                $dirtyFields = array_intersect(array_keys($model->getDirty()), $fields);
                if (!empty($dirtyFields)) {
                    foreach ($dirtyFields as $f) {
                        $literals[$locale][$f] = $model->$f; // save latest value
                    }

                    $translation->update(['literals' => $literals]);
                    Log::debug('[Translatable][UPDATE] Translations updated', [
                        'id' => $model->id,
                        'dirty_fields' => $dirtyFields,
                        'literals' => $literals
                    ]);
                } else {
                    Log::debug('[Translatable][UPDATE] No translatable fields dirty', [
                        'id' => $model->id,
                        'dirty' => $model->getDirty()
                    ]);
                }
            } catch (\Throwable $e) {
                Log::error('[Translatable][UPDATE] Failed to update translations', [
                    'id' => $model->id,
                    'error' => $e->getMessage()
                ]);
            }
        });



        // When a model is deleted, delete its translations record
        static::deleted(function ($model) {
            $model->translations()->delete();
        });
    }

    public function translations()
    {
        return $this->morphOne(Translation::class, 'translatable');
    }

    /**
     * Get translated value for attribute (returns null if not found)
     */
    public function getTranslatedValue(string $key, ?string $lang = null)
    {
        $lang = $lang ?: $this->detectLanguage();

        $translation = $this->relationLoaded('translations') ? $this->translations : $this->translations()->first();
        if (!$translation || !is_array($translation->literals))
            return null;

        return $translation->literals[$lang][$key] ?? null;
    }

    /**
     * Override attribute access
     */
    public function getAttribute($key)
    {
        // only try translations for explicitly declared $translatable fields
        $translatable = $this->translatable ?? [];
        if (is_array($translatable) && in_array($key, $translatable)) {
            $translated = $this->getTranslatedValue($key);
            if (!is_null($translated)) {
                return $translated;
            }
            // fallback to the raw stored attribute (avoids recursion)
            return $this->getOriginal($key);
        }

        return parent::getAttribute($key);
    }

    protected function detectLanguage(): string
    {
        // Try "Accept-Language" header (standard)
        $lang = request()->header('Accept-Language');

        // Fallback: try custom "Language" header (if you ever use it)
        if (!$lang) {
            $lang = request()->header('Language');
        }

        // Fallback: use app locale (set by SetLocale middleware)
        if (!$lang) {
            $lang = App::getLocale();
        }

        // Default to configured fallback
        $lang = $lang ?: config('translatable.default_locale', 'en');

        // Normalize format like "es-ES" → "es"
        return strtolower(substr($lang, 0, 2));
    }


    /**
     * Return list of locales (language keys) that have translation data saved in literals.
     * e.g. literals = {"en": {...}, "it": {...}, "ro": {...}} → returns ["en", "it", "ro"]
     *
     * @return array<string>
     */
    public function getAvailableTranslationLocales(): array
    {
        $translation = $this->translations()->first();

        if (!$translation) {
            return [];
        }

        $literals = $translation->literals;
        if (!is_array($literals) && !is_object($literals)) {
            return [];
        }

        $literals = (array) $literals;
        return array_values(array_keys(array_filter($literals, fn($v) => !empty($v))));
    }

    /**
     * Return all translatable fields for the current locale
     */
    public function getTranslations(?string $locale = null): array
    {
        $locale = $locale ?? $this->detectLanguage();

        $translation = $this->relationLoaded('translations') ? $this->translations : $this->translations()->first();

        if (!$translation || !is_array($translation->literals)) {
            return [];
        }

        return $translation->literals[$locale] ?? [];
    }

    /**
     * Apply translations to model attributes dynamically.
     * Useful when you want to replace base fields with localized values manually,
     * e.g., after querying a collection of models.
     */
    public function applyTranslations(?string $locale = null): void
    {
        $locale = $locale ?? $this->detectLanguage();
        $defaultLocale = config('translatable.default_locale', 'en');

        if ($locale === $defaultLocale) {
            return;
        }

        $translation = $this->relationLoaded('translations')
            ? $this->translations
            : $this->translations()->first();

        if (!$translation || !is_array($translation->literals)) {
            return;
        }

        $localized = $translation->literals[$locale] ?? [];

        if (empty($localized)) {
            return;
        }

        // Replace and sync attributes
        foreach ($this->translatable ?? [] as $field) {
            if (array_key_exists($field, $localized) && !empty($localized[$field])) {
                $this->{$field} = $localized[$field];
                $this->attributes[$field] = $localized[$field]; // <--- key fix
            }
        }

        Log::debug('[Translatable][APPLY] Applied translations', [
            'extra' => [
                'id' => $this->id,
                'locale' => $locale,
                'literals' => $localized
            ]
        ]);
    }

    public function applyAdTranslations(?string $locale = null): void
    {
        $locale = $locale ?? $this->detectLanguage();
        $defaultLocale = config('translatable.default_locale', 'en');

        $translation = $this->relationLoaded('translations')
            ? $this->translations
            : $this->translations()->first();

        if (!$translation || !is_array($translation->literals)) {
            return;
        }

        $localized = $translation->literals[$locale] ?? [];

        if (empty($localized)) {
            return;
        }

        // 1️⃣ Apply content translations (title, media_url, etc.)
        foreach ($this->translatable ?? [] as $field) {
            if (array_key_exists($field, $localized)) {
                $this->{$field} = $localized[$field];
                $this->attributes[$field] = $localized[$field];
            }
        }

        // 2️⃣ Apply metrics from translations (ALL locales, including default)
        foreach (['clicks', 'impressions'] as $metric) {
            if (array_key_exists($metric, $localized)) {
                $this->{$metric} = (int) $localized[$metric];
                $this->attributes[$metric] = (int) $localized[$metric];
            }
        }

        Log::debug('[Translatable][APPLY] Applied translations', [
            'id'     => $this->id,
            'locale' => $locale,
            'fields' => array_keys($localized),
        ]);
    }
}
