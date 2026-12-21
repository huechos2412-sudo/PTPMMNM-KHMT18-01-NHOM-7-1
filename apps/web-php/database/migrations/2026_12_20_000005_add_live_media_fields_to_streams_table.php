<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('streams', function (Blueprint $table) {
            $table->string('category')->nullable()->after('description');
            $table->string('media_type')->default('video')->after('stream_source_url');
            $table->text('media_url')->nullable()->after('media_type');
            $table->string('thumbnail_path')->nullable()->after('media_url');
        });
    }

    public function down(): void
    {
        Schema::table('streams', function (Blueprint $table) {
            $table->dropColumn(['category', 'media_type', 'media_url', 'thumbnail_path']);
        });
    }
};
