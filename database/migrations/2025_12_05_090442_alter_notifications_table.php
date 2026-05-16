<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('notifications', function (Blueprint $table) {
            $table->string('reference_type')->nullable();
            $table->uuid('reference_id')->nullable();
        });

        // Add composite unique index with prefix length to avoid 1071 error
        DB::statement('
            ALTER TABLE notifications
            ADD UNIQUE notifications_unique_ref (
                notifiable_type(100),
                notifiable_id,
                reference_type(100),
                reference_id,
                type(100)
            )
        ');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::statement('
            ALTER TABLE notifications
            DROP INDEX notifications_unique_ref
        ');

        Schema::table('notifications', function (Blueprint $table) {
            $table->dropColumn('reference_type');
            $table->dropColumn('reference_id');
        });
    }
};
