<?php

namespace App\Helpers;

use Exception;
use Illuminate\Support\Facades\App;
use App\Models\Translation;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

class TranslationHelper
{
    /**
     * Recursively replace keys with values from translations.literals.<locale>
     * and remove the translations key.
     *
     * @param mixed $data
     * @param string|null $locale Optional, defaults to current Laravel locale.
     * @param string $path       Debug path for nested structures.
     * @return mixed
     */
    public static function applyTranslations($data, ?string $locale = null, string $path = 'root')
    {
        // Use current Laravel locale dynamically if not provided
        $locale = $locale ?? App::getLocale();

        Log::debug("TranslationHelper::applyTranslations - Processing path: '{$path}', locale: '{$locale}'");

        if (is_array($data)) {
            foreach ($data as $key => $value) {
                $currentPath = "{$path}.{$key}";

                // If this element contains a translations block for the locale
                if (is_array($value) && isset($value['translations']['literals'][$locale])) {
                    Log::debug("Found translations at '{$currentPath}' for locale '{$locale}'");

                    // Merge translated values into the parent
                    $originalKeys = array_keys($value);
                    $translatedKeys = array_keys($value['translations']['literals'][$locale]);
                    Log::debug("Merging keys at '{$currentPath}' - Original keys: " . json_encode($originalKeys) .
                        ", Translated keys: " . json_encode($translatedKeys));

                    $data[$key] = array_merge($value, $value['translations']['literals'][$locale]);

                    // Remove the translations block
                    unset($data[$key]['translations']);
                    Log::debug("Removed translations block at '{$currentPath}'");

                    // Recurse for nested arrays
                    $data[$key] = self::applyTranslations($data[$key], $locale, $currentPath);
                } else {
                    // Continue recursion for deeper structures
                    $data[$key] = self::applyTranslations($value, $locale, $currentPath);
                }
            }
        } elseif (is_object($data)) {
            // If data is an object (e.g., Eloquent resource converted to array), log a warning
            $converted = method_exists($data, 'toArray') ? $data->toArray() : (array) $data;
            Log::debug("Converted object at '{$path}' to array before processing.");
            // Log::debug("Converted array: " . json_encode($converted));
            return self::applyTranslations($converted, $locale, $path);
        }

        return $data;
    }

    /**
     * Recursively apply translations to Eloquent models or collections.
     * Replaces original attributes with translated values and removes 'translations' relation.
     *
     * @param mixed $data
     * @param string|null $locale Optional, defaults to current Laravel locale.
     * @param string $path Debug path for nested structures.
     * @return mixed
     */
    public static function applyToModels($data, ?string $locale = null, string $path = 'root')
    {
        $locale = $locale ?? App::getLocale();

        Log::debug("TranslationHelperV2::applyToModels - Processing path: '{$path}', locale: '{$locale}'");

        // Eloquent Model
        if ($data instanceof Model) {
            // Apply translation for this model if translations loaded
            if ($data->relationLoaded('translations') && $data->translations) {
                $literals = $data->translations->literals[$locale] ?? [];

                foreach ($literals as $key => $val) {
                    $data->$key = $val; // Replace parent attribute
                }

                // Remove the translations relation so it does not appear in output
                $data->setRelation('translations', null);
            }

            // Recurse into loaded relationships
            foreach ($data->getRelations() as $relationName => $relationValue) {
                $data->$relationName = self::applyToModels($relationValue, $locale, $path . '.' . $relationName);
            }

            return $data;
        }

        // Eloquent Collection or support Collection
        if ($data instanceof Collection) {
            return $data->map(fn($item) => self::applyToModels($item, $locale, $path));
        }

        // Array of data (fallback)
        if (is_array($data)) {
            foreach ($data as $key => $value) {
                // Handle 'translations' key like in original helper
                if ($key === 'translations' && isset($value['literals'][$locale])) {
                    $data = array_merge($data, $value['literals'][$locale]);
                    unset($data['translations']);
                } else {
                    $data[$key] = self::applyToModels($value, $locale, $path . '.' . $key);
                }
            }
            return $data;
        }

        // For primitive values, return as-is
        return $data;
    }

    /**
     * Update translations for a model using only fields from config/translatable.php.
     *
     * @param \Illuminate\Database\Eloquent\Model $model
     * @param \Illuminate\Http\Request|array $data  Request or array containing possible field values.
     * @param string $locale                        Locale code (e.g., 'en', 'es').
     * @return Translation|null
     */
    public static function updateLiteralsFromConfig($model, $data, ?string $locale = null)
    {
        $locale = $locale ?? App::getLocale();
        $modelClass = get_class($model);
        $allConfigs = config('translatable.models', []);
        $fields = $allConfigs[$modelClass]['fields'] ?? [];

        if (empty($fields)) {
            Log::warning(__METHOD__ . ": No translatable fields configured for {$modelClass}");
            return null;
        }

        $data = $data instanceof \Illuminate\Http\Request ? $data->all() : (array) $data;
        $filteredFields = array_intersect_key($data, array_flip($fields));

        if (empty($filteredFields)) {
            Log::info(__METHOD__ . ": No matching translatable fields provided for {$modelClass}");
            return null;
        }

        Log::info(__METHOD__ . ": Updating translations", [
            'model' => $modelClass,
            'id' => $model->id,
            'locale' => $locale,
            'fields' => $filteredFields
        ]);

        // DB::beginTransaction();
        try {
            // Only one row per model
            $translation = $model->translations()->firstOrCreate([], ['literals' => []]);

            // Ensure literals is an array
            $literals = is_array($translation->literals)
                ? $translation->literals
                : json_decode($translation->literals ?? '{}', true);

            if (!is_array($literals)) {
                $literals = [];
            }

            // Merge for the current locale
            $literals[$locale] = array_merge($literals[$locale] ?? [], $filteredFields);

            $translation->update(['literals' => $literals]);

            // DB::commit();

            Log::info(__METHOD__ . ": Translations updated successfully", [
                'translation_id' => $translation->id,
                'new_literals' => $literals
            ]);

            return $translation;
        } catch (Exception $e) {
            // DB::rollBack();
            Log::error(__METHOD__ . ": Failed to update translations", [
                'error' => $e->getMessage(),
                'model' => $modelClass,
                'id' => $model->id
            ]);
            return null;
        }
    }

    public static function updateLiteralsWithmedia($model, $data, ?string $locale = null)
    {
        $locale = $locale ?? App::getLocale();

        $modelClass = get_class($model);
        $fields = config('translatable.models')[$modelClass]['fields'] ?? [];

        if (empty($fields)) {
            Log::warning(__METHOD__ . ": No translatable fields for {$modelClass}");
            return null;
        }

        $data = (array) $data;
        $filteredFields = array_intersect_key($data, array_flip($fields));

        if (empty($filteredFields)) {
            Log::info(__METHOD__ . ": No translatable payload for {$modelClass}");
            return null;
        }

        // Prevent accidental media wipe
        if (array_key_exists('media_url', $filteredFields) && empty($filteredFields['media_url'])) {
            unset($filteredFields['media_url']);
        }

        Log::debug(__METHOD__ . ": Updating translations", [
            'model' => $modelClass,
            'id' => $model->id,
            'locale' => $locale,
            'fields' => $filteredFields,
        ]);

        $translation = $model->translations()->firstOrCreate([], ['literals' => []]);

        $literals = is_array($translation->literals)
            ? $translation->literals
            : json_decode($translation->literals ?? '{}', true);

        $literals[$locale] = array_merge($literals[$locale] ?? [], $filteredFields);

        $translation->update(['literals' => $literals]);

        return $translation;
    }

    /**
     * Sync the model's current attribute values into its translations for the specified locale.
     * @param \Illuminate\Database\Eloquent\Model $model
     * @param string|null $locale Optional locale, defaults to 'en'.
     * @return void
     */

    public static function sync(Model $model, ?string $locale = null): void
    {
        try {
            $config = config('translatable.models')[get_class($model)] ?? null;

            if (!$config) {
                Log::warning("No translation config found for model: " . get_class($model));
                return;
            }

            $fields = $config['fields'] ?? ($model::$translatable ?? []);
            if (empty($fields)) {
                Log::warning("No translatable fields defined for model: " . get_class($model));
                return;
            }

            $defaultLocale = config('translatable.default_locale', 'en');
            $locale = $locale ?: $defaultLocale;

            $data = [];
            foreach ($fields as $field) {
                $data[$field] = $model->getOriginal($field);
            }

            $translation = $model->translations()->first();

            if ($translation) {
                $literals = $translation->literals ?? [];
                $literals[$locale] = array_merge($literals[$locale] ?? [], $data);
                $translation->update(['literals' => $literals]);
            } else {
                $model->translations()->create([
                    'literals' => [
                        $locale => $data
                    ]
                ]);
            }

            Log::info("Synced translations for model: " . get_class($model) . ", ID: " . $model->id);
        } catch (\Throwable $e) {
            Log::error("Failed to sync translation for model " . get_class($model) . ": " . $e->getMessage());
        }
    }

    /**
     * Apply search logic across default and translated locales.
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     * @param string $search
     * @param array $columns  Columns to search in main table (e.g., ['title', 'description'])
     * @param string $relationName  Translations relation name (default: 'translations')
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public static function applySearch($query, string $search, array $columns, string $relationName = 'translations', array $relations = [])
    {
        $locale = App::getLocale();
        Log::debug("TranslationHelper::applySearch - Locale: '{$locale}'");
        $defaultLocale = config('translatable.default_locale', 'en');
        Log::debug("TranslationHelper::applySearch - Default Locale: '{$defaultLocale}'");
        $searchNormalized = mb_strtolower($search);
        Log::debug("TranslationHelper::applySearch - Search Normalized: '{$searchNormalized}'");
        $model = $query->getModel();
        $table = $model->getTable();
        $primaryKey = $model->getKeyName();
        $query->where(function ($root) use ($searchNormalized, $columns, $locale, $defaultLocale, $relationName, $relations, $table, $primaryKey) {

            // Case 1: Default locale → search base table columns
            if ($locale === $defaultLocale) {
                $root->where(function ($q) use ($columns, $searchNormalized) {
                    foreach ($columns as $column) {
                        $q->orWhereRaw("LOWER({$column}) LIKE ?", ["%{$searchNormalized}%"]);
                    }
                });
            }

            // Case 2: Translated locale → search JSON literals
            else {
                Log::debug("Applying translation search for locale '{$locale}'");
                // JSON translation search (RAW SQL)
                $jsonConditions = collect($columns)->map(function ($col) use ($locale, $searchNormalized) {
                    return "JSON_UNQUOTE(JSON_EXTRACT(literals, '$.\"{$locale}\".\"{$col}\"')) COLLATE utf8mb4_unicode_ci LIKE '%{$searchNormalized}%'";
                })->implode(' OR ');

                $rawSql = "
                EXISTS (
                    SELECT 1 FROM translations
                    WHERE translations.translatable_id = {$table}.{$primaryKey}
                      AND ({$jsonConditions})
                )
            ";

                $root->whereRaw($rawSql);
                Log::debug('Translation Search SQL', ['sql' => $rawSql]);
            }

            // Recursive relation search (if needed)
            foreach ($relations as $relation => $fields) {
                $root->orWhereHas($relation, function ($q) use ($searchNormalized, $fields) {
                    self::applySearch($q, $searchNormalized, $fields);
                });
            }
        });

        return $query;
    }

    /**
     * Fetch localized UI strings for quests from config/quest_ui.php
     *
     * @param string $type  e.g., 'buttons', 'messages'
     * @param string $key   e.g., 'start_quest', 'complete_quest'
     * @param array $replace  Key-value pairs for dynamic placeholders
     * @return string
     */
    public static function fetchLocalizeUIstringsForQuests(string $type, string $key, array $replace = []): string
    {
        $locale = app()->getLocale();
        Log::debug("Fetching localized UI string for quests - Type: '{$type}', Key: '{$key}', Locale: '{$locale}'");
        $config = config("quest_ui.{$locale}.{$type}.{$key}");

        // Fallback to default locale if translation missing
        if (!$config) {
            $config = config("quest_ui.en.{$type}.{$key}", '');
        }

        // Replace dynamic placeholders like :platform
        foreach ($replace as $search => $value) {
            $config = str_replace(":{$search}", $value, $config);
        }

        return $config;
    }
}
