<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('refunds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 20)->default('refund'); // refund | chargeback
            $table->decimal('amount', 14, 2);
            $table->char('currency', 3);
            $table->string('reason')->nullable();
            $table->foreignId('journal_entry_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            // Each refund/chargeback row gets exactly one ledger entry.
            $table->unique(['journal_entry_id']);
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->decimal('refunded_amount', 14, 2)->default(0)->after('refunded_at');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn('refunded_amount');
        });
        Schema::dropIfExists('refunds');
    }
};
