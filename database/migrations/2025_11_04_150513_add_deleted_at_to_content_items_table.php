<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{

    public function up()
    {
        Schema::table('content_items', function (Blueprint $table) {
            $table->softDeletes(); // adds deleted_at
        });
    }

    public function down()
    {
        Schema::table('content_items', function (Blueprint $table) {
            $table->dropSoftDeletes();
        });
    }
};
