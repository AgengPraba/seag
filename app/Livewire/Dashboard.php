<?php

namespace App\Livewire;

use App\Models\AccessAuditLog;
use App\Models\ExternalAccessRequest;
use Livewire\Component;

class Dashboard extends Component
{
    public function render()
    {
        $statusCounts = ExternalAccessRequest::query()
            ->selectRaw('status, count(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        $totalRequests = $statusCounts->sum();
        $approvedRequests = (int) ($statusCounts['approved'] ?? 0);
        $pendingRequests = (int) ($statusCounts['pending'] ?? 0);
        $revokedRequests = (int) ($statusCounts['revoked'] ?? 0);

        $recentAudits = AccessAuditLog::latest('created_at')->take(7)->get();
        $recentRequests = ExternalAccessRequest::latest('created_at')->take(5)->get();

        return view('livewire.dashboard', [
            'totalRequests' => $totalRequests,
            'approvedRequests' => $approvedRequests,
            'pendingRequests' => $pendingRequests,
            'revokedRequests' => $revokedRequests,
            'recentAudits' => $recentAudits,
            'recentRequests' => $recentRequests,
        ])->layout('components.layouts.app', ['title' => 'Dashboard']);
    }
}

