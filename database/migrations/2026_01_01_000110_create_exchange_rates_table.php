<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('exchange_rates', function (Blueprint $table) {
            $table->id();
            $table->char('base_code', 3);
            $table->char('quote_code', 3);
            // 1 base_code == rate quote_code
            $table->decimal('rate', 20, 10);
            // The day this rate was effective. History is kept forever: an
            // order priced on 2026-03-04 must still report at the 2026-03-04
            // rate a year later.
            $table->date('rate_date');
            $table->string('source')->default('open_er_api');
            $table->timestamp('fetched_at');
            $table->timestamps();

            $table->unique(['base_code', 'quote_code', 'rate_date']);
            $table->index(['rate_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('exchange_rates');
    }
};
