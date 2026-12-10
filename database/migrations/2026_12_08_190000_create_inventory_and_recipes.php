<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('suppliers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained();
            $table->string('name', 150);
            $table->timestamps();
            $table->unique(['restaurant_id', 'name']);
        });
        Schema::create('inventory', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained();
            $table->foreignId('supplier_id')->nullable()->constrained();
            $table->string('name', 150);
            $table->string('unit', 20);
            $table->unsignedBigInteger('quantity_milli')->default(0);
            $table->unsignedBigInteger('minimum_milli')->default(0);
            $table->unsignedBigInteger('unit_cost_minor')->default(0);
            $table->timestamps();
            $table->unique(['restaurant_id', 'name', 'unit']);
        });
        Schema::create('recipes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained();
            $table->foreignId('menu_item_id')->constrained();
            $table->timestamps();
            $table->unique(['restaurant_id', 'menu_item_id']);
        });
        Schema::create('recipe_ingredients', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained();
            $table->foreignId('recipe_id')->constrained();
            $table->foreignId('inventory_id')->constrained('inventory');
            $table->unsignedBigInteger('quantity_milli');
            $table->unique(['recipe_id', 'inventory_id']);
        });
        Schema::create('stock_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained();
            $table->foreignId('inventory_id')->constrained('inventory');
            $table->foreignId('user_id')->constrained();
            $table->string('type', 24);
            $table->bigInteger('quantity_milli');
            $table->unsignedBigInteger('unit_cost_minor');
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->string('note', 250)->nullable();
            $table->timestamps();
            $table->index(['restaurant_id', 'inventory_id', 'created_at'], 'stock_item_history');
        });
        Schema::table('sales', fn (Blueprint $table) => $table->unsignedBigInteger('cogs_minor')->nullable());
        Schema::table('shopping_list_items', fn (Blueprint $table) => $table->foreignId('inventory_id')->nullable()->constrained('inventory'));
    }

    public function down(): void
    {
        Schema::table('shopping_list_items', fn (Blueprint $table) => $table->dropConstrainedForeignId('inventory_id'));
        Schema::table('sales', fn (Blueprint $table) => $table->dropColumn('cogs_minor'));
        Schema::dropIfExists('stock_movements');
        Schema::dropIfExists('recipe_ingredients');
        Schema::dropIfExists('recipes');
        Schema::dropIfExists('inventory');
        Schema::dropIfExists('suppliers');
    }
};
