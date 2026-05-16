<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('badges')
            ->where('code', 'first_topic')
            ->update([
                'trigger' => 'topic_approved',
            ]);
    }

    public function down(): void
    {
        DB::table('badges')
            ->where('code', 'first_topic')
            ->update([
                'trigger' => 'topic_created',
            ]);
    }
};
