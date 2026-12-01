@extends('layouts/contentNavbarLayout')

@section('title', 'Quality Forms Header & Footer Settings')

@section('page-style')
    @vite('resources/assets/css/custom/dashboard.css')
@endsection

@section('page-script')
    @vite('resources/assets/js/quality-form-editor.js')
@endsection

@section('content')
    <div class="qams-detail-header qams-qf-template-header">
        <div>
            <h4 class="qams-ces-section-title mb-1">Header &amp; Footer Settings</h4>
            <p class="text-body-secondary mb-0">Customize and preview headers and footers for your quality forms.</p>
        </div>
        <a href="{{ route('quality-forms') }}" class="btn btn-outline-primary">
            <i class="icon-base ri ri-arrow-left-line me-1" aria-hidden="true"></i>Quality Forms
        </a>
    </div>
    @if (session('quality_forms_template'))
        <div class="alert alert-success" role="status" data-dismiss-banner>{{ session('quality_forms_template') }}</div>
    @endif
    <p id="quality-form-editor-status" class="mb-3 text-body-secondary" role="status" hidden></p>
    <div class="card qams-qf-template-workspace">
        <div class="card-body">
            <div class="qams-qf-template-toolbar">
                <div class="qams-qf-template-controls">
                    <fieldset class="qams-qf-template-scope mb-0">
                        <legend class="form-label qams-ces-filter-label">Editing scope</legend>
                        <div class="d-flex flex-wrap gap-2">
                            <a class="btn {{ $mode === 'all' ? 'btn-primary' : 'btn-outline-primary' }}" href="{{ route('quality-forms.template') }}" data-quality-form-scope="all" aria-pressed="{{ $mode === 'all' ? 'true' : 'false' }}">Edit All</a>
                            <a class="btn {{ $mode === 'file' ? 'btn-primary' : 'btn-outline-primary' }}" href="{{ route('quality-forms.template', ['mode' => 'file']) }}" data-quality-form-scope="file" aria-pressed="{{ $mode === 'file' ? 'true' : 'false' }}">Edit File</a>
                        </div>
                    </fieldset>
                    <form id="quality-form-file-picker" method="GET" action="{{ route('quality-forms.template') }}" class="qams-qf-template-picker">
                        <input type="hidden" name="mode" value="file">
                        <label for="quality-form-preview-document" class="form-label qams-ces-filter-label">Word form</label>
                        <select id="quality-form-preview-document" name="document" class="form-select qams-ces-filter-select" required
                            @disabled($mode !== 'file' || $documents->isEmpty())>
                            <option value="">Select a form</option>
                            @foreach ($documents as $document)
                                <option value="{{ $document->id }}" @selected($selected?->id === $document->id)>{{ $document->filename }}</option>
                            @endforeach
                        </select>
                        <noscript><button class="btn btn-outline-primary mt-2" type="submit">Open form</button></noscript>
                        <p class="form-text mb-0" id="quality-form-select-help">
                            {{ $documents->isEmpty() ? 'Import a DOCX form to edit its header and footer.' : ($mode === 'all' ? 'Choose Edit File to enable this selector.' : 'Select a form to preview and edit its header and footer.') }}
                        </p>
                    </form>
                </div>
                @if ($mode === 'all')
                    <p class="qams-qf-template-note text-body-secondary mb-0">
                        @if ($documents->isEmpty())
                            No QF document is available as a preview source. Your shared settings can still be saved and used for future DOCX forms.
                        @else
                            The supplied standard QF supplies the header and footer preview. Saving Edit All applies your settings across current and future forms.
                        @endif
                    </p>
                @endif
            </div>
            <div id="quality-form-settings-slot">
                @if ($mode === 'all' || $selected)
                    @include('personal.partials.quality-form-settings-editor', ['mode' => $selected ? 'file' : 'all'])
                @endif
            </div>
        </div>
    </div>
    @include('personal.partials.quality-form-preview-modal', ['previewTitle' => 'Preview'])
@endsection
