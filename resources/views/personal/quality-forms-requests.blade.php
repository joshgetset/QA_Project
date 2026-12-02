@extends('layouts/contentNavbarLayout')

@section('title', 'Download Requests')

@section('page-style')
    @vite('resources/assets/css/custom/dashboard.css')
@endsection

@section('content')
    <div class="qams-detail-header flex-wrap mb-4">
        <div>
            <h4 class="qams-ces-section-title mb-1">Quality Form Download Requests</h4>
            <p class="text-body-secondary mb-0">{{ $canManage ? 'Review pending download requests and see approved downloads.' : 'Track your pending requests and approved downloads.' }}</p>
        </div>
        <a class="btn btn-outline-primary" href="{{ route('quality-forms') }}">
            <i class="icon-base ri ri-arrow-left-line me-1" aria-hidden="true"></i>Quality Forms List
        </a>
    </div>

    @if (session('status'))
        <div class="alert alert-success" role="status" data-dismiss-banner>{{ session('status') }}</div>
    @endif

    <section class="card mb-4 qams-quality-form-requests">
        <div class="card-header d-flex align-items-center justify-content-between gap-2">
            <div><h5 class="card-title mb-0">Needs Approval</h5></div>
            <span class="badge bg-label-warning">{{ number_format($pendingRequests->total()) }}</span>
        </div>
        <div class="table-responsive">
            <table class="table align-middle mb-0">
                <thead><tr>
                    <th scope="col">File</th>
                    @if ($canManage)<th scope="col">Requested by</th>@endif
                    <th scope="col">Reason</th>
                    <th scope="col">Status</th>
                    <th scope="col">Requested</th>
                </tr></thead>
                <tbody>
                    @forelse ($pendingRequests as $downloadRequest)
                        <tr>
                            <th scope="row">{{ $downloadRequest->document?->display_filename ?? 'Form unavailable' }}</th>
                            @if ($canManage)<td>{{ $downloadRequest->requester?->name ?? 'Unknown' }}</td>@endif
                            <td class="text-break" style="min-width: 14rem">{{ $downloadRequest->reason }}</td>
                            <td>
                                @if ($canManage && $downloadRequest->status === 'pending')
                                    <form method="POST" action="{{ route('quality-forms.download-requests.status', $downloadRequest) }}">
                                        @csrf
                                        @method('PATCH')
                                        <select class="form-select form-select-sm" name="status" aria-label="Download approval status" onchange="this.form.requestSubmit()">
                                            <option value="pending" selected disabled>Pending DIO approval</option>
                                            <option value="approved">Approve</option>
                                            <option value="declined">Decline</option>
                                        </select>
                                    </form>
                                @else
                                    <span @class(['badge rounded-pill', 'bg-label-warning' => $downloadRequest->status === 'pending', 'bg-label-danger' => $downloadRequest->status === 'declined'])>{{ $downloadStatuses[$downloadRequest->status] ?? $downloadRequest->status }}</span>
                                @endif
                            </td>
                            <td class="text-nowrap">{{ $downloadRequest->created_at->format('M j, Y') }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="{{ $canManage ? 5 : 4 }}" class="text-body-secondary">No download requests need approval.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if ($pendingRequests->hasPages())<div class="card-footer pb-0">{{ $pendingRequests->links('pagination::bootstrap-5') }}</div>@endif
    </section>

    <section class="card qams-quality-form-requests">
        <div class="card-header d-flex align-items-center justify-content-between gap-2">
            <div><h5 class="card-title mb-0">Approved Download List</h5></div>
            <span class="badge bg-label-success">{{ number_format($approvedRequests->total()) }}</span>
        </div>
        <div class="table-responsive">
            <table class="table align-middle mb-0">
                <thead><tr>
                    <th scope="col">File</th>
                    @if ($canManage)<th scope="col">Requested by</th>@endif
                    <th scope="col">Reason</th>
                    <th scope="col">Approved by</th>
                    <th scope="col">Requested</th>
                    <th scope="col">Approved</th>
                </tr></thead>
                <tbody>
                    @forelse ($approvedRequests as $downloadRequest)
                        <tr>
                            <th scope="row">{{ $downloadRequest->document?->display_filename ?? 'Form unavailable' }}</th>
                            @if ($canManage)<td>{{ $downloadRequest->requester?->name ?? 'Unknown' }}</td>@endif
                            <td class="text-break" style="min-width: 14rem">{{ $downloadRequest->reason }}</td>
                            <td>{{ $downloadRequest->reviewer?->name ?? '—' }}</td>
                            <td class="text-nowrap">{{ $downloadRequest->created_at->format('M j, Y') }}</td>
                            <td class="text-nowrap">{{ $downloadRequest->reviewed_at?->format('M j, Y') ?? '—' }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="{{ $canManage ? 6 : 5 }}" class="text-body-secondary">No approved downloads yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if ($approvedRequests->hasPages())<div class="card-footer pb-0">{{ $approvedRequests->links('pagination::bootstrap-5') }}</div>@endif
    </section>
@endsection
