<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('item_metadata', function (Blueprint $table) {
            $table->string('supplier_item_number')->nullable();
            $table->text('supplier_item_url')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('item_metadata', function (Blueprint $table) {
            $table->dropColumn(['supplier_item_number', 'supplier_item_url']);
        });
    }
};
