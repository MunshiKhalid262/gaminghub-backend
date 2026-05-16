<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $categories = [
            [
                'id' => (string) Str::uuid(),
                'name' => 'Top Games',
                'slug' => 'top-games',
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => (string) Str::uuid(),
                'name' => 'Top Experiences',
                'slug' => 'top-experiences',
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => (string) Str::uuid(),
                'name' => "Editor's Picks",
                'slug' => 'editors-picks',
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ];

        foreach ($categories as $category) {
            DB::table('featured_categories')->insertOrIgnore($category);
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::table('featured_categories')
            ->whereIn('slug', ['top-games', 'top-experiences', 'editors-picks'])
            ->delete();
    }
};
