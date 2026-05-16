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
        Schema::table('games', function (Blueprint $table) {
            // Media & Assets
            $table->string('user_created_games_trailer_url')->nullable()->after('website_link');

            // Studio/Developer Info
            $table->string('user_created_games_support_contact_email')->nullable()->after('user_created_games_trailer_url');

            // Validation & Compliance
            $table->text('user_created_games_anti_cheat_notes')->nullable()->after('user_created_games_support_contact_email');
            $table->boolean('user_created_games_legal_rights_confirmation')->nullable()->default(false)->after('user_created_games_anti_cheat_notes');

            // Game Submission & Approval Fields
            $table->date('user_created_games_submitted_date')->nullable()->after('user_created_games_legal_rights_confirmation');
            $table->date('user_created_games_approve_date')->nullable()->after('user_created_games_submitted_date');
            $table->string('user_created_games_category')->nullable()->after('user_created_games_approve_date');
            $table->enum('user_created_games_request_status', ['approved', 'pending_review', 'rejected', 'under_review'])->nullable()->after('user_created_games_category');
            $table->text('user_created_games_rejection_remarks')->nullable()->after('user_created_games_request_status');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('games', function (Blueprint $table) {
            $table->dropColumn([
                'user_created_games_trailer_url',
                'user_created_games_support_contact_email',
                'user_created_games_anti_cheat_notes',
                'user_created_games_legal_rights_confirmation',
                'user_created_games_submitted_date',
                'user_created_games_approve_date',
                'user_created_games_category',
                'user_created_games_request_status',
                'user_created_games_rejection_remarks',
            ]);
        });
    }
};
