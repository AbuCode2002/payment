<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('webhook_events', function (Blueprint $table) {
            $table->id();
            $table->uuid('public_id')->unique();

            $table->string('provider', 32);
            // Provider-assigned event id (evt_..., WH-...). The unique index is
            // the dedupe mechanism: providers re-deliver constantly, and the
            // second delivery must be recorded but never re-applied.
            $table->string('provider_event_id');
            $table->string('event_type');

            $table->string('status')->default('received');
            $table->boolean('signature_verified')->default(false);

            // Provider-side event time. This — not our received_at — decides
            // ordering when events arrive out of sequence.
            $table->timestamp('occurred_at')->nullable();
            $table->timestamp('received_at');
            $table->timestamp('processed_at')->nullable();

            $table->foreignId('duplicate_of_id')->nullable()
                ->constrained('webhook_events')->nullOnDelete();
            $table->foreignId('order_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('payment_id')->nullable()->constrained()->nullOnDelete();

            $table->unsignedInteger('attempts')->default(0);
            $table->text('error')->nullable();
            $table->string('correlation_id', 64)->nullable();

            $table->json('payload');
            $table->json('headers')->nullable();
            $table->timestamps();

            $table->unique(['provider', 'provider_event_id']);
            $table->index(['provider', 'event_type']);
            $table->index(['status', 'received_at']);
            $table->index('occurred_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('webhook_events');
    }
};
