<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('settings', function (Blueprint $table) {
            $table->string('key', 64)->primary();
            $table->text('value'); // encrypted
        });

        Schema::create('favorites', function (Blueprint $table) {
            $table->id();
            $table->string('picnic_product_id', 64)->unique();
            $table->string('name');
            $table->unsignedInteger('price_cents');
            $table->string('unit_quantity')->nullable();
            $table->string('image_id', 128)->nullable();
            $table->timestamps();
        });

        Schema::create('api_keys', function (Blueprint $table) {
            $table->id();
            $table->string('name', 60);
            $table->string('hash', 64)->unique();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('api_keys');
        Schema::dropIfExists('favorites');
        Schema::dropIfExists('settings');
    }
};
