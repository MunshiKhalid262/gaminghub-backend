<?php

namespace App\Services;

use Illuminate\Support\Facades\Config;

class QuestModuleResolver
{
    /**
     * Resolve redirect path purely from the quest's stored module.
     * No config_type involved — module is the single source of truth now.
     */
    public function resolveRedirectPath($quest): ?string
    {
        // 1. Quest-level override in config (admin can still hard-code if needed)
        $questConfig = $quest->config ?? [];
        if (!empty($questConfig['redirect_path'])) {
            return $questConfig['redirect_path'];
        }

        // 2. Module-based lookup
        $module = $quest->module ?? null;
        if ($module) {
            return Config::get("quest_modules.{$module}.redirect_path");
        }

        return null;
    }

    /**
     * Returns all modules as [value => label] for admin dropdown.
     */
    public function getModulesForDropdown(): array
    {
        return collect(Config::get('quest_modules', []))
            ->map(fn($m) => $m['label'])
            ->all();
        // result: ['games' => 'Games', 'creator' => 'Creator', ...]
    }
}
