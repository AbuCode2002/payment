<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Append-only incident record. Nothing in the application updates or
     * deletes rows here (the model blocks both), so after an incident you can
     * replay exactly what the system believed and when it believed it.
     */
    public function up(): void
    {
        Schema::create('payment_audit_logs', function (Blueprint $table) {
            $table->id();
            $table->uuid('public_id')->unique();

            $table->foreignId('order_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('payment_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('refund_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('dispute_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('webhook_event_id')->nullable()->constrained()->nullOnDelete();

            $table->string('provider', 32)->nullable();
            $table->string('action');
            $table->string('from_status')->nullable();
            $table->string('to_status')->nullable();

            $table->char('currency_code', 3)->nullable();
            $table->bigInteger('amount_minor')->nullable();

            // Who caused it: api, webhook:stripe, command:payments:reconcile...
            $table->string('actor')->default('system');
            $table->string('correlation_id', 64)->nullable();
            $table->json('context')->nullable();

            // created_at only. There is no updated_at because rows never change.
            $table->timestamp('created_at')->useCurrent();

            $table->index(['order_id', 'created_at']);
            $table->index(['payment_id', 'created_at']);
            $table->index(['action', 'created_at']);
            $table->index('correlation_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_audit_logs');
    }
};
