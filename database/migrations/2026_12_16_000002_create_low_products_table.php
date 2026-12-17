<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('low_products', function (Blueprint $table) {
            $table->id();
            $table->string('picnic_product_id', 64)->unique();
            $table->string('name');
            $table->unsignedInteger('price_cents');
            $table->string('unit_quantity')->nullable();
            $table->string('image_id', 128)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('low_products');
    }
};
