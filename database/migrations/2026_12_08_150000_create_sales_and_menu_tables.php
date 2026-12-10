<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('menu_categories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained();
            $table->string('name', 100);
            $table->timestamps();
            $table->unique(['restaurant_id', 'name']);
        });
        Schema::create('menu_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained();
            $table->foreignId('menu_category_id')->constrained();
            $table->string('name', 120);
            $table->unsignedBigInteger('price_minor');
            $table->boolean('active')->default(true);
            $table->timestamps();
            $table->index(['restaurant_id', 'active']);
        });
        Schema::table('restaurants', function (Blueprint $table) {
            $table->unsignedSmallInteger('sales_tax_bps')->default(0);
        });
        Schema::create('sales', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained();
            $table->foreignId('user_id')->constrained();
            $table->uuid('transaction_id');
            $table->char('request_hash', 64);
            $table->string('customer_name', 150)->nullable();
            $table->char('currency', 3);
            foreach (['subtotal_minor', 'discount_minor', 'tax_minor', 'total_minor', 'paid_minor'] as $column) {
                $table->unsignedBigInteger($column);
            }
            $table->string('status', 16)->default('completed');
            $table->timestamps();
            $table->unique(['restaurant_id', 'transaction_id']);
            $table->index(['restaurant_id', 'created_at']);
        });
        Schema::create('sale_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained();
            $table->foreignId('sale_id')->constrained();
            $table->foreignId('menu_item_id')->constrained();
            $table->string('name', 120);
            $table->unsignedBigInteger('price_minor');
            $table->unsignedInteger('quantity');
            $table->unsignedBigInteger('subtotal_minor');
        });
        Schema::table('audit_logs', function (Blueprint $table) {
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->string('reason', 250)->nullable();
        });
        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained();
            $table->foreignId('sale_id')->constrained();
            $table->foreignId('user_id')->constrained();
            $table->uuid('transaction_id');
            $table->string('method', 20);
            $table->unsignedBigInteger('amount_minor');
            $table->string('type', 12)->default('payment');
            $table->timestamps();
            $table->unique(['restaurant_id', 'transaction_id']);
            $table->index(['restaurant_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payments');
        Schema::table('audit_logs', fn (Blueprint $table) => $table->dropColumn(['reference_id', 'reason']));
        Schema::dropIfExists('sale_items');
        Schema::dropIfExists('sales');
        Schema::table('restaurants', fn (Blueprint $table) => $table->dropColumn('sales_tax_bps'));
        Schema::dropIfExists('menu_items');
        Schema::dropIfExists('menu_categories');
    }
};
