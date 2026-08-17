<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();

            $table->string('provider', 32);
            // Deterministic UUIDv5 of (order, attempt). This row is written
            // BEFORE the provider is called, so a duplicate click collides on
            // the unique index instead of producing a second charge.
            $table->string('idempotency_key', 64);
            $table->unsignedInteger('attempt')->default(1);

            $table->string('status')->default('pending');
            $table->char('currency_code', 3);
            $table->unsignedBigInteger('amount_minor');
            $table->unsignedBigInteger('refunded_amount_minor')->default(0);

            // Primary provider id: Stripe PaymentIntent (pi_...) / PayPal order.
            $table->string('provider_payment_id')->nullable();
            // Secondary id needed for money operations and reconciliation:
            // Stripe charge (ch_..., what Balance Transactions reference) /
            // PayPal capture id (what a refund is issued against).
            $table->string('provider_capture_id')->nullable();
            $table->string('provider_status')->nullable();
            $table->string('failure_code')->nullable();
            $table->text('failure_message')->nullable();

            $table->timestamp('requested_at')->nullable();
            $table->timestamp('succeeded_at')->nullable();
            $table->timestamp('failed_at')->nullable();

            // Set when a charge call timed out: the request may have reached the
            // provider. Until a status probe resolves it, this payment is
            // ambiguous and must never be retried blindly.
            $table->timestamp('ambiguous_at')->nullable();
            $table->unsignedInteger('probe_attempts')->default(0);
            $table->timestamp('last_probed_at')->nullable();

            // Ordering guards for out-of-order webhook delivery.
            $table->timestamp('last_event_at')->nullable();
            $table->unsignedInteger('last_event_rank')->default(0);

            $table->json('provider_payload')->nullable();
            $table->timestamps();

            // The core idempotency guarantee, enforced by the database rather
            // than by application-level "check then insert".
            $table->unique(['provider', 'idempotency_key']);
            $table->unique(['provider', 'provider_payment_id']);
            $table->unique(['order_id', 'attempt']);
            $table->index(['status', 'created_at']);
            $table->index('ambiguous_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payments');
    }
};
