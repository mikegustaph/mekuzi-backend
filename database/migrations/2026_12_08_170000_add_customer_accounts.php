<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customers', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('restaurant_id')->constrained();
            $table->string('name', 150);
            $table->string('telephone', 40)->nullable();
            $table->string('email')->nullable();
            $table->string('address')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->index(['restaurant_id', 'name']);
        });
        Schema::create('customer_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained();
            $table->foreignUuid('customer_id')->unique()->constrained();
            $table->timestamps();
        });
        Schema::table('sales', function (Blueprint $table) {
            $table->foreignUuid('customer_id')->nullable()->constrained();
            $table->index(['restaurant_id', 'customer_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::table('sales', function (Blueprint $table) {
            $table->dropForeign(['customer_id']);
            $table->dropIndex(['restaurant_id', 'customer_id', 'created_at']);
            $table->dropColumn('customer_id');
        });
        Schema::dropIfExists('customer_accounts');
        Schema::dropIfExists('customers');
    }
};
