<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('streams', function (Blueprint $table): void {
            $table->string('moderation_profile', 20)->default('balanced');
            $table->string('audience_rating', 20)->default('all');
            $table->string('link_policy', 20)->default('allow');
        });
    }

    public function down(): void
    {
        Schema::table('streams', function (Blueprint $table): void {
            $table->dropColumn(['moderation_profile', 'audience_rating', 'link_policy']);
        });
    }
};
