<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

return new class extends Migration {
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('team_dispute_statuses', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name')->unique(); // investigating, reported, medium, serious, low
            $table->string('display_name')->nullable();
            $table->text('description')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        // Insert default statuses
        $statuses = [
            ['name' => 'investigating', 'display_name' => 'Investigating', 'description' => 'Dispute is under investigation'],
            ['name' => 'reported', 'display_name' => 'Reported', 'description' => 'Dispute has been reported'],
            ['name' => 'medium', 'display_name' => 'Medium', 'description' => 'Medium priority dispute'],
            ['name' => 'serious', 'display_name' => 'Serious', 'description' => 'Serious priority dispute'],
            ['name' => 'low', 'display_name' => 'Low', 'description' => 'Low priority dispute'],
        ];

        foreach ($statuses as $status) {
            DB::table('team_dispute_statuses')->insert(array_merge($status, [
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
        Schema::dropIfExists('team_dispute_statuses');
    }
};

