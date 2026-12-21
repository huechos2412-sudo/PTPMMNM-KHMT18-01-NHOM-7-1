<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('streams', function (Blueprint $table) {
            $table->string('status')->default('draft');
        });

        DB::table('streams')
            ->where('is_live', true)
            ->update(['status' => 'live']);
        // Keep legacy offline videos as VODs; the old schema could not distinguish video drafts.
        DB::table('streams')
            ->where('is_live', false)
            ->where('media_type', 'video')
            ->update(['status' => 'ended']);
        DB::table('streams')
            ->where('is_live', false)
            ->where(function ($query): void {
                $query->where('media_type', '<>', 'video')
                    ->orWhereNull('media_type');
            })
            ->update(['status' => 'draft']);
    }

    public function down(): void
    {
        Schema::table('streams', function (Blueprint $table) {
            $table->dropColumn('status');
        });
    }
};
