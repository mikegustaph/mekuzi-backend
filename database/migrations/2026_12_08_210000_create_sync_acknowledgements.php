<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sync_operations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained();
            $table->foreignId('user_id')->constrained();
            $table->uuid('operation_id');
            $table->dateTime('local_timestamp');
            $table->string('operation_type', 80);
            $table->char('request_hash', 64);
            $table->unsignedSmallInteger('status_code');
            $table->longText('acknowledgement');
            $table->timestamps();
            $table->unique(['restaurant_id', 'operation_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sync_operations');
    }
};
