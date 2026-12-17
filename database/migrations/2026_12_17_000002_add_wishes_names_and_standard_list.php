<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shopping_lists', function (Blueprint $table) {
            $table->boolean('is_standard')->default(false);
        });

        Schema::table('shopping_list_items', function (Blueprint $table) {
            $table->string('added_by', 120)->nullable();
        });

        Schema::create('wishes', function (Blueprint $table) {
            $table->id();
            $table->string('body', 255);
            $table->json('product')->nullable();
            $table->unsignedSmallInteger('quantity')->default(1);
            $table->string('requested_by', 40)->nullable();
            $table->string('status', 10)->default('open')->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wishes');
        Schema::table('shopping_list_items', fn (Blueprint $table) => $table->dropColumn('added_by'));
        Schema::table('shopping_lists', fn (Blueprint $table) => $table->dropColumn('is_standard'));
    }
};
