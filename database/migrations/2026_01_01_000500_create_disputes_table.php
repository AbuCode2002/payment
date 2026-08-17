<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('disputes', function (Blueprint $table) {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('payment_id')->constrained()->cascadeOnDelete();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();

            $table->string('provider', 32);
            $table->string('provider_dispute_id');

            $table->char('currency_code', 3);
            $table->unsignedBigInteger('amount_minor');

            $table->string('status')->default('needs_response');
            $table->string('reason')->nullable();
            $table->timestamp('evidence_due_at')->nullable();
            $table->timestamp('opened_at')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamp('last_event_at')->nullable();
            $table->unsignedInteger('last_event_rank')->default(0);

            $table->json('provider_payload')->nullable();
            $table->timestamps();

            $table->unique(['provider', 'provider_dispute_id']);
            $table->index(['order_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('disputes');
    }
};
