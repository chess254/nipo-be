<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('events', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->string('city');
            $table->string('neighborhood');
            $table->string('genre');
            $table->text('description')->nullable();
            $table->string('venue');
            $table->string('address')->nullable();
            $table->string('doors_open')->nullable();
            $table->string('age_limit')->nullable();
            $table->json('lineup')->nullable();
            $table->string('theme')->default('pattern-coral');
            $table->string('tag')->default('New Drop');
            $table->boolean('verified')->default(false);
            $table->string('currency', 3);
            $table->timestamp('starts_at');
            $table->timestamps();

            $table->index(['city', 'genre']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('events');
    }
};
