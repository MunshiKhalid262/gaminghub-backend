<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('tournament_reward_types', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name')->unique();
            $table->string('display_name')->nullable();
            $table->text('description')->nullable();
            $table->timestamps();
        });

        $rewardTypes = [
            ['name' => 'Cash', 'display_name' => 'Cash', 'description' => 'Cash reward'],
            ['name' => 'Coins', 'display_name' => 'Coins', 'description' => 'In-app coins reward'],
            ['name' => 'NFT', 'display_name' => 'NFT', 'description' => 'NFT reward'],
            ['name' => 'Trophy', 'display_name' => 'Trophy', 'description' => 'Trophy reward'],
        ];

        foreach ($rewardTypes as $type) {
            DB::table('tournament_reward_types')->insert(array_merge($type, [
                'id' => (string) Str::uuid(),
                'created_at' => now(),
                'updated_at' => now(),
            ]));
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('tournament_reward_types');
    }
};
