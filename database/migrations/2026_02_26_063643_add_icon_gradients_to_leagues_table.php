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
        Schema::table('leagues', function (Blueprint $table) {
            $table->string('icon_gradient_one', 20)->nullable()->after('icon');
            $table->string('icon_gradient_two', 20)->nullable()->after('icon_gradient_one');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('leagues', function (Blueprint $table) {
            $table->dropColumn('icon_gradient_one');
            $table->dropColumn('icon_gradient_two');
        });
    }
};
