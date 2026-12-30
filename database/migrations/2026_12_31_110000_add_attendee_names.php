<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tickets', function (Blueprint $table) {
            // Per-ticket attendee name — one order can carry several
            // named attendees; falls back to the buyer's name at display.
            $table->string('attendee_name', 120)->nullable()->after('ticket_code');
        });

        Schema::table('orders', function (Blueprint $table) {
            // Names collected at checkout, assigned to tickets in order.
            $table->json('attendee_names')->nullable()->after('phone');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn('attendee_names');
        });
        Schema::table('tickets', function (Blueprint $table) {
            $table->dropColumn('attendee_name');
        });
    }
};
