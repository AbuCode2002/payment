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
            $table->uuid('public_id')->unique();
            $table->foreignId('payment_id')->constrained()->cascadeOnDelete();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();

            $table->string('provider', 32);
            $table->string('idempotency_key', 64);

            // Always the currency of the original payment, never the catalogue
            // currency — refunding USD for a EUR charge would leave the customer
            // out of pocket on FX.
            $table->char('currency_code', 3);
            $table->unsignedBigInteger('amount_minor');

            $table->string('status')->default('pending');
            $table->string('reason')->nullable();
            $table->string('provider_refund_id')->nullable();
            $table->string('provider_status')->nullable();
            $table->text('failure_message')->nullable();

            $table->timestamp('succeeded_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->timestamp('last_event_at')->nullable();
            $table->unsignedInteger('last_event_rank')->default(0);

            $table->json('provider_payload')->nullable();
            $table->timestamps();

            $table->unique(['provider', 'idempotency_key']);
            $table->unique(['provider', 'provider_refund_id']);
            $table->index(['order_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('refunds');
    }
};
