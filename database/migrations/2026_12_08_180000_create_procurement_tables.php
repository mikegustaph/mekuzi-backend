<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('expense_categories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained();
            $table->string('name', 100);
            $table->timestamps();
            $table->unique(['restaurant_id', 'name']);
        });
        Schema::create('expenses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained();
            $table->foreignId('user_id')->constrained();
            $table->foreignId('expense_category_id')->constrained();
            $table->uuid('transaction_id');
            $table->char('request_hash', 64);
            $table->string('description', 500);
            $table->unsignedBigInteger('amount_minor');
            $table->char('currency', 3);
            $table->string('method', 20);
            $table->date('expense_date');
            $table->string('status', 20)->default('pending');
            $table->foreignId('reviewed_by')->nullable()->constrained('users');
            $table->timestamp('reviewed_at')->nullable();
            $table->string('review_note', 250)->nullable();
            $table->longText('receipt_image')->nullable();
            $table->timestamps();
            $table->unique(['restaurant_id', 'transaction_id']);
            $table->index(['restaurant_id', 'status', 'expense_date']);
        });
        Schema::create('shopping_lists', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained();
            $table->foreignId('user_id')->constrained();
            $table->uuid('transaction_id');
            $table->char('request_hash', 64);
            $table->string('name', 150);
            $table->char('currency', 3);
            $table->string('status', 24)->default('pending');
            $table->foreignId('reviewed_by')->nullable()->constrained('users');
            $table->timestamp('reviewed_at')->nullable();
            $table->string('review_note', 250)->nullable();
            $table->date('purchase_date')->nullable();
            $table->string('supplier_name', 150)->nullable();
            $table->longText('receipt_image')->nullable();
            $table->timestamps();
            $table->unique(['restaurant_id', 'transaction_id']);
            $table->index(['restaurant_id', 'status', 'purchase_date']);
        });
        Schema::create('shopping_list_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained();
            $table->foreignId('shopping_list_id')->constrained();
            $table->string('ingredient', 150);
            $table->string('unit', 20);
            $table->unsignedBigInteger('quantity_milli');
            $table->unsignedBigInteger('estimated_minor');
            $table->string('notes', 250)->nullable();
            $table->unsignedBigInteger('actual_quantity_milli')->nullable();
            $table->unsignedBigInteger('actual_minor')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shopping_list_items');
        Schema::dropIfExists('shopping_lists');
        Schema::dropIfExists('expenses');
        Schema::dropIfExists('expense_categories');
    }
};
