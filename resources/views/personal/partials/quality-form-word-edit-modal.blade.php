<div class="modal fade" id="quality-form-word-edit" tabindex="-1" aria-labelledby="quality-form-word-edit-title" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-scrollable modal-fullscreen-md-down">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title text-break" id="quality-form-word-edit-title">Edit File</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body pt-2">
                <div class="d-flex flex-wrap align-items-center gap-2 mb-3" role="group" aria-label="Document formatting" data-word-toolbar inert>
                    <div class="btn-group btn-group-sm">
                        @foreach (['undo' => ['arrow-go-back-line', 'Undo'], 'redo' => ['arrow-go-forward-line', 'Redo']] as $command => [$icon, $label])
                            <button class="btn btn-outline-secondary" type="button" data-word-command="{{ $command }}" title="{{ $label }}" aria-label="{{ $label }}">
                                <i class="icon-base ri ri-{{ $icon }}" aria-hidden="true"></i>
                            </button>
                        @endforeach
                    </div>
                    <div class="btn-group btn-group-sm">
                        @foreach (['bold' => 'Bold', 'italic' => 'Italic', 'underline' => 'Underline'] as $command => $label)
                            <button class="btn btn-outline-secondary" type="button" data-word-command="{{ $command }}" title="{{ $label }}" aria-label="{{ $label }}" aria-pressed="false">
                                <i class="icon-base ri ri-{{ $command }}" aria-hidden="true"></i>
                            </button>
                        @endforeach
                    </div>
                    <div class="btn-group btn-group-sm">
                        @foreach (['Left' => 'left', 'Center' => 'center', 'Right' => 'right', 'Full' => 'justify'] as $command => $alignment)
                            <button class="btn btn-outline-secondary" type="button" data-word-command="justify{{ $command }}" title="Align {{ $alignment }}" aria-label="Align {{ $alignment }}" aria-pressed="false">
                                <i class="icon-base ri ri-align-{{ $alignment }}" aria-hidden="true"></i>
                            </button>
                        @endforeach
                    </div>
                    <select class="form-select form-select-sm w-auto" aria-label="Font family" data-word-font>
                        <option value="">Font family</option>
                        @foreach (\App\Services\QualityFormWordEditor::FONTS as $font)
                            <option value="{{ $font }}">{{ $font }}</option>
                        @endforeach
                    </select>
                    <select class="form-select form-select-sm w-auto" aria-label="Font size" data-word-size>
                        <option value="">Font size</option>
                        @foreach ([1 => 8, 2 => 10, 3 => 12, 4 => 14, 5 => 18, 6 => 24, 7 => 36] as $value => $points)
                            <option value="{{ $value }}">{{ $points }} pt</option>
                        @endforeach
                    </select>
                    <input class="form-control form-control-sm form-control-color" type="color" value="#000000" title="Text color" aria-label="Text color" data-word-color>
                </div>
                <p class="small mb-2" data-word-status role="status"></p>
                <iframe title="Editable Word document" sandbox="allow-same-origin" class="w-100 border rounded" style="height: 58vh" data-word-page hidden></iframe>
            </div>
            <div class="modal-footer">
                <button class="btn btn-outline-secondary" type="button" data-bs-dismiss="modal">Close</button>
                <button class="btn btn-primary" type="button" data-word-save disabled>Save Changes</button>
            </div>
        </div>
    </div>
</div>
