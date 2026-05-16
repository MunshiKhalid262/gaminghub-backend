<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // 1. Add new columns to blogs table
        Schema::table('blogs', function (Blueprint $table) {
            $table->string('category_id')->nullable()->after('slug');
            $table->string('game_id')->nullable()->after('category_id');
            $table->text('rejection_note')->nullable()->after('status');
            $table->uuid('rejected_by')->nullable()->after('rejection_note');
            $table->timestamp('rejected_at')->nullable()->after('rejected_by');
        });

        // 2. Modify status enum to include pending and rejected
        DB::statement("ALTER TABLE blogs MODIFY COLUMN status ENUM('draft','pending','published','archived','rejected') NOT NULL DEFAULT 'draft'");

        // 3. Create blog_categories table
        Schema::create('blog_categories', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name')->unique();
            $table->string('slug')->unique();
            $table->text('description')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        // 4. Add foreign key after table exists
        Schema::table('blogs', function (Blueprint $table) {
            $table->foreign('category_id')
                ->references('id')
                ->on('blog_categories')
                ->nullOnDelete();
            $table->foreign('game_id')
                ->references('id')
                ->on('games')
                ->nullOnDelete();
            $table->foreign('rejected_by')
                ->references('id')
                ->on('users')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('blogs', function (Blueprint $table) {
            $table->dropForeign(['category_id']);
            $table->dropForeign(['game_id']);
            $table->dropForeign(['rejected_by']);
            $table->dropColumn(['category_id', 'game_id', 'rejection_note', 'rejected_by', 'rejected_at']);
        });

        DB::statement("ALTER TABLE blogs MODIFY COLUMN status ENUM('draft','published','archived') NOT NULL DEFAULT 'draft'");

        Schema::dropIfExists('blog_categories');
    }
};
