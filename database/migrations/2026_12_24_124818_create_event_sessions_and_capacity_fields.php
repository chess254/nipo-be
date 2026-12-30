<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('event_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('event_id')->constrained()->cascadeOnDelete();
            $table->timestamp('starts_at');
            $table->string('label')->nullable();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();

            $table->index(['event_id', 'starts_at']);
        });

        Schema::table('events', function (Blueprint $table) {
            // Event-wide ceiling across all tiers and sessions (null = unlimited)
            $table->unsignedInteger('capacity')->nullable()->after('currency');
        });

        Schema::table('ticket_tiers', function (Blueprint $table) {
            $table->unsignedInteger('capacity')->nullable()->after('price');
            // Null = all-days pass; set = this session/day only
            $table->foreignId('session_id')->nullable()->after('event_id')
                ->constrained('event_sessions')->nullOnDelete();
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->foreignId('session_id')->nullable()->after('ticket_tier_id')
                ->constrained('event_sessions')->nullOnDelete();
        });

        // Backfill: one session per existing event mirroring starts_at
        DB::table('events')->orderBy('id')->each(function ($event) {
            DB::table('event_sessions')->insert([
                'event_id' => $event->id,
                'starts_at' => $event->starts_at,
                'label' => 'All days',
                'sort_order' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('session_id');
        });
        Schema::table('ticket_tiers', function (Blueprint $table) {
            $table->dropConstrainedForeignId('session_id');
            $table->dropColumn('capacity');
        });
        Schema::table('events', function (Blueprint $table) {
            $table->dropColumn('capacity');
        });
        Schema::dropIfExists('event_sessions');
    }
};
