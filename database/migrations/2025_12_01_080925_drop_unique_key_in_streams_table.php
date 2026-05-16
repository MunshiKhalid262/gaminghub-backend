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
        Schema::table('streams', function (Blueprint $table) {
            try {
                $table->dropUnique('streams_provider_id_unique');
            } catch (\Exception $e) {
                // Index already removed or doesn't exist — ignore safely
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('streams', function (Blueprint $table) {
            $table->unique('provider_id', 'streams_provider_id_unique');
        });
    }
};
