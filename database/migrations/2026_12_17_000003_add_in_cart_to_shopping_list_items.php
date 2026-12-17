<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** How many of this item the app put in the Picnic cart, so deleting it can take those out again. */
    public function up(): void
    {
        Schema::table('shopping_list_items', function (Blueprint $table) {
            $table->unsignedSmallInteger('in_cart')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('shopping_list_items', fn (Blueprint $table) => $table->dropColumn('in_cart'));
    }
};
