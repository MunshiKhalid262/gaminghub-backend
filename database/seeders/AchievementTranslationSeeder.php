<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\Achievement;
use App\Services\OpenAIService;
use Illuminate\Support\Facades\Log;

class AchievementTranslationSeeder extends Seeder
{
    private array $targetLocales = ['de', 'fr']; // 'en' is stored separately as ground truth

    public function __construct(protected OpenAIService $openAI) {}

    // -------------------------------------------------------------------------
    // ENTRY POINT
    // -------------------------------------------------------------------------

    public function run(): void
    {
        $achievements = Achievement::with('translations')->get();

        if ($achievements->isEmpty()) {
            $this->command->warn('⚠️  No achievements found. Run AchievementSeeder first.');
            return;
        }

        $this->command->info("🌍  Translating {$achievements->count()} achievements into: " . implode(', ', $this->targetLocales));
        $bar = $this->command->getOutput()->createProgressBar($achievements->count());
        $bar->start();

        $successCount = 0;
        $failCount    = 0;

        foreach ($achievements as $achievement) {
            try {
                $this->translateAchievement($achievement);
                $successCount++;
            } catch (\Throwable $e) {
                $failCount++;
                Log::error('[AchievementTranslationSeeder] Failed', [
                    'code'  => $achievement->code,
                    'error' => $e->getMessage(),
                ]);
                $this->command->newLine();
                $this->command->warn("  ⚠️  Skipped [{$achievement->code}]: " . $e->getMessage());
            }

            $bar->advance();
        }

        $bar->finish();
        $this->command->newLine(2);
        $this->command->info("✅  Done. Success: {$successCount} | Failed: {$failCount}");
    }

    // -------------------------------------------------------------------------
    // PER-ACHIEVEMENT TRANSLATION
    // -------------------------------------------------------------------------

    private function translateAchievement(Achievement $achievement): void
    {
        $translation = $achievement->translations()->firstOrCreate([], ['literals' => []]);
        $literals    = is_array($translation->literals) ? $translation->literals : [];

        // Always (re)store English from raw DB values as ground truth
        $englishFields = [
            'name'        => $achievement->getRawOriginal('name'),
            'description' => $achievement->getRawOriginal('description'),
        ];
        $literals['en'] = $englishFields;

        // Determine which locales still need translation (skip-if-done guard)
        $missingLocales = array_filter(
            $this->targetLocales,
            fn($locale) => empty($literals[$locale]['name']) || empty($literals[$locale]['description'])
        );

        if (empty($missingLocales)) {
            return; // already fully translated — skip API call entirely
        }

        // Single bulk API call for all missing locales at once
        $translated = $this->openAI->translateContentBulk(
            fields:  $englishFields,
            locales: array_values($missingLocales),
            options: [
                'preserve_html' => false,
                'context'       => 'achievement',
            ]
        );

        // Merge results into literals, keeping any existing locales intact
        foreach ($missingLocales as $locale) {
            if (!empty($translated[$locale])) {
                $literals[$locale] = [
                    'name'        => $translated[$locale]['name'] ?? $englishFields['name'],
                    'description' => $translated[$locale]['description'] ?? $englishFields['description'],
                ];
            }
        }

        $translation->update(['literals' => $literals]);
    }
}
