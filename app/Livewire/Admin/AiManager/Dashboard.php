<?php

namespace App\Livewire\Admin\AiManager;

use App\Modules\AiManager\Services\AiMetricsService;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('admin.layouts.app')]
class Dashboard extends Component
{
    public function render(AiMetricsService $metrics)
    {
        return view('livewire.admin.ai.dashboard', [
            'overview' => $metrics->overview(),
            'campaign' => $metrics->campaign(),
        ]);
    }
}
