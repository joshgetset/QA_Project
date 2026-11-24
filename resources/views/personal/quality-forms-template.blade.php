@extends('layouts/contentNavbarLayout')

@section('title', 'Quality Forms Header & Footer Settings')

@section('page-style')
    @vite('resources/assets/css/custom/dashboard.css')
@endsection

@section('page-script')
    @vite('resources/assets/js/quality-form-editor.js')
@endsection

@section('content')
    <div class="qams-detail-header flex-wrap">
        <div>
            <h4 class="qams-ces-section-title mb-1">Header &amp; Footer Settings</h4>
            <p class="text-body-secondary mb-0">Customize and preview headers and footers for your quality forms.</p>
        </div>
        <a href="{{ route('quality-forms') }}" class="btn btn-outline-primary">
            <i class="icon-base ri ri-arrow-left-line me-1" aria-hidden="true"></i>Quality Forms
        </a>
    </div>
    <fieldset class="mb-4">
        <legend class="form-label qams-ces-filter-label">Editing scope</legend>
        <div class="d-flex flex-wrap gap-2">
            @foreach (['all' => 'Edit All', 'file' => 'Edit File'] as $scope => $label)
                <label class="quality-form-scope-option d-inline-flex align-items-center gap-2 rounded px-3 py-2">
                    <input class="form-check-input m-0" type="radio" name="quality-form-scope" value="{{ $scope }}" @checked($mode === $scope)>
                    <span>{{ $label }}</span>
                </label>
            @endforeach
        </div>
    </fieldset>
    <noscript>
        <p><a href="{{ route('quality-forms.template') }}">Edit All</a> ?
            <a href="{{ route('quality-forms.template', ['mode' => 'file']) }}">Edit File</a></p>
    </noscript>

    @if (session('quality_forms_template'))
        <div class="alert alert-success" role="status" data-dismiss-banner>{{ session('quality_forms_template') }}</div>
    @endif
    <form id="quality-form-file-picker" method="GET" action="{{ route('quality-forms.template') }}" class="mb-3"
        @if ($mode === 'all') hidden @endif>
        <input type="hidden" name="mode" value="file">
        <label for="quality-form-preview-document" class="form-label qams-ces-filter-label">Word form</label>
        <select id="quality-form-preview-document" name="document" class="form-select qams-ces-filter-select" required
            @disabled($documents->isEmpty())>
            <option value="">Select a form</option>
            @foreach ($documents as $document)
                <option value="{{ $document->id }}" @selected($selected?->id === $document->id)>{{ $document->filename }}</option>
            @endforeach
        </select>
        <noscript><button class="btn btn-outline-primary mt-2" type="submit">Show preview</button></noscript>
        <p class="form-text mb-0" id="quality-form-file-help" @if (! $selected) hidden @endif>
            Select which parts to customize for this form. Clear a selection to use the shared settings for that part.
        </p>
        <p class="form-text mb-0" id="quality-form-select-help" @if ($selected) hidden @endif>
            {{ $documents->isEmpty() ? 'Import a DOCX form to edit its header and footer.' : 'Select a form to edit its header and footer.' }}
        </p>
    </form>

    <p id="quality-form-editor-status" class="mb-3 text-body-secondary" role="status" hidden></p>
    <div id="quality-form-settings-slot" @if ($mode === 'file' && ! $selected) inert @endif>
        @include('personal.partials.quality-form-settings-editor', ['mode' => $selected ? 'file' : 'all'])
    </div>
    @include('personal.partials.quality-form-preview-modal', ['previewTitle' => 'Preview Changes', 'showLayoutOption' => true])
@endsection
