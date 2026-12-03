@extends('layouts/contentNavbarLayout')

@section('title', 'Download Requests')

@section('page-style')
    @vite('resources/assets/css/custom/dashboard.css')
@endsection

@section('page-script')
    @vite('resources/assets/js/ajax-table-pagination.js')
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

    <section id="quality-forms-metrics" class="row g-3 mb-4" aria-label="Download request totals">
        @foreach ([
            'pending' => ['warning', 'ri-time-line'],
            'approved' => ['success', 'ri-checkbox-circle-line'],
            'declined' => ['danger', 'ri-close-circle-line'],
        ] as $status => [$tone, $icon])
            <div class="col-12 col-sm-4">
                <article class="card qams-quality-metric-card h-100">
                    <div class="card-body d-flex align-items-center justify-content-between gap-3">
                        <div>
                            <span class="qams-metric-label">{{ $downloadStatuses[$status] }}</span>
                            <strong class="qams-metric-value">{{ number_format($requestCounts->get($status, 0)) }}</strong>
                        </div>
                        <span class="avatar avatar-md rounded bg-label-{{ $tone }} flex-shrink-0 qams-quality-metric-icon" aria-hidden="true">
                            <i class="icon-base ri {{ $icon }}"></i>
                        </span>
                    </div>
                </article>
            </div>
        @endforeach
    </section>

    @if (session('status'))
        <div class="alert alert-success" role="status" data-dismiss-banner>{{ session('status') }}</div>
    @endif

    <section id="quality-form-pending-requests" class="card mb-4 qams-quality-form-requests" data-ajax-table-pagination>
        <div class="card-header d-flex align-items-center gap-3">
            <span class="avatar avatar-sm rounded bg-label-warning d-inline-flex align-items-center justify-content-center" aria-hidden="true"><i class="icon-base ri ri-inbox-archive-line"></i></span>
            <h5 class="card-title mb-0">Pending and Declined Requests</h5>
        </div>
        @if ($pendingRequests->total() === 0)
            <div class="card-body pt-0 text-body-secondary">No pending or declined requests.</div>
        @else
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
                    @foreach ($pendingRequests as $downloadRequest)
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
                    @endforeach
                </tbody>
            </table>
        </div>
        @if ($pendingRequests->hasPages())<div class="card-footer pb-0">{{ $pendingRequests->links('pagination::bootstrap-5') }}</div>@endif
        @endif
    </section>

    <section id="quality-form-approved-requests" class="card qams-quality-form-requests" data-ajax-table-pagination>
        <div class="card-header d-flex align-items-center gap-3">
            <span class="avatar avatar-sm rounded bg-label-success d-inline-flex align-items-center justify-content-center" aria-hidden="true"><i class="icon-base ri ri-download-2-line"></i></span>
            <h5 class="card-title mb-0">Approved Downloads</h5>
        </div>
        @if ($approvedRequests->total() === 0)
            <div class="card-body pt-0">
                <div class="rounded bg-label-secondary p-3">
                    <p class="fw-semibold text-heading mb-1">No approved downloads yet</p>
                    <p class="text-body-secondary mb-0">Forms appear here once the Document Information Officer approves the request.</p>
                </div>
            </div>
        @else
        <div class="table-responsive">
            <table class="table align-middle mb-0">
                <thead><tr>
                    <th scope="col">File</th>
                    @if ($canManage)<th scope="col">Requested by</th>@endif
                    <th scope="col">Reason</th>
                    <th scope="col">Approved by</th>
                    <th scope="col">Requested</th>
                    <th scope="col">Approved</th>
                    @unless ($canManage)<th scope="col">Download</th>@endunless
                </tr></thead>
                <tbody>
                    @foreach ($approvedRequests as $downloadRequest)
                        <tr>
                            <th scope="row">{{ $downloadRequest->document?->display_filename ?? 'Form unavailable' }}</th>
                            @if ($canManage)<td>{{ $downloadRequest->requester?->name ?? 'Unknown' }}</td>@endif
                            <td class="text-break" style="min-width: 14rem">{{ $downloadRequest->reason }}</td>
                            <td>{{ $downloadRequest->reviewer?->name ?? '—' }}</td>
                            <td class="text-nowrap">{{ $downloadRequest->created_at->format('M j, Y') }}</td>
                            <td class="text-nowrap">{{ $downloadRequest->reviewed_at?->format('M j, Y') ?? '—' }}</td>
                            @unless ($canManage)
                                <td>
                                    @if ($downloadRequest->document)
                                        @php($downloadRoute = strtolower(pathinfo($downloadRequest->document->filename, PATHINFO_EXTENSION)) === 'pdf' ? 'quality-forms.download-word' : 'quality-forms.download')
                                        <a class="btn btn-sm btn-outline-primary" href="{{ route($downloadRoute, $downloadRequest->document) }}"
                                            aria-label="Download {{ $downloadRequest->document->display_filename }}">Download</a>
                                    @endif
                                </td>
                            @endunless
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        @if ($approvedRequests->hasPages())<div class="card-footer pb-0">{{ $approvedRequests->links('pagination::bootstrap-5') }}</div>@endif
        @endif
    </section>
@endsection
