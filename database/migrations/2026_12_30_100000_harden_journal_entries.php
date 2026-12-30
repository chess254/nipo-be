<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('journal_entries', function (Blueprint $table) {
            // Business kind of posting — sale, refund, payout, expense,
            // chargeback, adjustment. Combined with reference it makes
            // double-posting impossible at the DB level.
            $table->string('type', 30)->default('adjustment')->after('memo');
        });

        Schema::table('journal_entries', function (Blueprint $table) {
            $table->unique(['reference_type', 'reference_id', 'type'], 'journal_entries_ref_unique');
        });

        Schema::table('journal_lines', function (Blueprint $table) {
            // Denormalized for per-session revenue reporting.
            $table->foreignId('session_id')->nullable()->after('event_id')
                ->constrained('event_sessions')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('journal_lines', function (Blueprint $table) {
            $table->dropConstrainedForeignId('session_id');
        });
        Schema::table('journal_entries', function (Blueprint $table) {
            $table->dropUnique('journal_entries_ref_unique');
            $table->dropColumn('type');
        });
    }
};
