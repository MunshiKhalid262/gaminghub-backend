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
        Schema::table('quests', function (Blueprint $table) {
            // Duration control
            $table->boolean('is_permanent')->default(true)->after('is_active');
            $table->date('start_date')->nullable()->after('is_permanent');
            $table->date('end_date')->nullable()->after('start_date');
            $table->date('expired_at')->nullable()->after('end_date');

            // Approval type
            $table->boolean('auto_approval')->default(false)->after('end_date');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('quests', function (Blueprint $table) {
            $table->dropColumn(['is_permanent', 'start_date', 'end_date', 'expired_at', 'auto_approval']);
        });
    }
};
