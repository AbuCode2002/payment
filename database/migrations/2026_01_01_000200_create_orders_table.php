<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->string('reference')->unique();
            $table->string('customer_email')->nullable();

            // What the customer is actually charged, in minor units.
            $table->char('currency_code', 3);
            $table->unsignedBigInteger('amount_minor');

            // Snapshot of the FX rate at order creation. Reporting uses THIS,
            // never today's rate — otherwise last year's revenue changes every
            // time the tenge moves.
            $table->char('base_currency_code', 3);
            $table->unsignedBigInteger('base_amount_minor');
            $table->decimal('exchange_rate', 20, 10);
            $table->date('exchange_rate_date');

            $table->unsignedBigInteger('paid_amount_minor')->default(0);
            $table->unsignedBigInteger('refunded_amount_minor')->default(0);

            $table->string('status')->default('draft');
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at']);
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('orders');
    }
};
