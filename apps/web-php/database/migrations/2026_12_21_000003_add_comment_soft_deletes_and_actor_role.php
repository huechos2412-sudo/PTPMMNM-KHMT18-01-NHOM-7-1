<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('comments', function (Blueprint $table): void {
            $table->softDeletes();
        });

        Schema::table('moderation_logs', function (Blueprint $table): void {
            $table->string('actor_role', 20)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('moderation_logs', function (Blueprint $table): void {
            $table->dropColumn('actor_role');
        });

        Schema::table('comments', function (Blueprint $table): void {
            $table->dropSoftDeletes();
        });
    }
};
