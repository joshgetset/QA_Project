@extends('layouts/contentNavbarLayout')

@section('title', 'Quality Forms')

@section('page-style')
    @vite('resources/assets/css/custom/dashboard.css')
@endsection

@section('page-script')
    @vite('resources/assets/js/quality-form-editor.js')
@endsection

@section('content')
    <div class="qams-detail-header flex-wrap">
        <div>
            <h4 class="qams-ces-section-title mb-1">Quality Forms</h4>
            <p class="text-body-secondary mb-0">Find, preview, and manage quality forms by office.</p>
        </div>
        <a class="btn btn-outline-primary" href="{{ route('dashboard-analytics') }}">
            <i class="icon-base ri ri-arrow-left-line me-1" aria-hidden="true"></i>
            Systems Overview
        </a>
    </div>
    @if ($canImport)
        @if (session('quality_forms_drive_status'))
            <div class="alert alert-success" role="status" data-dismiss-banner>{{ session('quality_forms_drive_status') }}</div>
        @endif
        @error('document_status')
            <div class="alert alert-danger" role="alert" data-dismiss-banner>{{ $message }}</div>
        @enderror
        @if (session('quality_forms_deleted'))
            <div class="alert alert-success" role="status" data-dismiss-banner>{{ session('quality_forms_deleted') }}</div>
        @endif
        @if ($zipAvailable)
            <div class="modal fade" id="quality-forms-import" tabindex="-1" aria-labelledby="quality-forms-import-title" aria-hidden="true"
                @if ($errors->hasAny(['office_code', 'files', 'files.*'])) data-reopen @endif>
                <div class="modal-dialog modal-xl quality-forms-import-dialog">
                    <form id="quality-forms-import-form" class="modal-content" method="POST" action="{{ route('quality-forms.import') }}" enctype="multipart/form-data">
                        @csrf
                        <div class="modal-header">
                            <h5 class="modal-title" id="quality-forms-import-title">Import Forms</h5>
                            <button class="btn-close" type="button" data-bs-dismiss="modal" aria-label="Close"></button>
                        </div>
                        <div class="modal-body">
                                    <div class="mb-3">
                                        <label for="quality-forms-import-office" class="form-label">Owning office</label>
                                        <select id="quality-forms-import-office" name="office_code" @class(['form-select', 'is-invalid' => $errors->has('office_code')]) required>
                                            <option value="">Select an office</option>
                                            @foreach ($offices as $code => $name)
                                                <option value="{{ $code }}" @selected((string) $code === old('office_code', $office))>{{ $name }}</option>
                                            @endforeach
                                        </select>
                                        @error('office_code')
                                            <div class="invalid-feedback">{{ $message }}</div>
                                        @enderror
                                    </div>
                                    <label for="quality-forms-files" class="form-label">Word files or ZIP archive</label>
                                    <input id="quality-forms-files" name="files[]" type="file" accept=".doc,.docx,.pdf,.zip" multiple
                                        data-upload-limit="{{ $uploadLimit }}" data-max-files="{{ \App\Services\QualityFormImport::MAX_SELECTED_FILES }}"
                                        data-batch-size="{{ $uploadBatchSize }}"
                                        @class(['form-control', 'is-invalid' => $errors->hasAny(['files', 'files.*'])]) aria-describedby="quality-forms-files-help" required>
                                    @if ($errors->hasAny(['files', 'files.*']))
                                        <div class="invalid-feedback">{{ $errors->first('files') ?: $errors->first('files.*') }}</div>
                                    @endif
                                    <div id="quality-forms-files-help" class="form-text">
                                        Select up to {{ \App\Services\QualityFormImport::MAX_SELECTED_FILES }} Word or PDF files, or one ZIP archive. Files upload in server-safe batches. The file limit is {{ number_format($uploadLimit / 1048576, 1) }} MB per file.
                                        Use a ZIP to keep subfolder names.
                                    </div>
                                    <p class="text-danger small mt-2 mb-0" role="status" data-import-error></p>
                        </div>
                    </form>
                    <section class="modal quality-forms-import-review" id="quality-forms-import-review" aria-labelledby="quality-forms-import-review-title">
                        <div class="modal-dialog">
                            <div class="modal-content">
                                <div class="modal-header">
                                    <h5 class="modal-title" id="quality-forms-import-review-title">Selected Files <span class="text-body-secondary" data-import-count></span></h5>
                                </div>
                                <div class="modal-body quality-forms-import-review-body">
                                    <p class="text-body-secondary mb-0" data-import-empty>No files selected.</p>
                                    <ul class="list-group" data-import-files aria-label="Selected files"></ul>
                                </div>
                                <div class="modal-footer">
                                    <button class="btn btn-primary" type="submit" form="quality-forms-import-form" data-import-submit disabled>Import Forms</button>
                                </div>
                            </div>
                        </div>
                    </section>
                </div>
            </div>
            <div class="modal fade" id="quality-forms-import-progress" tabindex="-1" aria-labelledby="quality-forms-import-progress-title"
                aria-hidden="true" data-bs-backdrop="static" data-bs-keyboard="false">
                <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
                    <div class="modal-content">
                        <div class="modal-header">
                            <h5 class="modal-title" id="quality-forms-import-progress-title">Import progress</h5>
                        </div>
                        <div class="modal-body">
                            <div class="rounded border bg-body p-4 mb-4">
                                <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
                                    <p class="fw-semibold text-heading mb-0" data-progress-message role="status"></p>
                                    <span class="badge bg-label-primary fs-6" data-progress-percent hidden aria-hidden="true"></span>
                                </div>
                                <div class="progress" style="height: .75rem" role="progressbar" aria-label="Files processed" aria-valuemin="0" aria-valuemax="100">
                                    <div class="progress-bar progress-bar-striped progress-bar-animated w-100"></div>
                                </div>
                            </div>
                            <ul class="list-group" data-progress-files aria-label="File import status"></ul>
                        </div>
                    </div>
                </div>
            </div>
        @else
            <div class="alert alert-warning" role="alert" data-dismiss-banner>Import requires the PHP ZIP extension.</div>
        @endif

        @if ($canImport && $allDocumentCount > 0)
            <form id="quality-forms-delete-all-form" method="POST" action="{{ route('quality-forms.destroy-all') }}"
                data-confirm-quality-forms-delete-all data-quality-form-count="{{ $allDocumentCount }}">
                @csrf
                @method('DELETE')
            </form>
        @endif

        @php($filters = array_filter(compact('office', 'status', 'search'), fn ($value) => $value !== null && $value !== ''))
        <section id="quality-forms-metrics" class="row g-3 mb-4" aria-label="Quality Forms metrics">
            @foreach ([
                ['label' => 'Total Active QFs', 'value' => $formMetrics['total_active'], 'icon' => 'ri-file-list-3-line'],
                ['label' => 'Total Downloads', 'value' => $formMetrics['downloads'], 'icon' => 'ri-download-2-line'],
                ['label' => 'Newly Approved QFs', 'value' => $formMetrics['newly_approved'], 'icon' => 'ri-checkbox-circle-line'],
                ['label' => 'Revised QFs', 'value' => $formMetrics['revised'], 'icon' => 'ri-edit-line'],
                ['label' => 'Obsolete QFs', 'value' => $formMetrics['obsolete'], 'icon' => 'ri-archive-line'],
                ['label' => 'QFs Due for Review', 'value' => $formMetrics['due_for_review'], 'icon' => 'ri-calendar-check-line'],
            ] as $metric)
                <div class="col-12 col-sm-6 col-xl-2 qams-quality-metric-column">
                    <article class="card qams-quality-metric-card h-100">
                        <div class="card-body d-flex align-items-center justify-content-between gap-3">
                            <div class="min-w-0">
                                <span class="qams-metric-label">{{ $metric['label'] }}</span>
                                <strong class="qams-metric-value" @if ($metric['label'] === 'Total Downloads') data-quality-forms-download-count @endif>{{ $metric['value'] === null ? '—' : number_format($metric['value']) }}</strong>
                            </div>
                            <span class="avatar avatar-md rounded bg-label-primary flex-shrink-0 qams-quality-metric-icon" aria-hidden="true">
                                <i class="icon-base ri {{ $metric['icon'] }}"></i>
                            </span>
                        </div>
                    </article>
                </div>
            @endforeach
        </section>

        <p id="quality-forms-search-feedback" class="text-danger" role="status" hidden></p>
        <p id="quality-forms-word-download-feedback" class="text-body-secondary" role="status" hidden></p>
        <span id="quality-forms-preview-instructions" hidden>Press Enter or Space to open the preview.</span>
        <section class="card mb-4 qams-quality-forms-results" id="quality-forms-results" aria-label="Quality Forms" aria-live="polite">
                <form method="GET" action="{{ route('quality-forms') }}" class="qams-quality-forms-toolbar">
                    <div class="qams-quality-forms-search-field">
                        <label for="quality-forms-search" class="form-label qams-ces-filter-label">Search quality forms</label>
                        <div class="qams-quality-forms-search position-relative">
                            <i class="icon-base ri ri-search-line" aria-hidden="true"></i>
                            <input type="search" class="form-control" id="quality-forms-search" name="search"
                                value="{{ $search }}" placeholder="Filename or office">
                        </div>
                    </div>
                    <div class="qams-quality-forms-filter-field">
                        <label for="quality-forms-office-filter" class="form-label qams-ces-filter-label">Office</label>
                        <select class="form-select qams-ces-filter-select" id="quality-forms-office-filter" name="office">
                            <option value="">All offices</option>
                            @foreach ($offices as $code => $name)
                                <option value="{{ $code }}" @selected((string) $code === $office)>{{ $name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="qams-quality-forms-filter-field">
                        <label for="quality-forms-status-filter" class="form-label qams-ces-filter-label">Status</label>
                        <select class="form-select qams-ces-filter-select" id="quality-forms-status-filter" name="status">
                            <option value="">All statuses</option>
                            @foreach ($statuses as $value => $label)
                                <option value="{{ $value }}" @selected($value === $status)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                    @if ($zipAvailable)
                        <button type="button" class="btn btn-primary qams-quality-forms-import-button" data-bs-toggle="modal" data-bs-target="#quality-forms-import">
                            <i class="icon-base ri ri-upload-2-line me-1" aria-hidden="true"></i>Import Forms
                        </button>
                    @endif
                    <details class="qams-quality-forms-actions-disclosure">
                        <summary>More actions</summary>
                        <div class="qams-quality-forms-toolbar-actions">
                            @if ($canImport && $allDocumentCount > 0)
                                <button type="submit" form="quality-forms-delete-all-form" class="btn btn-outline-danger">
                                    <i class="icon-base ri ri-delete-bin-line me-1" aria-hidden="true"></i>Delete All Forms
                                </button>
                            @endif
                            <a class="btn btn-outline-primary" href="{{ route('quality-forms.template') }}">Header &amp; Footer Settings</a>
                        </div>
                    </details>
                </form>
                <div class="table-responsive">
                    <table class="table mb-0 align-middle" aria-label="Imported quality forms">
                        <thead>
                            <tr>
                                <th scope="col">File</th>
                                <th scope="col">Office</th>
                                <th scope="col">Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($documents as $document)
                                @php($extension = strtolower(pathinfo($document->filename, PATHINFO_EXTENSION)))
                                <tr tabindex="0" aria-controls="quality-form-list-preview" aria-haspopup="dialog"
                                    aria-describedby="quality-forms-preview-instructions" data-form-preview data-form-preview-row
                                    data-word-preview-url="{{ route('quality-forms.preview-word', $document) }}"
                                    data-preview-name="{{ $document->filename }}" data-preview-office="{{ $offices[$document->office_code] ?? 'Unassigned' }}"
                                    data-preview-type="{{ strtoupper($extension) }}" data-preview-size="{{ $document->size }}"
                                    data-preview-downloads="{{ $document->download_count }}"
                                    data-preview-imported="{{ $document->created_at?->format('M j, Y') ?? 'Unknown' }}"
                                    data-preview-status="{{ $document->status ? ($statuses[$document->status] ?? $document->status) : 'Active' }}">
                                    <th scope="row" class="text-break">
                                        {{ $document->filename }}
                                    </th>
                                    <td class="text-break">{{ $offices[$document->office_code] ?? 'Unassigned' }}</td>
                                    <td>
                                        <div class="dropdown">
                                            <button type="button" class="btn btn-sm btn-icon dropdown-toggle hide-arrow shadow-none"
                                                data-bs-toggle="dropdown" aria-expanded="false" aria-label="Form actions" title="Form actions">
                                                <i class="icon-base ri ri-more-2-line icon-18px" aria-hidden="true"></i>
                                            </button>
                                            <div class="dropdown-menu dropdown-menu-end">
                                            @if ($extension === 'docx')
                                                <a href="{{ route('quality-forms.download', $document) }}" class="dropdown-item" data-form-download>
                                                    <i class="icon-base ri ri-download-2-line me-1" aria-hidden="true"></i>Download Form
                                                </a>
                                            @elseif ($extension === 'pdf')
                                                <a href="{{ route('quality-forms.download-word', $document) }}" class="dropdown-item" data-form-download-word>
                                                    <i class="icon-base ri ri-download-2-line me-1" aria-hidden="true"></i>Download as Word
                                                </a>
                                            @endif
                                            <form method="POST" action="{{ route('quality-forms.destroy', ['document' => $document] + $filters) }}"
                                                data-confirm-quality-form-delete="{{ $document->filename }}">
                                                @csrf
                                                @method('DELETE')
                                                <button type="submit" class="dropdown-item text-danger">
                                                    <i class="icon-base ri ri-delete-bin-line me-1" aria-hidden="true"></i>Delete Form
                                                </button>
                                            </form>
                                            <form method="POST" action="{{ route('quality-forms.update-status', ['document' => $document] + $filters) }}">
                                                @csrf
                                                @method('PATCH')
                                                @foreach ($statuses as $value => $label)
                                                    @if ($value !== $document->status && $value !== 'cancelled')
                                                        <button type="submit" class="dropdown-item" name="document_status" value="{{ $value }}">Mark as {{ $label }}</button>
                                                    @endif
                                                @endforeach
                                                @if ($document->status !== null)
                                                    <button type="submit" class="dropdown-item" name="document_status" value="">Clear status</button>
                                                @endif
                                            </form>
                                            </div>
                                        </div>
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="3">{{ $filters ? 'No quality forms match your search or filters.' : 'No quality forms have been imported yet.' }}</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                @if ($documents->hasPages())
                    <div class="card-footer pb-0">{{ $documents->links('pagination::bootstrap-5') }}</div>
                @endif
        </section>
        <div class="modal fade" id="quality-form-list-preview" tabindex="-1" aria-labelledby="quality-form-list-preview-title" aria-hidden="true">
            <div class="modal-dialog modal-xl modal-fullscreen-sm-down modal-dialog-centered modal-dialog-scrollable">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title text-break" id="quality-form-list-preview-title" data-preview-name>File Preview</h5>
                        <button class="btn-close" type="button" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body p-0 overflow-hidden">
                        <div class="row g-0 h-100">
                            <div class="col-12 col-lg-8 order-2 qams-quality-file-preview" data-preview-content aria-live="polite">
                                <p class="p-4 mb-0 text-body-secondary">Choose a file to preview.</p>
                            </div>
                            <aside class="col-12 col-lg-4 order-1 qams-quality-file-metadata p-3" aria-label="File metadata">
                                    <h6 class="mb-4">File details</h6>
                                        <dl class="mb-0">
                                            <dt class="small text-body-secondary">File name</dt>
                                            <dd class="text-break mb-3" data-preview-meta="name">—</dd>
                                            <dt class="small text-body-secondary">Owning office</dt>
                                            <dd class="mb-3" data-preview-meta="office">—</dd>
                                            <dt class="small text-body-secondary">File type</dt>
                                            <dd class="mb-3" data-preview-meta="type">—</dd>
                                            <dt class="small text-body-secondary">File size</dt>
                                            <dd class="mb-3" data-preview-meta="size">—</dd>
                                            <dt class="small text-body-secondary">Imported</dt>
                                            <dd class="mb-3" data-preview-meta="imported">—</dd>
                                            <dt class="small text-body-secondary">Downloads</dt>
                                            <dd class="mb-3" data-preview-meta="downloads">0</dd>
                                            <dt class="small text-body-secondary">Status</dt>
                                            <dd class="mb-3" data-preview-meta="status">—</dd>
                                        </dl>
                            </aside>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        @if ($zipAvailable)
            @include('personal.partials.quality-form-preview-modal', ['previewTitle' => 'Preview selected file'])
        @endif
    @else
        <div class="card">
            <p class="card-body mb-0 text-body-secondary">Contact the Quality Office for access to the import library.</p>
        </div>
    @endif
@endsection
