<?php

namespace App\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Seguimiento de pedidos de Shalom.
 *
 * El sitio shalom.com.pe protege su API con reCAPTCHA v3, pero el backend
 * (newwebservices.shalomcontrol.com) responde al mismo endpoint sin captcha.
 * Consultamos ese backend directamente con el N° de orden y el código.
 */
class ShalomTrackingService
{
    private const BASE = 'https://newwebservices.shalomcontrol.com/api/v1/web';

    /**
     * @return array<string, mixed>|null
     */
    public function track(string $numero, string $codigo): ?array
    {
        $numero = trim(preg_replace('/\D+/', '', $numero) ?? '');
        $codigo = strtoupper(trim(preg_replace('/[^A-Za-z0-9]+/', '', $codigo) ?? ''));

        if (! preg_match('/^\d{8,10}$/', $numero) || ! preg_match('/^[A-Z0-9]{4}$/', $codigo)) {
            return null;
        }

        $cacheKey = 'shalom:track:'.$numero.':'.$codigo;
        $cached = Cache::get($cacheKey);

        if (is_array($cached) && ! empty($cached)) {
            return $cached;
        }

        $search = $this->post('/rastrea/buscar', [
            'numero' => $numero,
            'codigo' => $codigo,
            'ose_id' => '',
            'recaptcha_token' => '',
        ]);

        if (! is_array($search) || empty($search['success']) || empty($search['data'])) {
            return null;
        }

        $data = (array) $search['data'];
        $estados = [];

        $oseId = (int) ($data['ose_id'] ?? 0);

        if ($oseId > 0) {
            $statusResponse = $this->post('/rastrea/estados', ['ose_id' => $oseId]);

            if (is_array($statusResponse) && ! empty($statusResponse['success'])) {
                $estados = (array) ($statusResponse['data'] ?? []);
            }
        }

        $result = $this->normalize($data, $estados);
        Cache::put($cacheKey, $result, now()->addMinutes(2));

        return $result;
    }

    /**
     * Construye un seguimiento manual (o de respaldo) sin depender de Shalom.
     *
     * @param  array<string, mixed>|null  $base
     * @return array<string, mixed>
     */
    public function manual(string $stage, ?string $numero = null, ?string $codigo = null, ?array $base = null): array
    {
        $stage = in_array($stage, ['origen', 'transito', 'destino', 'entregado'], true) ? $stage : 'origen';
        $meta = $this->stageMeta($stage);
        $doneKeys = $this->stageOrder($stage);
        $now = now()->format('d/m/Y H:i');
        $base = is_array($base) ? $base : [];

        $steps = [];

        foreach (['origen', 'transito', 'destino', 'entregado'] as $key) {
            $done = in_array($key, $doneKeys, true);

            $steps[] = [
                'key' => $key,
                'label' => $this->stageMeta($key)['label'],
                'date' => $key === $stage ? $now : null,
                'done' => $done,
            ];
        }

        return [
            'numero' => (string) ($numero ?? ($base['numero'] ?? '')),
            'codigo' => (string) ($codigo ?? ($base['codigo'] ?? '')),
            'ose_id' => (int) ($base['ose_id'] ?? 0),
            'stage' => $stage,
            'label' => $meta['label'],
            'description' => $meta['description'],
            'demora' => false,
            'entregado' => $stage === 'entregado',
            'estado_pago' => (string) ($base['estado_pago'] ?? ''),
            'monto' => (string) ($base['monto'] ?? ''),
            'origen' => $base['origen'] ?? [
                'nombre' => '',
                'distrito' => '',
                'provincia' => '',
                'departamento' => '',
            ],
            'destino' => $base['destino'] ?? [
                'nombre' => '',
                'distrito' => '',
                'provincia' => '',
                'departamento' => '',
            ],
            'destinatario' => (string) ($base['destinatario'] ?? ''),
            'steps' => $steps,
            'current_date' => $now,
            'updated_at' => $now,
            'manual' => true,
        ];
    }

    /**
     * @return array{label: string, description: string}
     */
    private function stageMeta(string $stage): array
    {
        return match ($stage) {
            'transito' => ['label' => 'En tránsito', 'description' => 'Tu pedido está en camino.'],
            'destino' => ['label' => 'En destino', 'description' => 'Está listo para su recojo.'],
            'entregado' => ['label' => 'Entregado', 'description' => 'Tu pedido fue entregado.'],
            default => ['label' => 'En origen', 'description' => 'Tu pedido fue registrado en la agencia de origen.'],
        };
    }

    /**
     * @return list<string>
     */
    private function stageOrder(string $stage): array
    {
        return match ($stage) {
            'transito' => ['origen', 'transito'],
            'destino' => ['origen', 'transito', 'destino'],
            'entregado' => ['origen', 'transito', 'destino', 'entregado'],
            default => ['origen'],
        };
    }

    /**
     * @return array<string, mixed>|null
     */
    private function post(string $path, array $payload): ?array
    {
        $attempts = 2;

        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            try {
                $response = Http::asJson()
                    ->withHeaders([
                        'Origin' => 'https://shalom.com.pe',
                        'Referer' => 'https://shalom.com.pe/',
                        'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0 Safari/537.36',
                    ])
                    ->timeout(20)
                    ->post(self::BASE.$path, $payload);

                if ($response->successful()) {
                    $json = $response->json();

                    if (is_array($json)) {
                        return $json;
                    }
                }
            } catch (Throwable $e) {
                Log::warning('Seguimiento Shalom: error de consulta.', [
                    'path' => $path,
                    'intento' => $attempt,
                    'error' => $e->getMessage(),
                ]);
            }

            if ($attempt < $attempts) {
                usleep(1200000);
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $estados
     * @return array<string, mixed>
     */
    private function normalize(array $data, array $estados): array
    {
        $hito = fn (string $key): ?string => $this->formatDate(data_get($estados, $key.'.fecha'));

        $entregado = ! empty(data_get($estados, 'entregado')) || ! empty($data['entregado']);
        $destino = ! empty(data_get($estados, 'destino.completo'));
        $transito = ! empty(data_get($estados, 'transito.completo'));
        $origen = ! empty(data_get($estados, 'origen.fecha')) || ! empty($data['fecha_emision']);
        $demora = ! empty(data_get($estados, 'demora.completo'));

        if ($entregado) {
            $stage = 'entregado';
            $label = 'Entregado';
            $description = 'Tu pedido fue entregado.';
        } elseif ($destino) {
            $stage = 'destino';
            $label = 'En destino';
            $description = 'Está listo para su recojo.';
        } elseif ($transito) {
            $stage = 'transito';
            $label = 'En tránsito';
            $description = 'Tu pedido está en camino.';
        } else {
            $stage = 'origen';
            $label = 'En origen';
            $description = 'Tu pedido fue registrado en la agencia de origen.';
        }

        $steps = [
            ['key' => 'origen', 'label' => 'En origen', 'date' => $hito('origen') ?? $this->formatDate($data['fecha_emision'] ?? null), 'done' => $origen],
            ['key' => 'transito', 'label' => 'En tránsito', 'date' => $hito('transito'), 'done' => $transito],
            ['key' => 'destino', 'label' => 'En destino', 'date' => $hito('destino'), 'done' => $destino],
            ['key' => 'entregado', 'label' => 'Entregado', 'date' => $hito('entregado'), 'done' => $entregado],
        ];

        $currentDate = collect($steps)->where('done', true)->last()['date'] ?? null;

        return [
            'numero' => (string) ($data['numero_orden'] ?? ''),
            'codigo' => (string) ($data['codigo_orden'] ?? ''),
            'ose_id' => (int) ($data['ose_id'] ?? 0),
            'stage' => $stage,
            'label' => $label,
            'description' => $description,
            'demora' => $demora,
            'entregado' => $entregado,
            'estado_pago' => (string) ($data['estado_pago'] ?? ''),
            'monto' => (string) ($data['monto'] ?? ''),
            'origen' => [
                'nombre' => (string) data_get($data, 'origen.nombre', ''),
                'distrito' => (string) data_get($data, 'origen.distrito', ''),
                'provincia' => (string) data_get($data, 'origen.provincia', ''),
                'departamento' => (string) data_get($data, 'origen.departamento', ''),
            ],
            'destino' => [
                'nombre' => (string) data_get($data, 'destino.nombre', ''),
                'distrito' => (string) data_get($data, 'destino.distrito', ''),
                'provincia' => (string) data_get($data, 'destino.provincia', ''),
                'departamento' => (string) data_get($data, 'destino.departamento', ''),
            ],
            'destinatario' => (string) data_get($data, 'destinatario.nombre', ''),
            'steps' => $steps,
            'current_date' => $currentDate,
            'updated_at' => now()->format('d/m/Y H:i'),
        ];
    }

    private function formatDate(mixed $value): ?string
    {
        if (blank($value)) {
            return null;
        }

        try {
            return Carbon::parse($value)->format('d/m/Y H:i');
        } catch (Throwable) {
            return is_string($value) ? $value : null;
        }
    }
}
