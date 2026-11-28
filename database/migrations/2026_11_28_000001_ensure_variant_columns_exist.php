<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLES = ['cart_items', 'order_items'];

    public function up(): void
    {
        foreach (self::TABLES as $table) {
            if (!Schema::hasColumn($table, 'variant')) {
                Schema::table($table, function (Blueprint $blueprint) {
                    $blueprint->string('variant', 20)->default('painted')->after('product_id');
                });
            }
        }
    }

    public function down(): void
    {
    }
};
