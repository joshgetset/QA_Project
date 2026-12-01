<div data-quality-settings-editor>
@if ($selected && $sections === null)
    <p class="text-body-secondary">This document could not be previewed.</p>
@endif
@if ($mode === 'all' && $sections === null)
    <p class="text-body-secondary">The QF header/footer sample could not be loaded from Google Drive. The editor will use the next available QF document when it can be reached.</p>
@endif

<form data-quality-settings-form="{{ $mode }}" data-settings-document="{{ $selected?->id }}" method="POST" action="{{ route('quality-forms.template.publish') }}" enctype="multipart/form-data">
    @csrf
    <input type="hidden" name="mode" value="{{ $mode }}">
    @if ($mode === 'file')
        <input type="hidden" name="document" value="{{ $selected->id }}">
    @endif
    @if ($errors->any())
        <div class="alert alert-danger" role="alert" data-dismiss-banner>
            <ul class="mb-0">
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif
    <div class="row g-4 mb-4">
        @foreach (['header' => 'Header', 'footer' => 'Footer'] as $key => $label)
            @php
                $settings = $editorSettings[$key] ?? [];
                $variants = array_values(array_filter($sections[$key] ?? [], fn ($markup) =>
                    preg_match('/[^\p{Z}\s]/u', html_entity_decode(strip_tags($markup), ENT_QUOTES | ENT_HTML5, 'UTF-8'))
                    || str_contains($markup, '<img') || str_contains($markup, '<input')
                ));
            @endphp
            <div class="col-12">
                <fieldset class="card" data-quality-image-editor="{{ $key }}" data-preview-image="{{ $publishedImages[$key] ?? '' }}" @if ($mode === 'file') data-file-header-footer @endif>
                    <div class="card-body">
                        <legend class="h5 qams-ces-section-title fw-bold mb-3">{{ $label }}</legend>
                        @if ($mode === 'file')
                            <div class="form-check mb-3">
                                <input type="hidden" name="parts[{{ $key }}]" value="0">
                                <input class="form-check-input" type="checkbox" id="customize-{{ $key }}" name="parts[{{ $key }}]" value="1"
                                    @checked(old("parts.$key", isset($fileSettings[$key]))) data-customize-part>
                                <label class="form-check-label" for="customize-{{ $key }}">Customize this {{ strtolower($label) }}</label>
                            </div>
                        @endif
                        <div class="quality-form-editor-layout">
                        <div>
                        <div class="quality-form-design border rounded bg-white text-dark mb-2" tabindex="-1" data-image-stage>
                            <div class="quality-form-design-content">
                                {!! $variants[0] ?? '' !!}
                                @if ($variants === [])
                                    <p class="small text-body-secondary mb-0">No {{ strtolower($label) }} content to preview.</p>
                                @endif
                            </div>
                            <button type="button" class="quality-form-design-image d-none" aria-label="Move {{ strtolower($label) }} image"
                                aria-describedby="{{ $key }}-image-help" data-positioned-image>
                                <img alt="" draggable="false" @if (isset($publishedImages[$key])) src="{{ $publishedImages[$key] }}" @endif>
                            </button>
                        </div>
                        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                            <p class="form-text mb-0" id="{{ $key }}-embedded-help">Drag a logo or use the arrow keys. Press Escape to deselect or Delete to remove it.</p>
                        </div>
                        <div class="mb-2" data-embedded-controls hidden>
                            <label for="{{ $key }}-embedded-scale" class="form-label qams-ces-filter-label">Selected logo size</label>
                            <div class="d-flex flex-wrap align-items-center gap-2">
                                <input type="range" class="form-range w-auto flex-grow-1" id="{{ $key }}-embedded-scale"
                                    min="25" max="200" value="100" data-embedded-scale>
                                <output for="{{ $key }}-embedded-scale" data-embedded-scale-value>100%</output>
                                <button type="button" class="btn btn-sm btn-outline-danger" data-remove-embedded>Remove selected logo</button>
                            </div>
                        </div>
                        <div class="mb-2" data-image-size-controls hidden>
                            <label for="{{ $key }}-image-scale" class="form-label qams-ces-filter-label">Uploaded image size</label>
                            <div class="d-flex flex-wrap align-items-center gap-2">
                                <input type="range" class="form-range w-auto flex-grow-1" id="{{ $key }}-image-scale" name="{{ $key }}_image_scale"
                                    min="25" max="200" value="{{ old($key.'_image_scale', $settings['image']['scale'] ?? 100) }}" data-image-scale>
                                <output for="{{ $key }}-image-scale" data-image-scale-value>{{ old($key.'_image_scale', $settings['image']['scale'] ?? 100) }}%</output>
                                <button type="button" class="btn btn-sm btn-outline-danger" data-remove-image>Remove uploaded image</button>
                            </div>
                        </div>
                        <input type="hidden" name="{{ $key }}_embedded_images"
                            value="{{ json_encode((object) ($settings['embedded_images'] ?? [])) }}" data-embedded-edits>
                        @if ($mode === 'file' && count($variants) > 1)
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
                            <label for="{{ $key }}-image" class="form-label qams-ces-filter-label">{{ $label }} image</label>
                            <input type="file" class="form-control" id="{{ $key }}-image" name="{{ $key }}_image" accept="image/png,image/jpeg"
                                aria-describedby="{{ $key }}-image-help" data-image-input>
                            <div class="form-text" id="{{ $key }}-image-help">Choose a PNG or JPEG up to 2 MB. Drag it in the preview or use the arrow keys to move it.</div>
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
                                <label for="{{ $key }}-font" class="form-label qams-ces-filter-label">Font family</label>
                                <input class="form-control" id="{{ $key }}-font" name="{{ $key }}[font]" value="{{ old("$key.font", $settings['font'] ?? 'Aptos') }}" maxlength="80" required>
                            </div>
                            <div class="col-sm-4">
                                <label for="{{ $key }}-size" class="form-label qams-ces-filter-label">Size (pt)</label>
                                <input class="form-control" type="number" id="{{ $key }}-size" name="{{ $key }}[size]" min="6" max="36" value="{{ old("$key.size", $settings['size'] ?? 10) }}" required>
                            </div>
                            <div class="col-sm-8">
                                <label for="{{ $key }}-style" class="form-label qams-ces-filter-label">Font style</label>
                                <select class="form-select" id="{{ $key }}-style" name="{{ $key }}[style]">
                                    @foreach (['regular' => 'Regular', 'bold' => 'Bold', 'italic' => 'Italic', 'bold_italic' => 'Bold italic'] as $style => $name)
                                        <option value="{{ $style }}" @selected(old("$key.style", $settings['style'] ?? 'regular') === $style)>{{ $name }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="col-sm-4">
                                <label for="{{ $key }}-color" class="form-label qams-ces-filter-label">Text color</label>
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
    <div class="d-flex flex-wrap justify-content-end gap-2">
        @if ($mode === 'all')
            <button type="button" class="btn btn-outline-primary"
                data-bs-toggle="modal" data-bs-target="#quality-form-preview" data-preview-draft
                data-preview-url="{{ route('quality-forms.template.preview') }}"
                data-preview-name="Blank form">Preview</button>
        @else
            <button type="button" class="btn btn-outline-primary"
                data-bs-toggle="modal" data-bs-target="#quality-form-preview" data-preview-draft
                data-preview-url="{{ route('quality-forms.preview.draft', $selected) }}"
                data-preview-name="{{ $selected->filename }}">Preview Changes</button>
        @endif
        <button type="submit" class="btn btn-primary">{{ $mode === 'all' ? 'Save Shared Settings' : 'Save File Settings' }}</button>
    </div>
</form>
</div>
