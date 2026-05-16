<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('games', function (Blueprint $table) {
            // Age rating: store as string for flexibility (e.g., "9+", "18+", "Everyone")
            $table->string('age_rating', 20)->nullable()->after('release_date');

            // In-app purchases: store as string or JSON for a range (e.g., "$0.99 - $99.99")
            $table->string('in_app_purchases', 50)->nullable()->after('age_rating');

            // Size: store as string to include units (e.g., "~200mb", "2.5GB")
            $table->string('size', 50)->nullable()->after('in_app_purchases');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('games', function (Blueprint $table) {
            $table->dropColumn(['age_rating', 'in_app_purchases', 'size']);
        });
    }
};
