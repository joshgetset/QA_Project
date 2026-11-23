@extends('layouts/contentNavbarLayout')

@section('title', 'Quality Forms Header & Footer Settings')

@section('page-script')
    @vite('resources/assets/js/quality-form-editor.js')
@endsection

@section('content')
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-4">
        <h4 class="mb-0">Header &amp; Footer Settings</h4>
        <a href="{{ route('quality-forms') }}" class="btn btn-outline-secondary">Back to Quality Forms</a>
    </div>
    <p class="text-body-secondary">Saved settings are used when previewing the template here. The Quality Forms list uses each document’s own layout.</p>

    @if (session('quality_forms_template'))
        <div class="alert alert-success" role="status">{{ session('quality_forms_template') }}</div>
    @endif
    <section class="card mb-4" aria-labelledby="quality-form-preview-title">
        <div class="card-body">
            <h5 class="card-title" id="quality-form-preview-title">Current design</h5>
            @if ($selected)
                <form method="GET" action="{{ route('quality-forms.template') }}" class="d-flex flex-wrap gap-2 align-items-end mb-3">
                    <div class="flex-grow-1">
                        <label for="quality-form-preview-document" class="form-label">Sample form</label>
                        <select id="quality-form-preview-document" name="document" class="form-select">
                            @foreach ($documents as $document)
                                <option value="{{ $document->id }}" @selected($selected->id === $document->id)>{{ $document->filename }}</option>
                            @endforeach
                        </select>
                    </div>
                    <button class="btn btn-outline-primary" type="submit">Show preview</button>
                </form>
                @if ($sections === null)
                    <p class="text-body-secondary mb-0">This document could not be previewed.</p>
                @endif
                <p class="small text-body-secondary mb-0">{{ $template ? 'Saved design' : 'Original design' }}. Word may render spacing and layout differently.</p>
            @else
                <p class="text-body-secondary mb-0">Import a Word (.docx) form to see its current design.</p>
            @endif
        </div>
    </section>

    <form method="POST" action="{{ route('quality-forms.template.publish') }}" enctype="multipart/form-data">
        @csrf
        @if ($selected)
            <input type="hidden" name="document" value="{{ $selected->id }}">
        @endif
        @if ($errors->any())
            <div class="alert alert-danger" role="alert">
                <ul class="mb-0">
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif
        <div class="row g-4 mb-4">
            @foreach (['header' => 'Header', 'footer' => 'Footer'] as $key => $label)
                @php($settings = $template?->settings[$key] ?? [])
                @php($variants = array_values($sections[$key] ?? []))
                <div class="col-12">
                    <fieldset class="card" data-quality-image-editor="{{ $key }}">
                        <div class="card-body">
                            <legend class="h5">{{ $label }}</legend>
                            <div class="quality-form-editor-layout">
                            <div>
                            <div class="quality-form-design border rounded bg-white text-dark mb-2" tabindex="-1" data-image-stage>
                                <div class="quality-form-design-content">
                                    {!! $variants[0] ?? '' !!}
                                </div>
                                <button type="button" class="quality-form-design-image d-none" aria-label="Move {{ strtolower($label) }} image"
                                    aria-describedby="{{ $key }}-image-help" data-positioned-image>
                                    <img alt="" draggable="false" @if (isset($publishedImages[$key])) src="{{ $publishedImages[$key] }}" @endif>
                                </button>
                            </div>
                            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                                <p class="form-text mb-0" id="{{ $key }}-embedded-help">Drag a logo or use the arrow keys. Press Escape to deselect or Delete to remove it.</p>
                                <button type="button" class="btn btn-sm btn-outline-danger d-none" data-remove-embedded>Remove selected logo</button>
                            </div>
                            <input type="hidden" name="{{ $key }}_embedded_images"
                                value="{{ old($key.'_embedded_images', json_encode((object) ($settings['embedded_images'] ?? []))) }}" data-embedded-edits>
                            @if (count($variants) > 1)
                                <details class="mb-3">
                                    <summary class="small">Other variants in this form</summary>
                                    @foreach (array_slice($variants, 1) as $markup)
                                        <div class="border rounded bg-white text-dark px-3 py-2 mt-2">{!! $markup !!}</div>
                                    @endforeach
                                </details>
                            @endif
                            </div>
                            <div>
                            <div class="mb-3">
                                <label for="{{ $key }}-image" class="form-label">{{ $label }} image</label>
                                <input type="file" class="form-control" id="{{ $key }}-image" name="{{ $key }}_image" accept="image/png,image/jpeg"
                                    aria-describedby="{{ $key }}-image-help" data-image-input>
                                <div class="form-text" id="{{ $key }}-image-help">Choose a PNG or JPEG up to 2 MB. Drag it in the preview or use the arrow keys to move it.</div>
                                <button type="button" class="btn btn-sm btn-outline-danger mt-2 d-none" data-remove-image>Remove image</button>
                                <input type="hidden" name="{{ $key }}_image_x" value="{{ old($key.'_image_x', $settings['image']['x'] ?? 50) }}" data-image-x>
                                <input type="hidden" name="{{ $key }}_image_y" value="{{ old($key.'_image_y', $settings['image']['y'] ?? 0) }}" data-image-y>
                                <input type="hidden" name="{{ $key }}_remove_image" value="{{ old($key.'_remove_image', 0) }}" data-image-removed>
                            </div>
                            <div class="form-check mb-3">
                                <input type="hidden" name="{{ $key }}[preserve_typography]" value="0">
                                <input class="form-check-input" type="checkbox" id="{{ $key }}-preserve-typography"
                                    name="{{ $key }}[preserve_typography]" value="1" @checked(old("$key.preserve_typography", $settings['preserve_typography'] ?? ($settings === [])))>
                                <label class="form-check-label" for="{{ $key }}-preserve-typography">Keep original Word typography</label>
                            </div>
                            <div class="row g-3">
                                <div class="col-sm-8">
                                    <label for="{{ $key }}-font" class="form-label">Font family</label>
                                    <input class="form-control" id="{{ $key }}-font" name="{{ $key }}[font]" value="{{ old("$key.font", $settings['font'] ?? 'Aptos') }}" maxlength="80" required>
                                </div>
                                <div class="col-sm-4">
                                    <label for="{{ $key }}-size" class="form-label">Size (pt)</label>
                                    <input class="form-control" type="number" id="{{ $key }}-size" name="{{ $key }}[size]" min="6" max="36" value="{{ old("$key.size", $settings['size'] ?? 10) }}" required>
                                </div>
                                <div class="col-sm-8">
                                    <label for="{{ $key }}-style" class="form-label">Font style</label>
                                    <select class="form-select" id="{{ $key }}-style" name="{{ $key }}[style]">
                                        @foreach (['regular' => 'Regular', 'bold' => 'Bold', 'italic' => 'Italic', 'bold_italic' => 'Bold italic'] as $style => $name)
                                            <option value="{{ $style }}" @selected(old("$key.style", $settings['style'] ?? 'regular') === $style)>{{ $name }}</option>
                                        @endforeach
                                    </select>
                                </div>
                                <div class="col-sm-4">
                                    <label for="{{ $key }}-color" class="form-label">Text color</label>
                                    <input class="form-control form-control-color" type="color" id="{{ $key }}-color" name="{{ $key }}[color]" value="{{ old("$key.color", $settings['color'] ?? '#000000') }}">
                                </div>
                            </div>
                            </div>
                            </div>
                        </div>
                    </fieldset>
                </div>
            @endforeach
        </div>
        <div class="d-flex flex-wrap gap-2">
            @if ($selected)
                <button type="button" class="btn btn-outline-primary"
                    data-bs-toggle="modal" data-bs-target="#quality-form-preview" data-preview-draft
                    data-preview-url="{{ route('quality-forms.preview.draft', $selected) }}"
                    data-preview-name="{{ $selected->filename }}">Preview Changes</button>
            @endif
            <button type="submit" class="btn btn-primary">Save Template</button>
        </div>
    </form>
    @if ($selected)
        @include('personal.partials.quality-form-preview-modal', ['previewTitle' => 'Preview Changes'])
    @endif
@endsection
