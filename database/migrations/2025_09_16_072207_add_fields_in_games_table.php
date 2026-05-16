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
            $table->string('download_link')->nullable()->after('developer'); // Adds `download_link` field
            $table->string('website_link')->nullable()->after('download_link'); // Adds `website_link` field
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('games', function (Blueprint $table) {
            $table->dropColumn(['download_link', 'website_link']); // Removes the fields
        });
    }
};
