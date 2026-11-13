<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::create('payments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('order_id')->unique();
            $table->unsignedBigInteger('amount_cents');
            $table->string('status', 16);
            $table->string('failure_reason')->nullable();
            $table->timestamps();
        });

        Schema::create('payment_attempts', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('payment_id')->constrained()->cascadeOnDelete();
            $table->boolean('success');
            $table->string('payment_method', 32);
            $table->string('failure_reason')->nullable();
            $table->string('attempted_at', 32);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_attempts');
        Schema::dropIfExists('payments');
    }
};
