<?php

namespace Tests\Feature\AiManager;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\Category;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Modules\AiManager\Enums\ContactRole;
use App\Modules\AiManager\Enums\ConversationMode;
use App\Modules\AiManager\Enums\MessageDirection;
use App\Modules\AiManager\Enums\MessageStatus;
use App\Modules\AiManager\Models\AgentMemory;
use App\Modules\AiManager\Models\WaContact;
use App\Modules\AiManager\Models\WaConversation;
use App\Modules\AiManager\Models\WaMessage;
use App\Modules\AiManager\Services\AiMetricsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AiMetricsTest extends TestCase
{
    use RefreshDatabase;

    public function test_metricas_de_la_campana_limpiavidrios(): void
    {
        $category = Category::create([
            'name' => 'Limpieza',
            'slug' => 'limpieza-metrics',
            'path' => 'limpieza-metrics',
            'is_visible' => true,
        ]);

        $product = Product::create([
            'category_id' => $category->id,
            'name' => 'Limpiavidrios Magnético Doble Cara',
            'slug' => 'limpiavidrios-magnetico-doble-cara-cordon-seguridad',
            'short_description' => 'Limpiavidrios',
            'status' => true,
            'is_visible' => true,
        ]);

        ProductVariant::create([
            'product_id' => $product->id,
            'sku' => 'METRICS-1',
            'sale_price' => 22.90,
            'cost_price' => 10,
            'is_active' => true,
            'is_default' => true,
        ]);

        config()->set('ai_manager.campaign.product_id', $product->id);
        config()->set('ai_manager.campaign.keyword', 'limpiavidrios');

        $contact = WaContact::create([
            'wa_id' => '51988888888',
            'phone' => '51988888888',
            'name' => 'Cliente Campaña',
            'role' => ContactRole::CUSTOMER,
            'is_authorized' => false,
        ]);

        $conversation = WaConversation::create([
            'wa_contact_id' => $contact->id,
            'mode' => ConversationMode::COMMERCIAL,
            'status' => 'open',
            'window_expires_at' => now()->addHours(24),
        ]);

        WaMessage::create([
            'wa_conversation_id' => $conversation->id,
            'wa_message_id' => 'METRICS-IN-1',
            'direction' => MessageDirection::INBOUND,
            'type' => 'text',
            'body' => 'Quiero el limpiavidrios',
            'status' => MessageStatus::RECEIVED,
            'created_at' => now()->subMinutes(2),
        ]);

        AgentMemory::create([
            'wa_conversation_id' => $conversation->id,
            'facts' => ['order_draft' => [
                'product_id' => $product->id,
                'agency_id' => 1,
                'dni' => '12345678',
            ]],
            'version' => 1,
        ]);

        $user = User::factory()->create();

        $paid = Order::create([
            'order_number' => 'METRICS-PAID',
            'source' => 'whatsapp',
            'user_id' => $user->id,
            'status' => OrderStatus::CONFIRMED,
            'payment_status' => PaymentStatus::PAID,
            'subtotal' => 43,
            'total' => 43,
            'customer_snapshot' => ['name' => 'Cliente', 'phone' => '51988888888'],
        ]);

        OrderItem::create([
            'order_id' => $paid->id,
            'product_id' => $product->id,
            'product_name' => $product->name,
            'quantity' => 2,
            'unit_price' => 21.50,
            'line_subtotal' => 43,
            'status' => 'active',
        ]);

        $pending = Order::create([
            'order_number' => 'METRICS-PENDING',
            'source' => 'whatsapp',
            'user_id' => $user->id,
            'status' => OrderStatus::CONFIRMED,
            'payment_status' => PaymentStatus::PENDING,
            'subtotal' => 22.90,
            'total' => 22.90,
            'customer_snapshot' => ['name' => 'Cliente 2', 'phone' => '51977777777'],
        ]);

        OrderItem::create([
            'order_id' => $pending->id,
            'product_id' => $product->id,
            'product_name' => $product->name,
            'quantity' => 1,
            'unit_price' => 22.90,
            'line_subtotal' => 22.90,
            'status' => 'active',
        ]);

        $campaign = app(AiMetricsService::class)->campaign();

        $this->assertSame(1, $campaign['conversations']);
        $this->assertSame(2, $campaign['orders']);
        $this->assertSame(1, $campaign['paid_orders']);
        $this->assertSame(1, $campaign['pending_orders']);
        $this->assertSame(43.0, (float) $campaign['revenue']);
        $this->assertSame(2, $campaign['units_paid']);
        $this->assertSame(43.0, (float) $campaign['average_ticket']);
        $this->assertSame(1, $campaign['funnel']['with_product']);
        $this->assertSame(1, $campaign['funnel']['with_agency']);
        $this->assertSame(1, $campaign['funnel']['with_dni']);
        $this->assertSame(2, $campaign['funnel']['orders']);
        $this->assertSame(1, $campaign['funnel']['paid']);
    }
}
