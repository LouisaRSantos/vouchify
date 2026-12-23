<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // Slice 34a: a copy of the Shopify orders, kept by SyncShopifyOrders, so the customer's Orders page never calls Shopify.
    public function up(): void
    {
        Schema::create('orders', function (Blueprint $t) {
            $t->id();
            $t->string('shopify_order_id', 30)->unique(); // digits only, as text, never a number
            $t->string('name', 20)->index(); // CRS45524
            $t->string('shopify_customer_id', 30)->nullable(); // digits only, as text; null for a guest order
            $t->dateTime('placed_at'); // dateTime, not timestamp: MariaDB 10.4 gives a second not-null timestamp an invalid default
            $t->string('financial_status', 30)->nullable(); // Shopify's displayFinancialStatus: PAID, PENDING, ...
            $t->string('fulfillment_status', 30)->nullable(); // Shopify's displayFulfillmentStatus: UNFULFILLED, FULFILLED, ...
            $t->timestamp('fulfilled_at')->nullable(); // the first fulfillment
            $t->timestamp('cancelled_at')->nullable();
            $t->decimal('subtotal', 12, 2);
            $t->decimal('discounts', 12, 2);
            $t->decimal('total', 12, 2);
            $t->json('items'); // [{title, sku, qty, price}], for display only
            $t->dateTime('shopify_updated_at');
            $t->dateTime('synced_at');
            $t->index(['shopify_customer_id', 'placed_at']); // a customer's orders, newest first
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('orders');
    }
};
