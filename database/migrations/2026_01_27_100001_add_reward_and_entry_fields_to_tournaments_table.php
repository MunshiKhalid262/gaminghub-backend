<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('tournaments', function (Blueprint $table) {
            $table->boolean('is_free')->default(true)->after('is_for_teams');
            $table->decimal('entry_fee', 12, 2)->default(0)->after('is_free');
            $table->uuid('tournament_reward_type_id')->nullable()->after('entry_fee');
            $table->boolean('is_re_entry_allowed')->default(false)->after('tournament_reward_type_id');
            $table->boolean('is_entry_limited')->default(false)->after('is_re_entry_allowed');

            $table->foreign('tournament_reward_type_id')
                ->references('id')
                ->on('tournament_reward_types')
                ->onDelete('set null');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('tournaments', function (Blueprint $table) {
            $table->dropForeign(['tournament_reward_type_id']);
            $table->dropColumn([
                'is_free',
                'entry_fee',
                'tournament_reward_type_id',
                'is_re_entry_allowed',
                'is_entry_limited',
            ]);
        });
    }
};
