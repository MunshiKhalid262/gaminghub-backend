<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

return new class extends Migration
{
    private array $typeMap = [
        'App\\Models\\Blog'        => 'author',
        'App\\Models\\Game'        => 'game',
        'App\\Models\\Tournament'  => 'tournament',
        'App\\Models\\ForumTopic'  => 'community',
        'App\\Models\\ContentItem' => 'creator',
        'App\\Models\\Podcast'     => 'podcast',
    ];

    public function up(): void
    {
        foreach ($this->typeMap as $oldType => $newType) {
            $affected = DB::table('translations')
                ->where('translatable_type', $oldType)
                ->update(['translatable_type' => $newType]);

            Log::info("[MorphMap Fix] {$oldType} → {$newType}: {$affected} rows updated");
        }
    }

    public function down(): void
    {
        foreach ($this->typeMap as $oldType => $newType) {
            DB::table('translations')
                ->where('translatable_type', $newType)
                ->update(['translatable_type' => $oldType]);
        }
    }
};
