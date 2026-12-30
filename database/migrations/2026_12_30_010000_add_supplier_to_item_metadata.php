<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('item_metadata', function (Blueprint $table) {
            $table->foreignId('supplier_id')->nullable()->constrained('catalog_references');
        });
    }

    public function down(): void
    {
        Schema::table('item_metadata', function (Blueprint $table) {
            $table->dropConstrainedForeignId('supplier_id');
        });
    }
};
