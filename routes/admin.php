<?php

use App\Http\Controllers\Admin\AiMediaController;
use App\Http\Controllers\Admin\OrderItemImageController;
use App\Livewire\Admin\AiManager\Conversations as AiConversations;
use App\Livewire\Admin\AiManager\ConversationShow as AiConversationShow;
use App\Livewire\Admin\AiManager\Dashboard as AiDashboard;
use App\Livewire\Admin\Catalog\Attributes\Index as AttributeIndex;
use App\Livewire\Admin\Catalog\AttributeValues\Index as AttributeValueIndex;
use App\Livewire\Admin\Catalog\Brands\Index as BrandIndex;
use App\Livewire\Admin\Catalog\Categories\Index as CategoryIndex;
use App\Livewire\Admin\Catalog\Products\Index as ProductIndex;
use App\Livewire\Admin\Catalog\Reviews\Index as ReviewIndex;
use App\Livewire\Admin\Catalog\Suppliers\Index as SupplierIndex;
use App\Livewire\Admin\Customers\Index as CustomerIndex;
use App\Livewire\Admin\Dashboard\Index as DashboardIndex;
use App\Livewire\Admin\Discounts\Coupons\Index as CouponIndex;
use App\Livewire\Admin\Dropshipping\Orders\Index as SupplierOrderIndex;
use App\Livewire\Admin\Orders\Index as OrderIndex;
use App\Livewire\Admin\Orders\Internal\Create as InternalOrderCreate;
use App\Livewire\Admin\Orders\Show as OrderShow;
use App\Livewire\Admin\Points\Index as PointsIndex;
use App\Livewire\Admin\Refunds\Index as RefundIndex;
use App\Livewire\Admin\Settings\Homepage as HomepageSettings;
use App\Livewire\Admin\Settings\Index as SettingsIndex;
use App\Livewire\Admin\Settings\Integrations as SettingsIntegrations;
use App\Livewire\Admin\Shipping\Rates\Index as ShippingRateIndex;
use App\Livewire\Admin\Shipping\Zones\Index as ShippingZoneIndex;
use App\Models\Order;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'verified'])->group(function () {

    Route::get('/', DashboardIndex::class)
        ->name('dashboard');

    Route::get('/settings', SettingsIndex::class)
        ->name('settings.index');

    Route::get('/settings/homepage', HomepageSettings::class)
        ->name('settings.homepage');

    Route::get('/settings/integrations', SettingsIntegrations::class)
        ->name('settings.integrations');

    Route::get('/customers', CustomerIndex::class)
        ->name('customers.index');

    Route::get('/points', PointsIndex::class)
        ->name('points.index');

    /*
    |--------------------------------------------------------------------------
    | AI Manager (WhatsApp)
    |--------------------------------------------------------------------------
    */

    Route::prefix('ai')->name('ai.')->group(function () {
        Route::get('/', AiDashboard::class)->name('dashboard');
        Route::get('/conversaciones', AiConversations::class)->name('conversations');
        Route::get('/conversaciones/{conversation}', AiConversationShow::class)->name('conversation');
        Route::get('/media/{message}', AiMediaController::class)->name('media');
    });

    /*
    |--------------------------------------------------------------------------
    | Ventas
    |--------------------------------------------------------------------------
    */

    Route::prefix('orders')->name('orders.')->group(function () {

        Route::get('/', OrderIndex::class)
            ->name('index');

        Route::get('/interno/crear', InternalOrderCreate::class)
            ->name('internal.create');

        Route::get('/{order}/items/{item}/image', OrderItemImageController::class)
            ->name('item-image');

        Route::get('/{order}/ticket', function (Order $order) {
            return view('admin.orders.ticket', [
                'order' => $order->load(['items', 'payments']),
            ]);
        })->name('ticket');

        Route::get('/{order}', OrderShow::class)
            ->name('show');
    });

    /*
    |--------------------------------------------------------------------------
    | Devoluciones
    |--------------------------------------------------------------------------
    | Toda devolución se solicita desde el pedido y se valida aquí. Solo al
    | aprobarla se envía el reembolso a la pasarela.
    */

    Route::prefix('refunds')->name('refunds.')->group(function () {

        Route::get('/', RefundIndex::class)
            ->name('index');
    });

    /*
    |--------------------------------------------------------------------------
    | Dropshipping
    |--------------------------------------------------------------------------
    */

    Route::prefix('dropshipping')->name('dropshipping.')->group(function () {

        Route::get('/orders', SupplierOrderIndex::class)
            ->name('orders.index');
    });

    /*
    |--------------------------------------------------------------------------
    | Descuentos
    |--------------------------------------------------------------------------
    */

    Route::prefix('discounts')->name('discounts.')->group(function () {

        Route::get('/coupons', CouponIndex::class)
            ->name('coupons.index');
    });

    /*
    |--------------------------------------------------------------------------
    | Catálogo
    |--------------------------------------------------------------------------
    */

    Route::prefix('catalog')->name('catalog.')->group(function () {

        Route::get('/categories', CategoryIndex::class)
            ->name('categories.index');

        Route::get('/brands', BrandIndex::class)
            ->name('brands.index');

        Route::get('/attributes', AttributeIndex::class)
            ->name('attributes.index');

        Route::get('/attribute-values', AttributeValueIndex::class)
            ->name('attribute-values.index');

        Route::get('/suppliers', SupplierIndex::class)
            ->name('suppliers.index');

        Route::get('/products', ProductIndex::class)
            ->name('products.index');

        Route::get('/reviews', ReviewIndex::class)
            ->name('reviews.index');
    });

    /*
    |--------------------------------------------------------------------------
    | Envíos
    |--------------------------------------------------------------------------
    */

    Route::prefix('shipping')->name('shipping.')->group(function () {

        Route::get('/zones', ShippingZoneIndex::class)
            ->name('zones.index');

        Route::get('/rates', ShippingRateIndex::class)
            ->name('rates.index');
    });
});
