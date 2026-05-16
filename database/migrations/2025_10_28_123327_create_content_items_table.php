<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('content_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('title');
            $table->text('description');
            // Enum - VR Sports / Tutorials / Live Streams
            $table->enum('category', ['vr_sports', 'tutorials', 'live_streams']);
            // Enum - text/image/video
            $table->enum('type', ['text', 'image', 'video']);
            // Enum - inactive / active
            $table->enum('status', ['inactive', 'active'])->default('active');
            $table->uuid('user_id')->index();
            $table->timestamps();
        });

        $rows = DB::table('interactions')
            ->select('interactionable_id', DB::raw('COUNT(*) as total'))
            ->where('interactionable_type', \App\Models\ContentItem::class)
            ->where('type', 'like')
            ->groupBy('interactionable_id')
            ->get();

        foreach ($rows as $r) {
            DB::table('content_items')
                ->where('id', $r->interactionable_id)
                ->update(['likes_count' => $r->total]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('content_items');
        DB::table('content_items')->update(['likes_count' => 0]);
    }
};
