<?php

namespace Tests\Feature\AiManager;

use App\Models\User;
use App\Modules\AiManager\Enums\ContactRole;
use App\Modules\AiManager\Enums\ConversationMode;
use App\Modules\AiManager\Models\WaContact;
use App\Modules\AiManager\Models\WaConversation;
use Database\Seeders\RolesAndPermissionsSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AiPanelTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([
            RolesAndPermissionsSeeder::class,
            UserSeeder::class,
        ]);
    }

    public function test_admin_puede_abrir_el_panel_de_ia(): void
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

        $admin = User::where('email', 'administracion@brevare.com')->firstOrFail();

        $this->actingAs($admin)
            ->get(route('admin.ai.dashboard'))
            ->assertOk()
            ->assertSee('Campaña');

        $this->actingAs($admin)
            ->get(route('admin.ai.conversations'))
            ->assertOk()
            ->assertSee('Cliente');

        $this->actingAs($admin)
            ->get(route('admin.ai.conversation', $conversation))
            ->assertOk()
            ->assertSee('Cliente');
    }
}
