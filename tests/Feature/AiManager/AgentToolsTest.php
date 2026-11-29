<?php

namespace Tests\Feature\AiManager;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\Category;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\ShalomAgency;
use App\Models\Supplier;
use App\Models\SupplierVariant;
use App\Models\User;
use App\Modules\AiManager\Enums\ContactRole;
use App\Modules\AiManager\Enums\ConversationMode;
use App\Modules\AiManager\Enums\MessageDirection;
use App\Modules\AiManager\Enums\MessageStatus;
use App\Modules\AiManager\Enums\RunStatus;
use App\Modules\AiManager\Models\AgentRun;
use App\Modules\AiManager\Models\WaContact;
use App\Modules\AiManager\Models\WaConversation;
use App\Modules\AiManager\Models\WaMessage;
use App\Modules\AiManager\Tools\AgentToolRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AgentToolsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('ai_manager.whatsapp.numbers.commercial.phone_number_id', 'phone-id');
        config()->set('ai_manager.whatsapp.numbers.commercial.token', 'token');
        config()->set('ai_manager.agent.lease_seconds', 180);
        config()->set('ai_manager.agent.max_attempts', 3);
        config()->set('ai_manager.agent.batch_wait_seconds', 0);
    }

    public function test_reporta_ventas_del_periodo(): void
    {
        $order = $this->paidOrder();

        $result = $this->tools()->call('reports_sales', ['period' => 'today']);

        $this->assertSame(1, $result['orders']);
        $this->assertSame(100.0, (float) $result['revenue']);
        $this->assertSame(30.0, (float) $result['cost']);
        $this->assertSame(70.0, (float) $result['margin']);
        $this->assertSame(100.0, (float) $result['average_ticket']);
        $this->assertSame('Polo Brevare', $result['top_products'][0]['product']);
        $this->assertSame($order->order_number, Order::query()->first()->order_number);
    }

    public function test_lista_y_detalla_pedidos(): void
    {
        $order = $this->paidOrder();

        $list = $this->tools()->call('orders_list', ['payment_status' => 'paid', 'limit' => 5]);

        $this->assertCount(1, $list);
        $this->assertSame($order->order_number, $list[0]['order_number']);
        $this->assertSame(100.0, $list[0]['amount_paid']);

        $detail = $this->tools()->call('orders_get', ['order_number' => $order->order_number]);

        $this->assertSame($order->order_number, $detail['order_number']);
        $this->assertCount(1, $detail['items']);
        $this->assertSame('Polo Brevare', $detail['items'][0]['product']);
    }

    public function test_lista_cobros_pendientes(): void
    {
        $user = User::factory()->create();

        $order = Order::create([
            'order_number' => 'BRV-PEND-1',
            'user_id' => $user->id,
            'status' => OrderStatus::PENDING,
            'payment_status' => PaymentStatus::PENDING,
            'subtotal' => 50,
            'total' => 50,
            'customer_snapshot' => ['name' => 'Ana', 'phone' => '51977777777'],
        ]);

        $order->forceFill(['created_at' => now()->subHours(30)])->save();

        $result = $this->tools()->call('payments_pending', ['min_age_hours' => 24]);

        $this->assertSame(1, $result['count']);
        $this->assertSame(50.0, (float) $result['total']);
        $this->assertSame('BRV-PEND-1', $result['orders'][0]['order_number']);
    }

    public function test_consulta_cliente_por_telefono(): void
    {
        $user = User::factory()->create(['phone' => '51966666666']);
        $this->paidOrder($user);

        $result = $this->tools()->call('customers_get', ['phone' => '51966666666']);

        $this->assertSame($user->id, $result['user']['id']);
        $this->assertSame(1, $result['orders_count']);
        $this->assertSame(100.0, (float) $result['total_spent']);
    }

    public function test_busca_catalogo_y_consulta_stock(): void
    {
        $this->seedProduct();

        $catalog = $this->tools()->call('catalog_search', ['query' => 'Polo']);

        $this->assertCount(1, $catalog);
        $this->assertSame('Polo Brevare', $catalog[0]['name']);
        $this->assertSame(8, $catalog[0]['stock']);

        $stock = $this->tools()->call('stock_check', ['sku' => 'POLO-TEST-1']);

        $this->assertSame('Polo Brevare', $stock['product']);
        $this->assertSame(8, $stock['total_available']);
        $this->assertSame(8, $stock['variants'][0]['available']);
    }

    public function test_reclama_mensajes_con_lease_y_devuelve_contexto(): void
    {
        $conversation = $this->conversation();

        $message = WaMessage::create([
            'wa_conversation_id' => $conversation->id,
            'wa_message_id' => 'wamid.PULL-1',
            'direction' => MessageDirection::INBOUND,
            'type' => 'text',
            'body' => 'Hola, ¿tienen stock?',
            'status' => MessageStatus::RECEIVED,
        ]);

        $run = AgentRun::create([
            'wa_message_id' => $message->id,
            'status' => RunStatus::PENDING,
        ]);

        $result = $this->tools()->call('wa_pull_messages', ['agent_id' => 'laptop-1', 'limit' => 5]);

        $this->assertSame(1, $result['count']);
        $this->assertSame($run->id, $result['items'][0]['run_id']);
        $this->assertSame('Hola, ¿tienen stock?', $result['items'][0]['message']['body']);
        $this->assertSame('commercial', $result['items'][0]['conversation']['mode']);
        $this->assertCount(1, $result['items'][0]['history']);

        $this->assertSame(RunStatus::PROCESSING, $run->fresh()->status);
    }

    public function test_agrupa_mensajes_seguidos_en_una_sola_respuesta(): void
    {
        config()->set('ai_manager.agent.batch_wait_seconds', 5);

        $conversation = $this->conversation();

        $first = WaMessage::create([
            'wa_conversation_id' => $conversation->id,
            'wa_message_id' => 'wamid.BATCH-1',
            'direction' => MessageDirection::INBOUND,
            'type' => 'text',
            'body' => 'Hola',
            'status' => MessageStatus::RECEIVED,
        ]);

        $second = WaMessage::create([
            'wa_conversation_id' => $conversation->id,
            'wa_message_id' => 'wamid.BATCH-2',
            'direction' => MessageDirection::INBOUND,
            'type' => 'text',
            'body' => '¿Cuánto cuesta?',
            'status' => MessageStatus::RECEIVED,
        ]);

        $firstRun = AgentRun::create(['wa_message_id' => $first->id, 'status' => RunStatus::PENDING]);
        $secondRun = AgentRun::create(['wa_message_id' => $second->id, 'status' => RunStatus::PENDING]);

        $firstRun->forceFill(['created_at' => now()->subSeconds(20)])->save();
        $secondRun->forceFill(['created_at' => now()->subSeconds(20)])->save();

        $result = $this->tools()->call('wa_pull_messages', ['agent_id' => 'laptop-1', 'limit' => 5]);

        $this->assertSame(1, $result['count']);
        $this->assertSame($secondRun->id, $result['items'][0]['run_id']);
        $this->assertSame(RunStatus::SKIPPED, $firstRun->fresh()->status);
        $this->assertSame(RunStatus::PROCESSING, $secondRun->fresh()->status);
    }

    public function test_responde_un_mensaje_y_lo_marca_enviado(): void
    {
        Http::fake([
            '*' => Http::response(['messages' => [['id' => 'wamid.OUT-1']]], 200),
        ]);

        $conversation = $this->conversation();

        $inbound = WaMessage::create([
            'wa_conversation_id' => $conversation->id,
            'wa_message_id' => 'wamid.IN-1',
            'direction' => MessageDirection::INBOUND,
            'type' => 'text',
            'body' => 'Hola',
            'status' => MessageStatus::RECEIVED,
        ]);

        $result = $this->tools()->call('wa_reply', [
            'message_id' => $inbound->id,
            'body' => '¡Hola! ¿En qué te ayudo?',
        ]);

        $outbound = WaMessage::query()->find($result['outbound_message_id']);

        $this->assertNotNull($outbound);
        $this->assertSame(MessageDirection::OUTBOUND, $outbound->direction);
        $this->assertSame(MessageStatus::SENT, $outbound->status);
        $this->assertSame('wamid.OUT-1', $outbound->wa_message_id);

        Http::assertSent(fn ($request) => $request->url() === 'https://graph.facebook.com/v21.0/phone-id/messages'
            && $request['to'] === '51988888888');
    }

    public function test_cierra_un_trabajo_y_registra_consumo(): void
    {
        $conversation = $this->conversation();
        $message = WaMessage::create([
            'wa_conversation_id' => $conversation->id,
            'wa_message_id' => 'wamid.DONE-1',
            'direction' => MessageDirection::INBOUND,
            'type' => 'text',
            'body' => 'Gracias',
            'status' => MessageStatus::RECEIVED,
        ]);
        $run = AgentRun::create(['wa_message_id' => $message->id, 'status' => RunStatus::PENDING]);

        $this->tools()->call('wa_complete_run', [
            'run_id' => $run->id,
            'provider' => 'deepseek',
            'model' => 'deepseek-chat',
            'tokens_in' => 120,
            'tokens_out' => 40,
            'cost' => 0.0001,
        ]);

        $this->assertSame(RunStatus::DONE, $run->fresh()->status);
        $this->assertDatabaseHas('agent_usage_daily', [
            'provider' => 'deepseek',
            'model' => 'deepseek-chat',
            'runs' => 1,
            'tokens_in' => 120,
            'tokens_out' => 40,
        ]);
    }

    public function test_estado_del_pedido_en_despacho(): void
    {
        $conversation = $this->conversation();

        Order::create([
            'order_number' => 'TRACK-DESPACHO',
            'user_id' => null,
            'status' => OrderStatus::CONFIRMED,
            'payment_status' => PaymentStatus::PAID,
            'subtotal' => 22.90,
            'total' => 22.90,
            'customer_snapshot' => ['name' => 'Cliente', 'phone' => '51988888888'],
        ]);

        $result = $this->tools()->call('order_tracking', ['conversation_id' => $conversation->id]);

        $this->assertTrue($result['found']);
        $this->assertFalse($result['is_shipped']);
        $this->assertSame('TRACK-DESPACHO', $result['order_number']);
        $this->assertStringContainsString('despacho', $result['message']);
        $this->assertStringContainsString('seguimiento', $result['message']);
        $this->assertStringContainsString('DNI', $result['message']);
    }

    public function test_estado_del_pedido_encuentra_telefono_local_de_panel(): void
    {
        $conversation = $this->conversation();

        Order::create([
            'order_number' => 'TRACK-LOCAL',
            'user_id' => null,
            'status' => OrderStatus::PROCESSING,
            'payment_status' => PaymentStatus::PAID,
            'subtotal' => 22.90,
            'total' => 22.90,
            'customer_snapshot' => ['name' => 'Cliente', 'phone' => '988888888'],
        ]);

        $result = $this->tools()->call('order_tracking', ['conversation_id' => $conversation->id]);

        $this->assertTrue($result['found']);
        $this->assertSame('TRACK-LOCAL', $result['order_number']);
        $this->assertFalse($result['is_shipped']);
    }

    public function test_estado_del_pedido_enviado_muestra_url_de_seguimiento(): void
    {
        $conversation = $this->conversation();

        Order::create([
            'order_number' => 'TRACK-ENVIADO',
            'user_id' => null,
            'status' => OrderStatus::SHIPPED,
            'payment_status' => PaymentStatus::PAID,
            'subtotal' => 22.90,
            'total' => 22.90,
            'customer_snapshot' => ['name' => 'Cliente', 'phone' => '51988888888'],
        ]);

        $result = $this->tools()->call('order_tracking', ['conversation_id' => $conversation->id]);

        $this->assertTrue($result['found']);
        $this->assertTrue($result['is_shipped']);
        $this->assertStringContainsString('seguimiento', $result['message']);
        $this->assertStringContainsString('DNI', $result['message']);
    }

    public function test_deriva_la_conversacion_a_un_asesor(): void
    {
        config()->set('ai_manager.dry_run', true);

        $conversation = $this->conversation();

        $result = $this->tools()->call('wa_request_handoff', [
            'conversation_id' => $conversation->id,
            'reason' => 'El cliente pidió un asesor',
        ]);

        $this->assertTrue($result['handoff']);
        $this->assertSame('handoff', $conversation->fresh()->status);
        $this->assertNotNull($conversation->fresh()->handoff_at);
    }

    public function test_envia_una_tarjeta_con_botones(): void
    {
        Http::fake([
            '*' => Http::response(['messages' => [['id' => 'wamid.BTN-1']]], 200),
        ]);

        $conversation = $this->conversation();

        $result = $this->tools()->call('wa_send_buttons', [
            'conversation_id' => $conversation->id,
            'body' => "Limpiavidrios Magnético\nPrecio: S/ 22.90\n2 unidades: S/ 43",
            'image_url' => 'https://res.cloudinary.com/demo/image/upload/producto.jpg',
            'buttons' => [
                ['id' => 'qty:1', 'title' => '1 unidad'],
                ['id' => 'qty:2', 'title' => '2 unidades'],
                ['id' => 'info', 'title' => 'Más info'],
            ],
            'footer' => 'Envío Shalom se paga al recoger',
        ]);

        $outbound = WaMessage::query()->find($result['outbound_message_id']);

        $this->assertSame('interactive', $outbound->type);
        $this->assertSame(MessageStatus::SENT, $outbound->status);
        $this->assertSame('buttons', $outbound->media['kind']);
        $this->assertCount(3, $outbound->media['buttons']);

        Http::assertSent(fn ($request) => $request['type'] === 'interactive'
            && $request['interactive']['type'] === 'button'
            && count($request['interactive']['action']['buttons']) === 3
            && $request['interactive']['header']['image']['link'] === 'https://res.cloudinary.com/demo/image/upload/producto.jpg');
    }

    public function test_envia_una_tarjeta_con_video(): void
    {
        Http::fake([
            '*' => Http::response(['messages' => [['id' => 'wamid.VID-1']]], 200),
        ]);

        $conversation = $this->conversation();

        $result = $this->tools()->call('wa_send_buttons', [
            'conversation_id' => $conversation->id,
            'body' => "Limpiavidrios Magnético\n• 1 unidad: S/ 23.90\n• 2 unidades: S/ 44",
            'video_url' => 'https://res.cloudinary.com/demo/video/upload/v1/producto.mp4',
            'buttons' => [
                ['id' => 'qty:1', 'title' => '1 unidad'],
                ['id' => 'qty:2', 'title' => '2 unidades'],
                ['id' => 'wholesale', 'title' => 'Por mayor'],
            ],
        ]);

        $outbound = WaMessage::query()->find($result['outbound_message_id']);

        $this->assertSame('interactive', $outbound->type);
        $this->assertSame('buttons', $outbound->media['kind']);
        $this->assertSame('https://res.cloudinary.com/demo/video/upload/v1/producto.mp4', $outbound->media['video']);

        Http::assertSent(fn ($request) => $request['type'] === 'interactive'
            && $request['interactive']['header']['type'] === 'video'
            && $request['interactive']['header']['video']['link'] === 'https://res.cloudinary.com/demo/video/upload/v1/producto.mp4');
    }

    public function test_envia_agencias_como_lista_interactiva(): void
    {
        ShalomAgency::create([
            'code' => 'LIST-AGENCY',
            'department' => 'ÁNCASH',
            'province' => 'SANTA',
            'district' => 'CHIMBOTE',
            'address' => 'Av. José Gálvez 123',
            'modality' => 'Regular',
            'latitude' => -9.08,
            'longitude' => -78.58,
            'active' => true,
        ]);

        Http::fake([
            '*nominatim.openstreetmap.org*' => Http::response([], 200),
            '*' => Http::response(['messages' => [['id' => 'wamid.LIST-1']]], 200),
        ]);

        $conversation = $this->conversation();

        $result = $this->tools()->call('wa_send_agency_list', [
            'conversation_id' => $conversation->id,
            'location' => 'Chimbote',
            'limit' => 3,
        ]);

        $this->assertTrue($result['sent']);

        $outbound = WaMessage::query()->find($result['outbound_message_id']);

        $this->assertSame('interactive', $outbound->type);
        $this->assertSame('list', $outbound->media['kind']);
        $this->assertSame('agency:'.$result['agencies'][0]['id'], $outbound->media['sections'][0]['rows'][0]['id']);

        Http::assertSent(fn ($request) => str_contains($request->url(), 'graph.facebook.com')
            && $request['type'] === 'interactive'
            && $request['interactive']['type'] === 'list');
    }

    public function test_envia_una_imagen_de_producto(): void
    {
        Http::fake([
            '*' => Http::response(['messages' => [['id' => 'wamid.IMG-1']]], 200),
        ]);

        $conversation = $this->conversation();
        $inbound = WaMessage::create([
            'wa_conversation_id' => $conversation->id,
            'wa_message_id' => 'wamid.IN-IMG',
            'direction' => MessageDirection::INBOUND,
            'type' => 'text',
            'body' => 'Muéstrame el producto',
            'status' => MessageStatus::RECEIVED,
        ]);

        $result = $this->tools()->call('wa_send_image', [
            'message_id' => $inbound->id,
            'image_url' => 'https://res.cloudinary.com/demo/image/upload/producto.jpg',
            'caption' => 'Polo Brevare',
        ]);

        $outbound = WaMessage::query()->find($result['outbound_message_id']);

        $this->assertSame('image', $outbound->type);
        $this->assertSame(MessageStatus::SENT, $outbound->status);
        $this->assertSame('wamid.IMG-1', $outbound->wa_message_id);

        Http::assertSent(fn ($request) => $request['type'] === 'image'
            && $request['image']['link'] === 'https://res.cloudinary.com/demo/image/upload/producto.jpg');
    }

    public function test_descarga_una_imagen_recibida_y_la_guarda(): void
    {
        $bytes = 'fake-image-bytes';

        Http::fake([
            '*graph.facebook.com*/MEDIA-123*' => Http::response([
                'url' => 'https://lookaside.example.com/media-123',
                'mime_type' => 'image/jpeg',
            ], 200),
            'https://lookaside.example.com/*' => Http::response($bytes, 200, ['Content-Type' => 'image/jpeg']),
        ]);

        $conversation = $this->conversation();
        $inbound = WaMessage::create([
            'wa_conversation_id' => $conversation->id,
            'wa_message_id' => 'wamid.IN-MEDIA',
            'direction' => MessageDirection::INBOUND,
            'type' => 'image',
            'media' => ['type' => 'image', 'id' => 'MEDIA-123'],
            'status' => MessageStatus::RECEIVED,
        ]);

        $result = $this->tools()->call('wa_download_media', [
            'message_id' => $inbound->id,
            'include_base64' => true,
        ]);

        $this->assertSame(hash('sha256', $bytes), $result['hash']);
        $this->assertFileExists($result['path']);
        $this->assertSame($bytes, base64_decode($result['base64']));

        @unlink($result['path']);
    }

    public function test_dry_run_no_envia_nada_a_meta(): void
    {
        config()->set('ai_manager.dry_run', true);
        Http::fake();

        $conversation = $this->conversation();
        $inbound = WaMessage::create([
            'wa_conversation_id' => $conversation->id,
            'wa_message_id' => 'wamid.IN-DRY',
            'direction' => MessageDirection::INBOUND,
            'type' => 'text',
            'body' => 'Hola',
            'status' => MessageStatus::RECEIVED,
        ]);

        $result = $this->tools()->call('wa_reply', [
            'message_id' => $inbound->id,
            'body' => 'Respuesta de prueba',
        ]);

        $outbound = WaMessage::query()->find($result['outbound_message_id']);

        $this->assertSame(MessageStatus::SENT, $outbound->status);
        $this->assertSame('Respuesta de prueba', $outbound->body);
        $this->assertStringContainsString('dry_run', json_encode($outbound->raw));
        Http::assertNothingSent();
    }

    public function test_el_comando_simula_un_mensaje_entrante(): void
    {
        config()->set('ai_manager.whatsapp.admin_numbers', ['51911111111']);

        $this->artisan('ai:simulate', [
            'text' => '¿Cuánto vendimos hoy?',
            '--from' => '51911111111',
        ])->assertSuccessful();

        $this->assertDatabaseHas('wa_contacts', [
            'wa_id' => '51911111111',
            'role' => ContactRole::ADMIN->value,
        ]);

        $this->assertDatabaseHas('wa_messages', [
            'body' => '¿Cuánto vendimos hoy?',
            'direction' => MessageDirection::INBOUND->value,
        ]);

        $this->assertDatabaseHas('agent_runs', ['status' => RunStatus::PENDING->value]);
    }

    private function tools(): AgentToolRegistry
    {
        return app(AgentToolRegistry::class);
    }

    private function conversation(): WaConversation
    {
        $contact = WaContact::create([
            'wa_id' => '51988888888',
            'phone' => '51988888888',
            'name' => 'Cliente',
            'role' => ContactRole::CUSTOMER,
            'is_authorized' => false,
        ]);

        return WaConversation::create([
            'wa_contact_id' => $contact->id,
            'mode' => ConversationMode::COMMERCIAL,
            'status' => 'open',
            'window_expires_at' => now()->addHours(24),
        ]);
    }

    private function paidOrder(?User $user = null): Order
    {
        $user ??= User::factory()->create();

        $order = Order::create([
            'order_number' => 'BRV-TEST-'.uniqid(),
            'user_id' => $user->id,
            'status' => OrderStatus::CONFIRMED,
            'payment_status' => PaymentStatus::PAID,
            'subtotal' => 100,
            'shipping_total' => 0,
            'discount_total' => 0,
            'total' => 100,
            'cost_total' => 30,
            'customer_snapshot' => ['name' => 'Ana', 'phone' => $user->phone],
            'paid_at' => now(),
        ]);

        OrderItem::create([
            'order_id' => $order->id,
            'product_name' => 'Polo Brevare',
            'quantity' => 2,
            'unit_price' => 50,
            'unit_cost' => 15,
            'line_subtotal' => 100,
            'line_cost_total' => 30,
            'status' => 'active',
        ]);

        Payment::create([
            'order_id' => $order->id,
            'user_id' => $user->id,
            'gateway' => 'culqi',
            'method' => 'card',
            'amount' => 100,
            'currency' => 'PEN',
            'status' => PaymentStatus::PAID,
            'paid_at' => now(),
        ]);

        return $order;
    }

    private function seedProduct(): void
    {
        $category = Category::create([
            'name' => 'Polos',
            'slug' => 'polos-test',
            'path' => 'polos-test',
            'is_visible' => true,
        ]);

        $product = Product::create([
            'category_id' => $category->id,
            'name' => 'Polo Brevare',
            'slug' => 'polo-brevare-test',
            'short_description' => 'Polo de prueba',
            'status' => true,
            'is_visible' => true,
        ]);

        $variant = ProductVariant::create([
            'product_id' => $product->id,
            'sku' => 'POLO-TEST-1',
            'sale_price' => 49.90,
            'cost_price' => 20,
            'is_active' => true,
            'is_default' => true,
        ]);

        $supplier = Supplier::create([
            'code' => 'SUP-TEST',
            'business_name' => 'Proveedor de prueba',
            'status' => 'active',
        ]);

        SupplierVariant::create([
            'supplier_id' => $supplier->id,
            'product_variant_id' => $variant->id,
            'stock' => 10,
            'reserved_stock' => 2,
            'minimum_stock' => 3,
            'is_active' => true,
        ]);
    }
}
