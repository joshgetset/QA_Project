<?php

namespace App\Http\Controllers;

use App\Models\QualityFormDownloadRequest;
use Illuminate\Http\Request;
use Illuminate\View\View;

class QualityFormRequestController extends Controller
{
    public function index(Request $request): View
    {
        $canManage = $request->user()->canManageQualityForms();
        $baseQuery = QualityFormDownloadRequest::with(['requester', 'reviewer', 'document'])
            ->when(! $canManage, fn ($query) => $query->where('user_id', $request->user()->id));

        $requestCounts = (clone $baseQuery)->selectRaw('status, COUNT(*) AS total')
            ->groupBy('status')->pluck('total', 'status');

        $pendingRequests = (clone $baseQuery)
            ->whereIn('status', ['pending', 'declined'])
            ->latest()
            ->paginate(10, ['*'], 'pending_page');
        $approvedRequests = (clone $baseQuery)
            ->where('status', 'approved')
            ->latest()
            ->paginate(10, ['*'], 'approved_page');

        return view('personal.quality-forms-requests', [
            'pendingRequests' => $pendingRequests,
            'approvedRequests' => $approvedRequests,
            'downloadStatuses' => QualityFormDownloadRequest::STATUSES,
            'requestCounts' => $requestCounts,
            'canManage' => $canManage,
        ]);
    }
}
