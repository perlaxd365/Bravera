<?php

namespace App\Livewire\Admin\AiManager;

use App\Modules\AiManager\Models\WaConversation;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Livewire\WithPagination;

#[Layout('admin.layouts.app')]
class Conversations extends Component
{
    use WithPagination;

    public string $status = 'all';

    public string $search = '';

    public function updatingSearch(): void
    {
        $this->resetPage();
    }

    public function updatingStatus(): void
    {
        $this->resetPage();
    }

    public function render()
    {
        $query = WaConversation::query()
            ->with('contact')
            ->latest('last_message_at');

        if ($this->status !== 'all') {
            $query->where('status', $this->status);
        }

        if (trim($this->search) !== '') {
            $term = '%'.trim($this->search).'%';

            $query->whereHas('contact', function ($inner) use ($term) {
                $inner->where('name', 'like', $term)
                    ->orWhere('wa_id', 'like', $term);
            });
        }

        return view('livewire.admin.ai.conversations', [
            'conversations' => $query->paginate(20),
        ]);
    }
}
