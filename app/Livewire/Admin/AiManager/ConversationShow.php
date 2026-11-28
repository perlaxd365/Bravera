<?php

namespace App\Livewire\Admin\AiManager;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Modules\AiManager\Models\WaConversation;
use App\Modules\AiManager\Models\WaMessage;
use App\Modules\AiManager\Services\AgentOrderService;
use App\Modules\AiManager\Services\OrderDraftService;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('admin.layouts.app')]
class ConversationShow extends Component
{
    public WaConversation $conversation;

    public function mount(WaConversation $conversation): void
    {
        $this->conversation = $conversation->load('contact');
    }

    public function takeControl(): void
    {
        $this->conversation->update([
            'status' => 'handoff',
            'handoff_at' => now(),
        ]);
    }

    public function reactivateBot(): void
    {
        $this->conversation->update([
            'status' => 'open',
            'handoff_at' => null,
        ]);
    }

    public function togglePersonal(): void
    {
        $contact = $this->conversation->contact;

        if ($contact !== null) {
            $contact->update(['is_personal' => ! $contact->is_personal]);
        }
    }

    public function approvePayment(AgentOrderService $orders): void
    {
        $order = $this->order();

        if ($order !== null) {
            $orders->approvePayment($order);
            $this->dispatch('notify', [
                'type' => 'success',
                'message' => 'Pago del pedido '.$order->order_number.' aprobado.',
            ]);
        }
    }

    public function render(OrderDraftService $drafts)
    {
        $messages = WaMessage::query()
            ->where('wa_conversation_id', $this->conversation->id)
            ->latest('id')
            ->limit(60)
            ->get()
            ->reverse();

        return view('livewire.admin.ai.conversation-show', [
            'messages' => $messages,
            'order' => $this->order(),
            'draft' => $drafts->get($this->conversation->id),
        ]);
    }

    private function order(): ?Order
    {
        $phone = $this->conversation->contact?->wa_id;

        if (! $phone) {
            return null;
        }

        $lastNine = substr($phone, -9);

        return Order::query()
            ->where(function ($query) use ($phone, $lastNine) {
                $query->where('customer_snapshot->phone', $phone);

                if (strlen($lastNine) === 9) {
                    $query->orWhere('customer_snapshot->phone', 'like', '%'.$lastNine.'%');
                }
            })
            ->whereNotIn('status', [OrderStatus::CANCELLED->value, OrderStatus::REFUNDED->value])
            ->latest('id')
            ->first();
    }
}
