<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('phone', 20)->nullable()->unique()->after('email');
            $table->string('role')->default('attendee')->index()->after('phone');
            $table->text('bio')->nullable()->after('role');
            $table->string('avatar_url')->nullable()->after('bio');
            $table->string('venue_name')->nullable()->after('avatar_url');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['phone', 'role', 'bio', 'avatar_url', 'venue_name']);
        });
    }
};
