<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('receipt_print_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained();
            $table->foreignId('sale_id')->constrained();
            $table->foreignId('user_id')->constrained();
            $table->uuid('attempt_id');
            $table->string('receipt_kind', 20);
            $table->unsignedBigInteger('payment_id')->nullable();
            $table->string('transport', 16);
            $table->string('result', 16);
            $table->timestamps();
            $table->unique(['restaurant_id', 'attempt_id']);
            $table->index(['restaurant_id', 'sale_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('receipt_print_logs');
    }
};
