<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dynamic_templates', function (Blueprint $table) {
            $table->uuid('rebuild_token')->nullable();
            $table->text('rebuild_error')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('dynamic_templates', function (Blueprint $table) {
            $table->dropColumn(['rebuild_token', 'rebuild_error']);
        });
    }
};
