<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            // Correlates the order with a provider checkout session
            // (Daraja MerchantRequestID / Airtel reference) for callbacks.
            $table->string('checkout_request_id')->nullable()->after('order_code')->index();
            $table->timestamp('paid_at')->nullable()->after('purchased_at');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex(['checkout_request_id']);
            $table->dropColumn(['checkout_request_id', 'paid_at']);
        });
    }
};
