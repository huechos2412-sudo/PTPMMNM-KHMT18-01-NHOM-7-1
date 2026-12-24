<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('channel_blocks', function (Blueprint $table): void {
            $table->foreignId('blocked_by_user_id')
                ->nullable()
                ->after('blocked_user_id')
                ->constrained('users')
                ->nullOnDelete();
            $table->timestamp('expires_at')->nullable()->after('blocked_by_user_id');
            $table->index('expires_at');
        });
    }

    public function down(): void
    {
        Schema::table('channel_blocks', function (Blueprint $table): void {
            $table->dropIndex(['expires_at']);
            $table->dropConstrainedForeignId('blocked_by_user_id');
            $table->dropColumn('expires_at');
        });
    }
};
