<?php

namespace App\Services;

use App\Models\Translation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;

/**
 * Generic AI Translation Service for all modules (Blog, Tournament, Game, etc.)
 *
 * Single syncTranslations() handles both CREATE and UPDATE.
 * Pass originalFields only when updating to skip re-translation for unchanged content.
 *
 * @example Blog (create)
 * $this->moduleTranslationService->syncTranslations($blog, ['title'=>...,'summary'=>...,'content'=>...], ['en','es','ro']);
 *
 * @example Blog (update)
 * $this->moduleTranslationService->syncTranslations($blog, $updatedFields, $locales, $originalFields);
 *
 * @example Tournament (plain text)
 * $this->moduleTranslationService->syncTranslations($tournament, $fields, $locales, null, ['preserve_html'=>false,'context'=>'tournament']);
 */
class ModuleTranslationService
{
    public function __construct(
        protected OpenAIService $openAI
    ) {}

    /**
     * Sync translations for a model. Works for both create and update.
     *
     * @param Model $model Must have translations() morphOne (Translatable trait)
     * @param array<string, string> $sourceFields Field => value (e.g. ['title'=>'...','content'=>'...'])
     * @param array<string> $targetLocales All locales including source (e.g. ['en','es','ro','it'])
     * @param array<string, string>|null $originalFields For update: previous values. Null = create (translate all)
     * @param array{preserve_html?: bool, context?: string, source_locale?: string} $options
     * @return \App\Models\Translation
     */
    public function syncTranslations(
        Model $model,
        array $sourceFields,
        array $targetLocales,
        ?array $originalFields = null,
        array $options = []
    ) {
        $sourceLocale = $options['source_locale'] ?? 'en';
        $preserveHtml = $options['preserve_html'] ?? true;
        $context = $options['context'] ?? 'content';

        $translation = $model->translations()->firstOrCreate([], ['literals' => []]);
        $literals = $translation->literals ?? [];

        // 1. Store source locale
        $literals[$sourceLocale] = $sourceFields;

        // 2. Which target locales need translation?
        // English = user input (stored above), never AI-translated.
        // Other locales: translate when missing, OR when English (source) changed.
        $sourceChanged = false;
        if ($originalFields !== null && $originalFields !== []) {
            foreach ($sourceFields as $field => $newVal) {
                if ((string)($originalFields[$field] ?? '') !== (string)$newVal) {
                    $sourceChanged = true;
                    break;
                }
            }
        }

        $toTranslate = [];
        foreach ($targetLocales as $loc) {
            if ($loc === $sourceLocale) continue;

            $hasContent = isset($literals[$loc]) && !empty($literals[$loc]);
            $needsTranslation = !$hasContent || $sourceChanged;

            if ($needsTranslation) {
                $toTranslate[] = $loc;
            }
        }

        // 3. Call OpenAI & merge
        if (!empty($toTranslate)) {
            $translated = $this->openAI->translateContentBulk($sourceFields, $toTranslate, [
                'preserve_html' => $preserveHtml,
                'context' => $context,
            ]);

            foreach ($translated as $loc => $data) {
                if (is_array($data)) {
                    $literals[$loc] = array_merge($literals[$loc] ?? [], $data);
                }
            }
        }

        $translation->literals = $literals;
        $translation->save();

        Log::debug('[ModuleTranslationService] syncTranslations', [
            'model' => get_class($model),
            'id' => $model->id,
            'locales_translated' => $toTranslate,
        ]);

        return $translation;
    }

    /**
     * Update only English (source locale) values. No AI translation.
     * Pass direct values; they are stored as-is in literals['en'].
     *
     * @param Model $model Must have translations() morphOne (Translatable trait)
     * @param array<string, string> $fields Field => value (e.g. ['name'=>'...','description'=>'...'])
     * @param string $sourceLocale Locale to update (default 'en')
     * @return \App\Models\Translation
     */
    public function updateEnglishOnly(Model $model, array $fields, string $sourceLocale = 'en'): \App\Models\Translation
    {
        $translation = $model->translations()->firstOrCreate([], ['literals' => []]);
        $literals = $translation->literals ?? [];
        $literals[$sourceLocale] = array_merge($literals[$sourceLocale] ?? [], $fields);
        $translation->literals = $literals;
        $translation->save();

        Log::debug('[ModuleTranslationService] updateEnglishOnly', [
            'model' => get_class($model),
            'id' => $model->id,
            'locale' => $sourceLocale,
        ]);

        return $translation;
    }

    /**
     * Delete all translation rows for the given translatable reference (model class + id).
     * Removes every row from the translations table where translatable_type and translatable_id match.
     *
     * @param string $translatableType Full model class (e.g. App\Models\Game, App\Models\Tournament)
     * @param string $id Translatable entity id (UUID or primary key)
     * @return int Number of deleted translation rows
     */
    public function deleteForReference(string $translatableType, string $id): int
    {
        $count = Translation::query()
            ->where('translatable_type', $translatableType)
            ->where('translatable_id', $id)
            ->delete();

        Log::debug('[ModuleTranslationService] deleteForReference', [
            'translatable_type' => $translatableType,
            'translatable_id' => $id,
            'deleted' => $count,
        ]);

        return $count;
    }

    /**
     * Delete all translations for the given model instance (uses morph relation).
     *
     * @param Model $model Model using Translatable trait (must have translations() morphOne)
     * @return int Number of deleted translation rows (0 or 1 for morphOne)
     */
    public function deleteFor(Model $model): int
    {
        $deleted = $model->translations()->delete();

        Log::debug('[ModuleTranslationService] deleteFor', [
            'model' => get_class($model),
            'id' => $model->getKey(),
            'deleted' => $deleted,
        ]);

        return $deleted;
    }

    /**
     * Remove a single locale from the literals of the translation row for the given reference.
     * Does not delete the row; only unsets literals[$locale].
     *
     * @param string $translatableType Full model class (e.g. App\Models\Game)
     * @param string $id Translatable entity id
     * @param string $locale Locale code to remove (e.g. 'es', 'zh')
     * @return bool True if a row was found and updated
     */
    public function removeLocaleForReference(string $translatableType, string $id, string $locale): bool
    {
        $translation = Translation::query()
            ->where('translatable_type', $translatableType)
            ->where('translatable_id', $id)
            ->first();

        if (!$translation || !is_array($translation->literals ?? null)) {
            return false;
        }

        $literals = $translation->literals;
        unset($literals[$locale]);
        $translation->literals = $literals;
        $translation->save();

        Log::debug('[ModuleTranslationService] removeLocaleForReference', [
            'translatable_type' => $translatableType,
            'translatable_id' => $id,
            'locale' => $locale,
        ]);

        return true;
    }
}
