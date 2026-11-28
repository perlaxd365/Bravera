<?php

namespace App\Console\Commands;

use App\Modules\AiManager\Models\WaContact;
use Illuminate\Console\Command;

/**
 * Lista o administra los contactos personales/familiares que el agente debe ignorar.
 */
class AiPersonal extends Command
{
    protected $signature = 'ai:personal
        {wa_id? : Número del contacto (con o sin +)}
        {--remove : Quitar de la lista personal}
        {--list : Listar los contactos personales}';

    protected $description = 'Lista o marca contactos como personales para que el agente no responda.';

    public function handle(): int
    {
        $waId = preg_replace('/[^0-9]/', '', (string) $this->argument('wa_id')) ?? '';

        if ($this->option('list') || $waId === '') {
            $contacts = WaContact::query()
                ->where('is_personal', true)
                ->orderBy('name')
                ->get(['wa_id', 'name', 'last_message_at']);

            if ($contacts->isEmpty()) {
                $this->info('No hay contactos marcados como personales.');

                return self::SUCCESS;
            }

            $this->table(
                ['Número', 'Nombre', 'Último mensaje'],
                $contacts->map(fn (WaContact $contact) => [
                    $contact->wa_id,
                    $contact->name,
                    $contact->last_message_at?->format('d/m/Y H:i'),
                ])->all(),
            );

            return self::SUCCESS;
        }

        $contact = WaContact::query()->where('wa_id', $waId)->first();

        if ($contact === null) {
            $this->error('No se encontró el contacto '.$waId.'.');

            return self::FAILURE;
        }

        $personal = ! $this->option('remove');

        $contact->update(['is_personal' => $personal]);

        $this->info(
            $personal
                ? 'Contacto '.$waId.' marcado como personal. El agente no responderá.'
                : 'Contacto '.$waId.' habilitado para el agente.'
        );

        return self::SUCCESS;
    }
}
