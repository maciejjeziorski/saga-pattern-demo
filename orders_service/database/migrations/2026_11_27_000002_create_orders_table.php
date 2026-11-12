<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::create('orders', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('status', 16);
            $table->string('customer_name');
            $table->string('customer_email');
            $table->json('products');
            $table->unsignedBigInteger('delivery_price_cents');
            $table->unsignedBigInteger('total_price_cents');

            // The two conditions for PENDING; they arrive in any order.
            $table->timestamp('reservation_confirmed_at')->nullable();
            $table->uuid('payment_id')->nullable();
            $table->string('payment_url')->nullable();

            $table->boolean('last_payment_success')->nullable();
            $table->string('last_payment_method', 32)->nullable();
            // The event's ISO 8601 string, kept as is to preserve microseconds.
            $table->string('last_payment_at', 32)->nullable();
            $table->string('last_payment_failure_reason')->nullable();

            $table->string('failure_reason')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('orders');
    }
};
