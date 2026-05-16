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
        Schema::table('forum_topics', function (Blueprint $table) {
            $table->enum('ai_decision', ['approved', 'pending_review', 'rejected'])->nullable()->after('status');
            $table->text('ai_reason')->nullable()->after('ai_decision');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('forum_topics', function (Blueprint $table) {
            $table->dropColumn('ai_decision');
            $table->dropColumn('ai_reason');
        });
    }
};
