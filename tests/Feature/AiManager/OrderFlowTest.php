<?php

namespace Tests\Feature\AiManager;

use App\Models\Category;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\ShalomAgency;
use App\Models\Supplier;
use App\Models\SupplierVariant;
use App\Modules\AiManager\Enums\ContactRole;
use App\Modules\AiManager\Enums\ConversationMode;
use App\Modules\AiManager\Models\WaContact;
use App\Modules\AiManager\Models\WaConversation;
use App\Modules\AiManager\Services\OrderDraftService;
use App\Modules\AiManager\Services\ShalomLocatorService;
use App\Modules\AiManager\Tools\AgentToolRegistry;
use App\Services\DniPeruService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class OrderFlowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('ai_manager.dry_run', true);
        config()->set('ai_manager.orders.ticket_days', 30);
        config()->set('ai_manager.payment', [
            'bank' => 'BCP',
            'account_type' => 'Cuenta Corriente Soles',
            'account' => '31007260777010',
            'cci' => '00231010726077701012',
            'yape' => '902517849',
            'holder' => 'César Baca',
        ]);

        $this->mock(DniPeruService::class, function ($mock) {
            $mock->shouldReceive('lookup')->andReturn([
                'dni' => '12345678',
                'full_name' => 'Juan Pérez Gómez',
                'names' => 'JUAN',
                'paternal' => 'PÉREZ',
                'maternal' => 'GÓMEZ',
            ]);
        });
    }

    public function test_el_borrador_resuelve_producto_cantidad_y_dni(): void
    {
        [$conversation] = $this->seedProductAndConversation();

        $draft = app(OrderDraftService::class)->update($conversation->id, [
            'product' => 'polo-brevare-test',
            'quantity' => 2,
            'dni' => '12345678',
        ]);

        $this->assertSame('Polo Brevare', $draft['product_name']);
        $this->assertSame(2, $draft['quantity']);
        $this->assertSame(89.82, (float) $draft['total']);
        $this->assertSame('Juan Pérez Gómez', $draft['customer_name']);
        $this->assertContains('agency', $draft['missing']);
        $this->assertFalse($draft['ready']);
    }

    public function test_dos_limpiavidrios_cuestan_44_y_por_mayor_22_90(): void
    {
        [$conversation] = $this->seedProductAndConversation();

        $category = Category::create([
            'name' => 'Limpieza',
            'slug' => 'limpieza-flow-test',
            'path' => 'limpieza-flow-test',
            'is_visible' => true,
        ]);

        $product = Product::create([
            'category_id' => $category->id,
            'name' => 'Limpiavidrios Magnético Doble Cara',
            'slug' => 'limpiavidrios-magnetico-doble-cara-cordon-seguridad',
            'short_description' => 'Limpiavidrios de prueba',
            'status' => true,
            'is_visible' => true,
        ]);

        ProductVariant::create([
            'product_id' => $product->id,
            'sku' => 'LIMPIA-44',
            'sale_price' => 23.90,
            'wholesale_price' => 22.90,
            'wholesale_min_quantity' => 3,
            'cost_price' => 10,
            'is_active' => true,
            'is_default' => true,
        ]);

        $draft = app(OrderDraftService::class)->update($conversation->id, [
            'product' => 'limpiavidrios',
            'quantity' => 2,
            'dni' => '12345678',
            'customer_name' => 'Cliente Prueba',
        ]);

        $this->assertSame(22.00, (float) $draft['unit_price']);
        $this->assertSame(44.0, (float) $draft['total']);

        $draft = app(OrderDraftService::class)->update($conversation->id, [
            'quantity' => 3,
        ]);

        $this->assertSame(22.90, (float) $draft['unit_price']);
        $this->assertSame(68.70, (float) $draft['total']);
    }

    public function test_crea_pedido_sin_afectar_stock_y_devuelve_ticket(): void
    {
        [$conversation, $agency] = $this->seedProductAndConversation();

        $draft = app(OrderDraftService::class)->update($conversation->id, [
            'product' => 'polo-brevare-test',
            'quantity' => 2,
            'dni' => '12345678',
            'agency_id' => $agency->id,
        ]);

        $this->assertTrue($draft['ready']);

        $result = app(AgentToolRegistry::class)->call('order_create', [
            'conversation_id' => $conversation->id,
            'payment_capture' => [
                'reference' => 'YP-123',
                'path' => 'C:/tmp/captura.jpg',
                'mime' => 'image/jpeg',
                'hash' => 'abc123',
            ],
        ]);

        $order = Order::query()->where('order_number', $result['order_number'])->first();

        $this->assertNotNull($order);
        $this->assertSame('whatsapp', $order->source);
        $this->assertSame('pending', $order->payment_status->value);
        $this->assertSame('confirmed', $order->status->value);
        $this->assertStringContainsString('por enviar', (string) $order->notes);
        $this->assertStringContainsString('pago pendiente', (string) $order->notes);
        $this->assertSame(89.82, (float) $order->total);
        $this->assertNotNull($order->pickup_code);
        $this->assertStringContainsString('/ticket/', $result['ticket_url']);
        $this->assertStringContainsString($order->order_number, $result['ticket_text']);

        $this->assertDatabaseHas('payments', [
            'order_id' => $order->id,
            'gateway' => 'manual',
            'method' => 'yape',
            'status' => 'pending',
            'amount' => 89.82,
        ]);

        $this->assertDatabaseHas('supplier_variants', [
            'stock' => 10,
            'reserved_stock' => 0,
        ]);
    }

    public function test_crear_pedido_es_idempotente(): void
    {
        [$conversation, $agency] = $this->seedProductAndConversation();

        app(OrderDraftService::class)->update($conversation->id, [
            'product' => 'polo-brevare-test',
            'quantity' => 1,
            'dni' => '12345678',
            'agency_id' => $agency->id,
        ]);

        $first = app(AgentToolRegistry::class)->call('order_create', [
            'conversation_id' => $conversation->id,
            'payment_capture' => ['path' => '/tmp/captura.jpg', 'hash' => 'hash-1', 'mime' => 'image/jpeg'],
        ]);
        $second = app(AgentToolRegistry::class)->call('order_create', ['conversation_id' => $conversation->id]);

        $this->assertFalse($first['already_created']);
        $this->assertTrue($second['already_created']);
        $this->assertSame($first['order_number'], $second['order_number']);
        $this->assertSame(1, Order::query()->count());
    }

    public function test_cambia_la_agencia_de_un_pedido_creado(): void
    {
        [$conversation, $agency] = $this->seedProductAndConversation();

        $newAgency = ShalomAgency::create([
            'code' => 'AGENCY-NEW',
            'department' => 'LIMA',
            'province' => 'LIMA',
            'district' => 'MIRAFLORES',
            'address' => 'Av. Nueva 456',
            'modality' => 'Regular',
            'latitude' => -12.12,
            'longitude' => -77.03,
            'active' => true,
        ]);

        app(OrderDraftService::class)->update($conversation->id, [
            'product' => 'polo-brevare-test',
            'quantity' => 1,
            'dni' => '12345678',
            'agency_id' => $agency->id,
        ]);

        $created = app(AgentToolRegistry::class)->call('order_create', [
            'conversation_id' => $conversation->id,
            'payment_capture' => ['path' => '/tmp/captura.jpg', 'hash' => 'hash-agency', 'mime' => 'image/jpeg'],
        ]);

        $updated = app(AgentToolRegistry::class)->call('order_change_agency', [
            'conversation_id' => $conversation->id,
            'agency_id' => $newAgency->id,
        ]);

        $order = Order::query()->where('order_number', $created['order_number'])->firstOrFail();

        $this->assertSame($created['order_number'], $updated['order_number']);
        $this->assertSame($newAgency->id, $order->address_snapshot['pickup_agency']['id']);
        $this->assertStringContainsString('Av. Nueva 456', $updated['ticket_text']);
    }

    public function test_payment_info_devuelve_cuenta_y_monto_del_borrador(): void
    {
        [$conversation] = $this->seedProductAndConversation();

        app(OrderDraftService::class)->update($conversation->id, [
            'product' => 'polo-brevare-test',
            'quantity' => 1,
        ]);

        $info = app(AgentToolRegistry::class)->call('payment_info', [
            'conversation_id' => $conversation->id,
        ]);

        $this->assertSame('902517849', $info['yape']);
        $this->assertSame('902 517 849', $info['yape_display']);
        $this->assertSame('César Baca', $info['holder']);
        $this->assertSame(49.90, (float) $info['amount']);
        $this->assertStringContainsString('Datos para el pago:', $info['message']);
        $this->assertStringContainsString('902 517 849', $info['message']);
        $this->assertStringContainsString('César Baca', $info['message']);
        $this->assertStringContainsString('Monto a pagar: S/ 49.90', $info['message']);
        $this->assertStringContainsString('Envío por Shalom', $info['message']);
        $this->assertStringContainsString('se paga al recoger', $info['message']);
        $this->assertStringNotContainsString('S/ 7 a S/ 10', $info['message']);
    }

    public function test_el_ticket_publico_funciona_con_url_firmada(): void
    {
        [$conversation, $agency] = $this->seedProductAndConversation();

        app(OrderDraftService::class)->update($conversation->id, [
            'product' => 'polo-brevare-test',
            'quantity' => 1,
            'dni' => '12345678',
            'agency_id' => $agency->id,
        ]);

        $result = app(AgentToolRegistry::class)->call('order_create', [
            'conversation_id' => $conversation->id,
            'payment_capture' => ['path' => '/tmp/captura.jpg', 'hash' => 'hash-ticket', 'mime' => 'image/jpeg'],
        ]);
        $order = Order::query()->where('order_number', $result['order_number'])->firstOrFail();

        $url = URL::temporarySignedRoute('store.ticket', now()->addDay(), ['order' => $order->order_number]);

        $this->get($url)
            ->assertOk()
            ->assertSee($order->order_number)
            ->assertSee('Polo Brevare');
    }

    public function test_busca_agencias_shalom_cercanas(): void
    {
        ShalomAgency::create([
            'code' => 'CHIMBOTE-1',
            'department' => 'ÁNCASH',
            'province' => 'SANTA',
            'district' => 'CHIMBOTE',
            'address' => 'Av. José Gálvez 123',
            'modality' => 'Regular',
            'latitude' => -9.08,
            'longitude' => -78.58,
            'active' => true,
        ]);

        ShalomAgency::create([
            'code' => 'LIMA-1',
            'department' => 'LIMA',
            'province' => 'LIMA',
            'district' => 'LIMA',
            'address' => 'Av. Abancay 456',
            'modality' => 'Regular',
            'latitude' => -12.05,
            'longitude' => -77.04,
            'active' => true,
        ]);

        Http::fake([
            '*nominatim.openstreetmap.org*' => Http::response([[
                'lat' => '-9.07',
                'lon' => '-78.59',
                'display_name' => 'Chimbote, Perú',
            ]], 200),
        ]);

        $result = app(ShalomLocatorService::class)->search('Chimbote', 3);

        $this->assertTrue($result['geocoded']);
        $this->assertSame('CHIMBOTE-1', $result['agencies'][0]['code']);
        $this->assertLessThan(5, $result['agencies'][0]['distance_km']);
    }

    /**
     * @return array{0: WaConversation, 1: ShalomAgency}
     */
    private function seedProductAndConversation(): array
    {
        $contact = WaContact::create([
            'wa_id' => '51988888888',
            'phone' => '51988888888',
            'name' => 'Cliente',
            'role' => ContactRole::CUSTOMER,
            'is_authorized' => false,
        ]);

        $conversation = WaConversation::create([
            'wa_contact_id' => $contact->id,
            'mode' => ConversationMode::COMMERCIAL,
            'status' => 'open',
            'window_expires_at' => now()->addHours(24),
        ]);

        $category = Category::create([
            'name' => 'Polos',
            'slug' => 'polos-flow-test',
            'path' => 'polos-flow-test',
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
            'sku' => 'POLO-FLOW-1',
            'sale_price' => 49.90,
            'cost_price' => 20,
            'is_active' => true,
            'is_default' => true,
        ]);

        $supplier = Supplier::create([
            'code' => 'SUP-FLOW',
            'business_name' => 'Proveedor de prueba',
            'status' => 'active',
        ]);

        SupplierVariant::create([
            'supplier_id' => $supplier->id,
            'product_variant_id' => $variant->id,
            'stock' => 10,
            'reserved_stock' => 0,
            'minimum_stock' => 3,
            'cost_price' => 20,
            'is_active' => true,
        ]);

        $agency = ShalomAgency::create([
            'code' => 'AGENCY-FLOW',
            'department' => 'LIMA',
            'province' => 'LIMA',
            'district' => 'LA VICTORIA',
            'address' => 'Av. Prueba 123',
            'modality' => 'Regular',
            'latitude' => -12.06,
            'longitude' => -77.02,
            'active' => true,
        ]);

        return [$conversation, $agency];
    }
}
