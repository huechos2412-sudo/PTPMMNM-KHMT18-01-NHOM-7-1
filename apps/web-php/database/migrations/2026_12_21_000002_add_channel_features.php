<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('streams', function (Blueprint $table): void {
            $table->string('visibility', 20)->default('public');
            $table->softDeletes();
            $table->index(['owner_id', 'visibility', 'status']);
        });

        if (Schema::getConnection()->getDriverName() === 'pgsql') {
            Schema::getConnection()->statement(
                "ALTER TABLE streams ADD CONSTRAINT streams_visibility_check CHECK (visibility IN ('public', 'hidden'))"
            );
        }

        Schema::create('channel_subscriptions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('subscriber_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('streamer_id')->constrained('users')->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['subscriber_id', 'streamer_id']);
        });

        Schema::create('channel_blocks', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('streamer_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('blocked_user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['streamer_id', 'blocked_user_id']);
        });

        Schema::create('content_action_logs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('actor_role', 20);
            $table->string('target_type', 40);
            $table->unsignedBigInteger('target_id');
            $table->string('action', 20);
            $table->timestamp('created_at')->useCurrent();
            $table->index(['target_type', 'target_id']);
            $table->index(['actor_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('content_action_logs');
        Schema::dropIfExists('channel_blocks');
        Schema::dropIfExists('channel_subscriptions');

        if (Schema::getConnection()->getDriverName() === 'pgsql') {
            Schema::getConnection()->statement('ALTER TABLE streams DROP CONSTRAINT IF EXISTS streams_visibility_check');
        }

        Schema::table('streams', function (Blueprint $table): void {
            $table->dropIndex(['owner_id', 'visibility', 'status']);
            $table->dropSoftDeletes();
            $table->dropColumn('visibility');
        });
    }
};
