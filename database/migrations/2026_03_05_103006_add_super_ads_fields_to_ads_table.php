<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ads', function (Blueprint $table) {
            $table->boolean('is_super_ad')->default(false)->after('status');
            $table->integer('super_ad_order')->nullable()->after('is_super_ad');

            $table->index(['is_super_ad', 'super_ad_order']);
        });
    }

    public function down(): void
    {
        Schema::table('ads', function (Blueprint $table) {
            $table->dropIndex(['is_super_ad', 'super_ad_order']);
            $table->dropColumn(['is_super_ad', 'super_ad_order']);
        });
    }
};
