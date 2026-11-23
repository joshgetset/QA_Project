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
        <h4 class="qams-ces-section-title mb-0">Quality Forms</h4>
        <a class="btn btn-outline-primary" href="{{ route('dashboard-analytics') }}">
            <i class="icon-base ri ri-arrow-left-line me-1" aria-hidden="true"></i>
            Systems Overview
        </a>
    </div>
    @if ($canImport)
        @if (session('quality_forms_deleted'))
            <div class="alert alert-success" role="status">{{ session('quality_forms_deleted') }}</div>
        @endif
        @if ($summary = session('quality_forms_import'))
            <div @class(['alert', 'alert-warning' => $summary['failed'] || $summary['skipped'], 'alert-success' => ! $summary['failed'] && ! $summary['skipped']]) role="status">
                {{ number_format($summary['imported']) }} imported,
                {{ number_format($summary['duplicates']) }} duplicates,
                {{ number_format($summary['skipped']) }} skipped,
                {{ number_format($summary['failed']) }} failed.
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
                                    <input id="quality-forms-files" name="files[]" type="file" accept=".doc,.docx,.zip" multiple data-upload-limit="{{ $uploadLimit }}"
                                        @class(['form-control', 'is-invalid' => $errors->hasAny(['files', 'files.*'])]) aria-describedby="quality-forms-files-help" required>
                                    @if ($errors->hasAny(['files', 'files.*']))
                                        <div class="invalid-feedback">{{ $errors->first('files') ?: $errors->first('files.*') }}</div>
                                    @endif
                                    <div id="quality-forms-files-help" class="form-text">
                                        Select up to 20 Word files (.docx or .doc), or one ZIP archive. The file limit is {{ number_format($uploadLimit / 1048576, 1) }} MB.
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
        @else
            <div class="alert alert-warning">Import requires the PHP ZIP extension.</div>
        @endif

        <section class="mb-12" aria-label="Filter quality forms">
            <form method="GET" action="{{ route('quality-forms') }}" class="row g-3 align-items-end">
                <div class="col-12 col-md-6 col-xl-3">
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
                <noscript class="col-auto"><button class="btn btn-outline-primary" type="submit">Filter</button></noscript>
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

        <div class="card">
            <h5 class="card-header">Imported Forms</h5>
            @if ($documents->isEmpty())
                <p class="card-body pt-0 mb-0 text-body-secondary">No quality forms have been imported yet.</p>
            @else
                <div>
                    <table class="table align-middle mb-0" aria-label="Imported quality forms">
                        <thead>
                            <tr>
                                <th scope="col">File</th>
                                <th scope="col">Office</th>
                                <th scope="col">Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($documents as $document)
                                <tr>
                                    <th scope="row" class="text-break">{{ $document->filename }}</th>
                                    <td class="text-break">{{ $offices[$document->office_code] ?? 'Unassigned' }}</td>
                                    <td>
                                        <div class="dropdown">
                                            <button type="button" class="btn btn-sm btn-icon dropdown-toggle hide-arrow shadow-none"
                                                data-bs-toggle="dropdown" aria-expanded="false" aria-label="Form actions" title="Form actions">
                                                <i class="icon-base ri ri-more-2-line icon-18px" aria-hidden="true"></i>
                                            </button>
                                            <div class="dropdown-menu dropdown-menu-end">
                                            @if (strtolower(pathinfo($document->filename, PATHINFO_EXTENSION)) === 'docx')
                                                <button type="button" class="dropdown-item"
                                                    aria-controls="quality-form-list-preview" aria-haspopup="dialog" data-form-preview
                                                    data-preview-font-url="{{ route('quality-forms.preview.font', $document) }}"
                                                    data-preview-url="{{ route('quality-forms.preview', $document) }}" data-preview-name="{{ $document->filename }}">
                                                    <i class="icon-base ri ri-eye-line me-1" aria-hidden="true"></i>Preview Edit
                                                </button>
                                                <button type="button" class="dropdown-item"
                                                    data-word-edit-url="{{ route('quality-forms.edit-file', $document) }}"
                                                    data-word-edit-name="{{ $document->filename }}">
                                                    <i class="icon-base ri ri-edit-line me-1" aria-hidden="true"></i>Edit File
                                                </button>
                                                <a href="{{ route('quality-forms.download', $document) }}" class="dropdown-item">
                                                    <i class="icon-base ri ri-download-2-line me-1" aria-hidden="true"></i>Download Updated Copy
                                                </a>
                                            @endif
                                            <form method="POST" action="{{ route('quality-forms.destroy', ['document' => $document, 'office' => $office]) }}"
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
                            @endforeach
                        </tbody>
                    </table>
                </div>
                @if ($documents->hasPages())
                    <div class="card-footer pb-0">{{ $documents->links('pagination::bootstrap-5') }}</div>
                @endif
            @endif
        </div>
        <div class="modal fade" id="quality-form-list-preview" tabindex="-1" aria-labelledby="quality-form-list-preview-title" aria-hidden="true">
            <div class="modal-dialog modal-xl modal-dialog-scrollable modal-fullscreen-sm-down">
                <div class="modal-content">
                    <div class="modal-header">
                        <div>
                            <h5 class="modal-title" id="quality-form-list-preview-title">Form Preview</h5>
                            <p class="small text-body-secondary text-break mt-1 mb-0" data-preview-name></p>
                        </div>
                        <button class="btn-close" type="button" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body" data-preview-content aria-live="polite"></div>
                    <div class="modal-footer">
                        <button class="btn btn-sm btn-outline-primary" type="button" data-preview-pdf hidden>
                            <i class="icon-base ri ri-file-pdf-line me-1" aria-hidden="true"></i>Save as PDF
                        </button>
                        <button class="btn btn-sm btn-outline-secondary" type="button" data-bs-dismiss="modal">Close</button>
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
