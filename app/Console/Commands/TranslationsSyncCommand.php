<?php
namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Arr;

class TranslationsSyncCommand extends Command
{
    protected $signature = 'translations:sync {model?}';
    protected $description = 'Sync existing data into translations table for default locale (en)';

    public function handle()
    {
        $default = config('translatable.default_locale', 'en');
        $target = $this->argument('model');

        $models = [];

        if ($target) {
            if (!class_exists($target)) {
                $this->error("Model {$target} not found.");
                return 1;
            }
            $models[] = $target;
        } else {
            $models = array_keys(config('translatable.models', []));
        }

        foreach ($models as $modelClass) {
            $this->info("Syncing: {$modelClass}");
            $fields = config('translatable.models')[$modelClass]['fields'] ?? ($modelClass::$translatable ?? []);
            if (empty($fields)) {
                $this->warn("No translatable fields configured for {$modelClass}. Skipping.");
                continue;
            }

            $count = 0;
            $items = $modelClass::with('translations')->cursor();
            foreach ($items as $item) {
                $data = [];
                foreach ($fields as $f) {
                    $data[$f] = $item->getOriginal($f);
                }

                $translation = $item->translations()->first();
                $literals = $translation->literals ?? [];
                $literals[$default] = array_merge($literals[$default] ?? [], $data);

                if ($translation) {
                    $translation->update(['literals' => $literals]);
                } else {
                    $item->translations()->create(['literals' => $literals]);
                }
                $count++;
            }
            $this->info("Synced {$count} records for {$modelClass}");
        }

        $this->info('Done.');
        return 0;
    }
}
