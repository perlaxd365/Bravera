<?php

namespace Tests\Feature\AiManager;

use App\Modules\AiManager\Enums\ContactRole;
use App\Modules\AiManager\Enums\ConversationMode;
use App\Modules\AiManager\Enums\MessageDirection;
use App\Modules\AiManager\Enums\MessageStatus;
use App\Modules\AiManager\Enums\RunStatus;
use App\Modules\AiManager\Models\WaContact;
use App\Modules\AiManager\Models\WaConversation;
use App\Modules\AiManager\Models\WaMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WhatsAppWebhookTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'whatsapp-test-secret';

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('ai_manager.whatsapp.app_secret', self::SECRET);
        config()->set('ai_manager.whatsapp.require_signature', true);
        config()->set('ai_manager.whatsapp.verify_token', 'verify-token-test');
        config()->set('ai_manager.whatsapp.admin_numbers', ['51911111111']);
        config()->set('ai_manager.agent.offline_reply_enabled', false);
    }

    public function test_verifica_el_webhook_con_el_token_correcto(): void
    {
        $this->get('/webhooks/whatsapp?hub.mode=subscribe&hub.verify_token=verify-token-test&hub.challenge=abc123')
            ->assertOk()
            ->assertSee('abc123');

        $this->get('/webhooks/whatsapp?hub.mode=subscribe&hub.verify_token=incorrecto&hub.challenge=abc123')
            ->assertForbidden();
    }

    public function test_rechaza_un_webhook_sin_firma_valida(): void
    {
        $this->call('POST', '/webhooks/whatsapp', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256=invalida',
        ], $this->payload())->assertUnauthorized();

        $this->assertDatabaseCount('wa_messages', 0);
    }

    public function test_ingesta_un_mensaje_administrador_y_crea_trabajo(): void
    {
        $this->postSigned($this->payload())->assertOk()->assertJsonPath('ok', true);

        $contact = WaContact::query()->where('wa_id', '51911111111')->first();

        $this->assertNotNull($contact);
        $this->assertSame(ContactRole::ADMIN, $contact->role);
        $this->assertTrue($contact->is_authorized);

        $conversation = WaConversation::query()->where('wa_contact_id', $contact->id)->first();

        $this->assertNotNull($conversation);
        $this->assertSame(ConversationMode::ADMIN, $conversation->mode);

        $message = WaMessage::query()->where('wa_message_id', 'wamid.TEST-1')->first();

        $this->assertNotNull($message);
        $this->assertSame(MessageDirection::INBOUND, $message->direction);
        $this->assertSame(MessageStatus::RECEIVED, $message->status);
        $this->assertSame('¿Cuánto vendimos hoy?', $message->body);

        $this->assertDatabaseHas('agent_runs', [
            'wa_message_id' => $message->id,
            'status' => RunStatus::PENDING->value,
        ]);
    }

    public function test_deduplica_webhooks_repetidos(): void
    {
        $this->postSigned($this->payload())->assertOk();
        $this->postSigned($this->payload())->assertOk();

        $this->assertDatabaseCount('wa_messages', 1);
        $this->assertDatabaseCount('agent_runs', 1);
        $this->assertDatabaseCount('wa_conversations', 1);
    }

    public function test_un_cliente_normal_se_marca_como_customer(): void
    {
        $this->postSigned($this->payload(from: '51988888888', name: 'Cliente'))->assertOk();

        $contact = WaContact::query()->where('wa_id', '51988888888')->first();

        $this->assertNotNull($contact);
        $this->assertSame(ContactRole::CUSTOMER, $contact->role);
        $this->assertFalse($contact->is_authorized);

        $conversation = WaConversation::query()->where('wa_contact_id', $contact->id)->first();
        $this->assertSame(ConversationMode::COMMERCIAL, $conversation->mode);
    }

    public function test_no_procesa_mensajes_en_handoff(): void
    {
        $contact = WaContact::create([
            'wa_id' => '51988888888',
            'phone' => '51988888888',
            'name' => 'Cliente',
            'role' => ContactRole::CUSTOMER,
            'is_authorized' => false,
        ]);

        WaConversation::create([
            'wa_contact_id' => $contact->id,
            'mode' => ConversationMode::COMMERCIAL,
            'status' => 'handoff',
            'handoff_at' => now(),
        ]);

        $this->postSigned($this->payload(from: '51988888888', name: 'Cliente'))->assertOk();

        $this->assertDatabaseCount('wa_messages', 1);
        $this->assertDatabaseCount('agent_runs', 0);
    }

    public function test_no_crea_trabajo_para_un_contacto_personal(): void
    {
        WaContact::create([
            'wa_id' => '51955555555',
            'phone' => '51955555555',
            'name' => 'Familiar',
            'role' => ContactRole::CUSTOMER,
            'is_authorized' => false,
            'is_personal' => true,
        ]);

        $this->postSigned($this->payload(from: '51955555555', name: 'Familiar'))->assertOk();

        $this->assertDatabaseCount('wa_messages', 1);
        $this->assertDatabaseCount('agent_runs', 0);
    }

    public function test_guarda_la_seleccion_de_una_lista_interactiva(): void
    {
        $json = json_encode([
            'object' => 'whatsapp_business_account',
            'entry' => [[
                'id' => 'waba-test',
                'changes' => [[
                    'field' => 'messages',
                    'value' => [
                        'messaging_product' => 'whatsapp',
                        'metadata' => [
                            'display_phone_number' => '51900000000',
                            'phone_number_id' => 'phone-number-id',
                        ],
                        'contacts' => [[
                            'profile' => ['name' => 'Cliente'],
                            'wa_id' => '51988888888',
                        ]],
                        'messages' => [[
                            'from' => '51988888888',
                            'id' => 'wamid.INT-1',
                            'timestamp' => (string) now()->timestamp,
                            'type' => 'interactive',
                            'interactive' => [
                                'type' => 'list_reply',
                                'list_reply' => [
                                    'id' => 'agency:83',
                                    'title' => 'Av. José Pardo',
                                    'description' => 'Miraflores, Lima',
                                ],
                            ],
                        ]],
                    ],
                ]],
            ]],
        ], JSON_UNESCAPED_UNICODE);

        $this->postSigned($json)->assertOk();

        $message = WaMessage::query()->where('wa_message_id', 'wamid.INT-1')->first();

        $this->assertNotNull($message);
        $this->assertSame('interactive', $message->type);
        $this->assertSame('Av. José Pardo [agency:83]', $message->body);
    }

    public function test_actualiza_el_estado_de_un_mensaje_saliente(): void
    {
        $contact = WaContact::create([
            'wa_id' => '51988888888',
            'phone' => '51988888888',
            'role' => ContactRole::CUSTOMER,
            'is_authorized' => false,
        ]);

        $conversation = WaConversation::create([
            'wa_contact_id' => $contact->id,
            'mode' => ConversationMode::COMMERCIAL,
        ]);

        $outbound = WaMessage::create([
            'wa_conversation_id' => $conversation->id,
            'wa_message_id' => 'wamid.OUT-1',
            'direction' => MessageDirection::OUTBOUND,
            'type' => 'text',
            'body' => 'Hola',
            'status' => MessageStatus::SENT,
        ]);

        $this->postSigned($this->statusPayload('wamid.OUT-1', 'delivered'))->assertOk();

        $outbound->refresh();

        $this->assertSame(MessageStatus::DELIVERED, $outbound->status);
        $this->assertNotNull($outbound->delivered_at);
    }

    private function postSigned(string $json)
    {
        $signature = 'sha256='.hash_hmac('sha256', $json, self::SECRET);

        return $this->call('POST', '/webhooks/whatsapp', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => $signature,
        ], $json);
    }

    private function payload(string $from = '51911111111', string $name = 'Cesar'): string
    {
        return json_encode([
            'object' => 'whatsapp_business_account',
            'entry' => [[
                'id' => 'waba-test',
                'changes' => [[
                    'field' => 'messages',
                    'value' => [
                        'messaging_product' => 'whatsapp',
                        'metadata' => [
                            'display_phone_number' => '51900000000',
                            'phone_number_id' => 'phone-number-id',
                        ],
                        'contacts' => [[
                            'profile' => ['name' => $name],
                            'wa_id' => $from,
                        ]],
                        'messages' => [[
                            'from' => $from,
                            'id' => 'wamid.TEST-1',
                            'timestamp' => (string) now()->timestamp,
                            'type' => 'text',
                            'text' => ['body' => '¿Cuánto vendimos hoy?'],
                        ]],
                    ],
                ]],
            ]],
        ], JSON_UNESCAPED_UNICODE);
    }

    private function statusPayload(string $waMessageId, string $status): string
    {
        return json_encode([
            'object' => 'whatsapp_business_account',
            'entry' => [[
                'id' => 'waba-test',
                'changes' => [[
                    'field' => 'messages',
                    'value' => [
                        'messaging_product' => 'whatsapp',
                        'metadata' => [
                            'display_phone_number' => '51900000000',
                            'phone_number_id' => 'phone-number-id',
                        ],
                        'statuses' => [[
                            'id' => $waMessageId,
                            'status' => $status,
                            'recipient_id' => '51988888888',
                            'timestamp' => (string) now()->timestamp,
                        ]],
                    ],
                ]],
            ]],
        ]);
    }
}
