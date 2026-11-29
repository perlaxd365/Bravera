<?php

namespace App\Modules\AiManager\Services;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\ShalomAgency;
use App\Models\SupplierVariant;
use App\Modules\AiManager\Models\AgentMemory;
use App\Modules\AiManager\Models\WaConversation;
use App\Services\DniPeruService;

/**
 * Mantiene el borrador de pedido de una conversación de WhatsApp.
 *
 * El agente va llenando los datos (producto, cantidad, agencia, DNI) y este
 * servicio resuelve precios y stock desde Laravel. El modelo de IA nunca
 * calcula importes ni inventa datos: solo indica lo que el cliente dijo.
 */
class OrderDraftService
{
    public function __construct(
        private readonly DniPeruService $dni,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function get(int $conversationId): array
    {
        return $this->present($this->draft($conversationId));
    }

    /**
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    public function update(int $conversationId, array $changes): array
    {
        $conversation = WaConversation::query()->with('contact')->findOrFail($conversationId);
        $draft = $this->draft($conversationId);

        if (filled($changes['product'] ?? null)
            || filled($changes['product_id'] ?? null)
            || filled($changes['product_slug'] ?? null)) {
            $product = $this->resolveProduct($changes);

            if ($product !== null) {
                $draft = array_merge($draft, $this->productSnapshot($product));
            }
        }

        if (isset($changes['quantity']) && is_numeric($changes['quantity'])) {
            $draft['quantity'] = min(max((int) $changes['quantity'], 1), 100);
        }

        if (filled($changes['location'] ?? null)) {
            $draft['location_text'] = trim((string) $changes['location']);
        }

        if (filled($changes['agency_id'] ?? null)) {
            $agency = ShalomAgency::query()->active()->find((int) $changes['agency_id']);

            if ($agency !== null) {
                $draft['agency_id'] = $agency->id;
                $draft['agency'] = $this->agencySnapshot($agency);
            }
        }

        if (filled($changes['dni'] ?? null)) {
            $dni = preg_replace('/\D+/', '', (string) $changes['dni']) ?? '';

            if (strlen($dni) === 8) {
                $draft['dni'] = $dni;

                if (blank($draft['customer_name'] ?? null)) {
                    $lookup = $this->dni->lookup($dni);

                    if ($lookup !== null) {
                        $draft['customer_name'] = $lookup['full_name'];
                    }
                }
            }
        }

        if (filled($changes['customer_name'] ?? null)) {
            $draft['customer_name'] = trim((string) $changes['customer_name']);
        }

        if (filled($changes['payment_capture'] ?? null) && is_array($changes['payment_capture'])) {
            $draft['payment_capture'] = $changes['payment_capture'];
        }

        $draft['phone'] = $conversation->contact?->wa_id;
        $draft['quantity'] = max((int) ($draft['quantity'] ?? 1), 1);

        if (filled($draft['variant_id'] ?? null)) {
            $variant = ProductVariant::query()->find((int) $draft['variant_id']);

            if ($variant !== null) {
                $draft['unit_price'] = round($variant->unitPriceForQuantity((int) $draft['quantity']), 2);
            }
        }

        if (filled($draft['product_id'] ?? null) && ! filled($draft['product_name'] ?? null)) {
            $product = Product::query()->find((int) $draft['product_id']);

            if ($product !== null) {
                $draft = array_merge($draft, $this->productSnapshot($product));
            }
        }

        $this->save($conversationId, $draft);

        return $this->present($draft);
    }

    public function markCreated(int $conversationId, string $orderNumber): void
    {
        $draft = $this->draft($conversationId);
        $draft['status'] = 'created';
        $draft['created_order_number'] = $orderNumber;

        $this->save($conversationId, $draft);
    }

    /**
     * @return array<string, mixed>
     */
    private function draft(int $conversationId): array
    {
        $memory = AgentMemory::query()->where('wa_conversation_id', $conversationId)->first();
        $draft = $memory?->facts['order_draft'] ?? [];

        return is_array($draft) ? $draft : [];
    }

    /**
     * @param  array<string, mixed>  $draft
     */
    private function save(int $conversationId, array $draft): void
    {
        $memory = AgentMemory::query()->firstOrCreate(
            ['wa_conversation_id' => $conversationId],
            ['facts' => [], 'version' => 1],
        );

        $facts = is_array($memory->facts) ? $memory->facts : [];
        $facts['order_draft'] = $draft;

        $memory->update([
            'facts' => $facts,
            'version' => (int) $memory->version + 1,
        ]);
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    private function resolveProduct(array $changes): ?Product
    {
        $identifier = $changes['product_id'] ?? $changes['product'] ?? $changes['product_slug'] ?? null;

        if (blank($identifier)) {
            return null;
        }

        $query = Product::query()->where('status', true)->where('is_visible', true);

        $identifier = (string) $identifier;

        if (ctype_digit($identifier)) {
            return (clone $query)->where('id', (int) $identifier)->first();
        }

        return (clone $query)
            ->where(function ($inner) use ($identifier) {
                $inner->where('slug', $identifier)
                    ->orWhere('name', 'like', '%'.$identifier.'%');
            })
            ->first();
    }

    /**
     * @return array<string, mixed>
     */
    private function productSnapshot(Product $product): array
    {
        $variant = $product->variants()
            ->where('is_active', true)
            ->orderByDesc('is_default')
            ->first();

        $supplierVariant = null;

        if ($variant !== null) {
            $supplierVariant = $variant->supplierVariants()
                ->where('is_active', true)
                ->orderByDesc('is_default')
                ->get()
                ->sortByDesc(fn (SupplierVariant $supplier) => $supplier->availableStock())
                ->first();
        }

        return [
            'product_id' => $product->id,
            'product_name' => $product->name,
            'product_slug' => $product->slug,
            'variant_id' => $variant?->id,
            'variant_sku' => $variant?->sku,
            'supplier_id' => $supplierVariant?->supplier_id,
            'supplier_variant_id' => $supplierVariant?->id,
            'unit_price' => $variant !== null ? round((float) $variant->sale_price, 2) : 0.0,
            'unit_cost' => $variant !== null
                ? round((float) ($supplierVariant?->cost_price ?? $variant->cost_price), 2)
                : 0.0,
            'image_url' => $product->coverImage(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function agencySnapshot(ShalomAgency $agency): array
    {
        return [
            'id' => $agency->id,
            'code' => $agency->code,
            'name' => $agency->displayName(),
            'address' => $agency->address,
            'district' => $agency->district,
            'province' => $agency->province,
            'department' => $agency->department,
            'modality' => $agency->modality,
        ];
    }

    /**
     * @param  array<string, mixed>  $draft
     * @return array<string, mixed>
     */
    private function present(array $draft): array
    {
        $quantity = max((int) ($draft['quantity'] ?? 1), 1);

        if (filled($draft['variant_id'] ?? null)) {
            $variant = ProductVariant::query()->find((int) $draft['variant_id']);

            if ($variant !== null) {
                $draft['unit_price'] = round($variant->unitPriceForQuantity($quantity), 2);
            }
        }

        $unitPrice = (float) ($draft['unit_price'] ?? 0);
        $total = round($unitPrice * $quantity, 2);

        $missing = [];

        if (blank($draft['product_id'] ?? null)) {
            $missing[] = 'product';
        }

        if (blank($draft['agency_id'] ?? null)) {
            $missing[] = 'agency';
        }

        if (blank($draft['dni'] ?? null)) {
            $missing[] = 'dni';
        }

        if (blank($draft['customer_name'] ?? null)) {
            $missing[] = 'customer_name';
        }

        return [
            ...$draft,
            'quantity' => $quantity,
            'total' => $total,
            'total_formatted' => 'S/ '.number_format($total, 2, '.', ','),
            'missing' => $missing,
            'ready' => $missing === [],
            'status' => $draft['status'] ?? 'collecting',
        ];
    }
}
