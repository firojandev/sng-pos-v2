<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The lowest price per base unit a product may be sold at. It resolves
     * through the same layers as the sale price (shop, company, product);
     * null means no minimum, so existing products are not restricted.
     */
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->decimal('min_sale_price', 12, 2)->nullable()->after('sale_price');
        });

        Schema::table('company_products', function (Blueprint $table) {
            $table->decimal('min_sale_price', 12, 2)->nullable()->after('sale_price');
        });

        Schema::table('shop_products', function (Blueprint $table) {
            $table->decimal('min_sale_price', 12, 2)->nullable()->after('sale_price');
        });
    }

    public function down(): void
    {
        foreach (['shop_products', 'company_products', 'products'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table) {
                $table->dropColumn('min_sale_price');
            });
        }
    }
};
