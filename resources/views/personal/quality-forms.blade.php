@extends('layouts/contentNavbarLayout')

@section('title', 'Quality Forms')

@section('page-style')
    @vite('resources/assets/css/custom/dashboard.css')
@endsection

@section('page-script')
    @vite(['resources/assets/js/quality-form-editor.js', 'resources/assets/js/quality-form-word-edit.js'])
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
        @if ($summary = session('quality_forms_import'))
            @php($hasImportWarnings = $summary['failed'] || $summary['skipped'] || ($summary['previews_failed'] ?? 0))
            <div @class(['alert', 'alert-warning' => $hasImportWarnings, 'alert-success' => ! $hasImportWarnings]) role="status" data-dismiss-banner>
                {{ number_format($summary['imported']) }} imported,
                {{ number_format($summary['duplicates']) }} duplicates,
                {{ number_format($summary['skipped']) }} skipped,
                {{ number_format($summary['failed']) }} failed.
                @if (($summary['previews_ready'] ?? 0) > 0)
                    {{ number_format($summary['previews_ready']) }} PDF previews ready.
                @endif
                @if (($summary['previews_queued'] ?? 0) > 0)
                    {{ number_format($summary['previews_queued']) }} PDF previews queued.
                @endif
                @if (($summary['previews_failed'] ?? 0) > 0)
                    {{ number_format($summary['previews_failed']) }} previews unavailable.
                @endif
            </div>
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
                                    <input id="quality-forms-files" name="files[]" type="file" accept=".doc,.docx,.pdf,.zip" multiple data-upload-limit="{{ $uploadLimit }}"
                                        @class(['form-control', 'is-invalid' => $errors->hasAny(['files', 'files.*'])]) aria-describedby="quality-forms-files-help" required>
                                    @if ($errors->hasAny(['files', 'files.*']))
                                        <div class="invalid-feedback">{{ $errors->first('files') ?: $errors->first('files.*') }}</div>
                                    @endif
                                    <div id="quality-forms-files-help" class="form-text">
                                        Select up to 20 Word or PDF files, or one ZIP archive. The file limit is {{ number_format($uploadLimit / 1048576, 1) }} MB.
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
                        <div class="modal-footer" hidden>
                            <button class="btn btn-primary" type="button" data-progress-done>Back to import</button>
                        </div>
                    </div>
                </div>
            </div>
        @else
            <div class="alert alert-warning" role="alert" data-dismiss-banner>Import requires the PHP ZIP extension.</div>
        @endif

        <section class="mb-12" aria-label="Filter quality forms">
            @php($filters = array_filter(compact('office', 'status', 'search'), fn ($value) => $value !== null && $value !== ''))
            <form method="GET" action="{{ route('quality-forms') }}" class="row g-3 align-items-end">
                <div class="col-12 col-md">
                    <label for="quality-forms-search" class="form-label qams-ces-filter-label">Search</label>
                    <div class="d-flex gap-2">
                        <div class="qams-quality-forms-search position-relative flex-grow-1">
                            <i class="icon-base ri ri-search-line" aria-hidden="true"></i>
                            <input type="search" class="form-control" id="quality-forms-search" name="search"
                                value="{{ $search }}" placeholder="Search by filename">
                        </div>
                        <noscript><button class="btn btn-outline-primary" type="submit">Search</button></noscript>
                    </div>
                </div>
                <div class="col-12 col-md-3 col-xl-2">
                    <label for="quality-forms-office-filter" class="form-label qams-ces-filter-label">
                        <i class="icon-base ri ri-building-2-line me-1" aria-hidden="true"></i>Office
                    </label>
                    <select class="form-select qams-ces-filter-select" id="quality-forms-office-filter" name="office">
                        <option value="">All offices</option>
                        @foreach ($offices as $code => $name)
                            <option value="{{ $code }}" @selected((string) $code === $office)>{{ $name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-12 col-md-3 col-xl-2">
                    <label for="quality-forms-status-filter" class="form-label qams-ces-filter-label">Status</label>
                    <select class="form-select qams-ces-filter-select" id="quality-forms-status-filter" name="status">
                        <option value="">All statuses</option>
                        @foreach ($statuses as $value => $label)
                            <option value="{{ $value }}" @selected($value === $status)>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-12 col-md-auto ms-md-auto d-flex flex-wrap gap-2">
                    <a class="btn btn-outline-primary" href="{{ route('quality-forms.template') }}">Header &amp; Footer Settings</a>
                    @if ($zipAvailable)
                        <button type="button" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#quality-forms-import">
                            <i class="icon-base ri ri-upload-2-line me-1" aria-hidden="true"></i>Import Forms
                        </button>
                    @endif
                </div>
            </form>
        </section>

        <p id="quality-forms-search-feedback" class="text-danger" role="status" hidden></p>
        <p id="quality-forms-word-download-feedback" class="text-body-secondary" role="status" hidden></p>
        <span id="quality-forms-preview-instructions" hidden>Press Enter or Space to open the preview.</span>
        <section class="card mb-4" id="quality-forms-results" aria-label="Quality Forms" aria-live="polite">
                <div>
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
                                @php($storage = app(\App\Services\QualityFormStorage::class))
                                @php($driveFileId = $storage->driveId($document->currentStoragePath()))
                                @php($brandedDriveFileId = $extension === 'docx' ? app(\App\Services\QualityFormBrandedDrivePreview::class)->driveId($document) : null)
                                @php($googlePreviewFileId = $extension === 'docx' ? $brandedDriveFileId : $driveFileId)
                                <tr tabindex="0" aria-controls="quality-form-list-preview" aria-haspopup="dialog"
                                    aria-describedby="quality-forms-preview-instructions" data-form-preview data-form-preview-row
                                    data-preview-url="{{ route('quality-forms.preview', $document) }}" @if ($googlePreviewFileId) data-google-preview-url="https://drive.google.com/file/d/{{ $googlePreviewFileId }}/preview" @endif @if ($driveFileId) data-original-google-url="https://drive.google.com/file/d/{{ $driveFileId }}/preview" @endif
                                    @if ($extension === 'docx') data-branded-google-status-url="{{ route('quality-forms.branded-drive-preview', $document) }}" @endif
                                    data-preview-name="{{ $document->filename }}" data-preview-office="{{ $offices[$document->office_code] ?? 'Unassigned' }}"
                                    data-preview-type="{{ strtoupper($extension) }}" data-preview-size="{{ $document->size }}"
                                    data-preview-imported="{{ $document->created_at?->format('M j, Y') ?? 'Unknown' }}"
                                    data-preview-status="{{ $document->status ? ($statuses[$document->status] ?? $document->status) : 'Active' }}"
                                    data-preview-source-folder="{{ $document->source_folder ?: 'Root import' }}">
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
                                                <button type="button" class="dropdown-item"
                                                    aria-controls="quality-form-list-preview" aria-haspopup="dialog" data-form-preview
                                                    data-preview-url="{{ route('quality-forms.preview', $document) }}" @if ($googlePreviewFileId) data-google-preview-url="https://drive.google.com/file/d/{{ $googlePreviewFileId }}/preview" @endif @if ($driveFileId) data-original-google-url="https://drive.google.com/file/d/{{ $driveFileId }}/preview" @endif
                                                    @if ($extension === 'docx') data-branded-google-status-url="{{ route('quality-forms.branded-drive-preview', $document) }}" @endif
                                                    data-preview-name="{{ $document->filename }}" data-preview-office="{{ $offices[$document->office_code] ?? 'Unassigned' }}"
                                                    data-preview-type="{{ strtoupper($extension) }}" data-preview-size="{{ $document->size }}"
                                                    data-preview-imported="{{ $document->created_at?->format('M j, Y') ?? 'Unknown' }}"
                                                    data-preview-status="{{ $document->status ? ($statuses[$document->status] ?? $document->status) : 'Active' }}"
                                                    data-preview-source-folder="{{ $document->source_folder ?: 'Root import' }}">
                                                    <i class="icon-base ri ri-eye-line me-1" aria-hidden="true"></i>File Preview
                                                </button>
                                                <button type="button" class="dropdown-item"
                                                    data-word-edit-url="{{ route('quality-forms.edit-file', $document) }}"
                                                    data-word-edit-name="{{ $document->filename }}">
                                                    <i class="icon-base ri ri-edit-line me-1" aria-hidden="true"></i>Edit File
                                                </button>
                                                <a href="{{ route('quality-forms.download', $document) }}" class="dropdown-item">
                                                    <i class="icon-base ri ri-download-2-line me-1" aria-hidden="true"></i>Download Updated Copy
                                                </a>
                                            @elseif ($extension === 'pdf')
                                                <a href="{{ route('quality-forms.download-word', $document) }}" class="dropdown-item" data-form-download-word>
                                                    <i class="icon-base ri ri-download-2-line me-1" aria-hidden="true"></i>Download as Word
                                                </a>
                                            @endif
                                            <form method="POST" action="{{ route('quality-forms.update-status', ['document' => $document] + $filters) }}">
                                                @csrf
                                                @method('PATCH')
                                                @foreach ($statuses as $value => $label)
                                                    @if ($value !== $document->status)
                                                        <button type="submit" class="dropdown-item" name="document_status" value="{{ $value }}">Mark as {{ $label }}</button>
                                                    @endif
                                                @endforeach
                                                @if ($document->status !== null)
                                                    <button type="submit" class="dropdown-item" name="document_status" value="">Clear status</button>
                                                @endif
                                            </form>
                                            <form method="POST" action="{{ route('quality-forms.destroy', ['document' => $document] + $filters) }}"
                                                data-confirm-quality-form-delete="{{ $document->filename }}">
                                                @csrf
                                                @method('DELETE')
                                                <button type="submit" class="dropdown-item text-danger">
                                                    <i class="icon-base ri ri-delete-bin-line me-1" aria-hidden="true"></i>Delete Form
                                                </button>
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
                            <div class="col-12 col-lg-8 qams-quality-file-preview" data-preview-content aria-live="polite">
                                <p class="p-4 mb-0 text-body-secondary">Choose a file to preview.</p>
                            </div>
                            <aside class="col-12 col-lg-4 border-start bg-body-tertiary qams-quality-file-metadata" aria-label="File metadata">
                                <div class="card border-0 shadow-none h-100 bg-transparent">
                                    <div class="card-header bg-transparent">
                                        <h6 class="mb-0">File details</h6>
                                    </div>
                                    <div class="card-body">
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
                                            <dt class="small text-body-secondary">Status</dt>
                                            <dd class="mb-3" data-preview-meta="status">—</dd>
                                            <dt class="small text-body-secondary">Source folder</dt>
                                            <dd class="text-break mb-0" data-preview-meta="source-folder">—</dd>
                                        </dl>
                                        <a class="btn btn-sm btn-outline-primary mt-3" data-preview-google-link target="_blank" rel="noopener" hidden>
                                            <i class="icon-base ri ri-external-link-line me-1" aria-hidden="true"></i>Open original in Google Drive
                                        </a>
                                    </div>
                                </div>
                            </aside>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        @if ($zipAvailable)
            @include('personal.partials.quality-form-preview-modal', ['previewTitle' => 'Preview selected file'])
            @include('personal.partials.quality-form-word-edit-modal')
        @endif
    @else
        <div class="card">
            <p class="card-body mb-0 text-body-secondary">Contact the Quality Office for access to the import library.</p>
        </div>
    @endif
@endsection
