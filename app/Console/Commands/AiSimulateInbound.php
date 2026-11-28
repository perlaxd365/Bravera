<?php

namespace App\Console\Commands;

use App\Modules\AiManager\Models\AgentRun;
use App\Modules\AiManager\Models\WaContact;
use App\Modules\AiManager\Models\WaMessage;
use App\Modules\AiManager\Services\InboxService;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Simula un mensaje entrante de WhatsApp sin pasar por Meta.
 *
 * Sirve para probar la ingesta y el agente en local: crea el contacto, la
 * conversación, el mensaje y el trabajo pendiente, exactamente como lo haría
 * el webhook. No programa la respuesta de cortesía para no ensuciar la prueba.
 */
class AiSimulateInbound extends Command
{
    protected $signature = 'ai:simulate
        {text : Texto del mensaje}
        {--from= : Número remitente (internacional, sin +)}
        {--name= : Nombre del remitente}';

    protected $description = 'Simula un mensaje entrante de WhatsApp para probar el AI Manager.';

    public function handle(InboxService $inbox): int
    {
        $from = (string) ($this->option('from') ?: (config('ai_manager.whatsapp.admin_numbers')[0] ?? '51900000000'));
        $from = preg_replace('/[^0-9]/', '', $from) ?? '';
        $name = (string) ($this->option('name') ?: 'Prueba local');
        $text = (string) $this->argument('text');

        if ($from === '' || trim($text) === '') {
            $this->error('Indica un número y un texto válidos.');

            return self::FAILURE;
        }

        $waMessageId = 'wamid.SIM-'.now()->timestamp.'-'.Str::lower(Str::random(6));

        $inbox->ingest([
            'messages' => [[
                'wa_message_id' => $waMessageId,
                'from' => $from,
                'name' => $name,
                'type' => 'text',
                'body' => $text,
                'media' => null,
                'timestamp' => now(),
                'phone_number_id' => (string) config('ai_manager.whatsapp.numbers.commercial.phone_number_id'),
                'raw' => ['simulated' => true],
            ]],
            'statuses' => [],
        ], scheduleOfflineReply: false);

        $contact = WaContact::query()->where('wa_id', $from)->first();
        $message = WaMessage::query()->where('wa_message_id', $waMessageId)->first();
        $run = $message ? AgentRun::query()->where('wa_message_id', $message->id)->first() : null;

        $this->info('Mensaje simulado creado.');
        $this->line('  contacto: '.($contact?->wa_id ?? 'n/d').' ('.($contact?->role->value ?? 'n/d').')');
        $this->line('  mensaje : #'.($message?->id ?? 'n/d').'  wa_message_id: '.$waMessageId);
        $this->line('  run     : #'.($run?->id ?? 'n/d').'  estado: '.($run?->status->value ?? 'n/d'));

        $this->newLine();
        $this->comment('Ahora ejecuta el agente (en otra terminal):');
        $this->line('  cd brevare-agent');
        $this->line('  .\.venv\Scripts\Activate.ps1');
        $this->line('  python run_agent.py --once');

        return self::SUCCESS;
    }
}
