<div class="modal fade" id="quality-form-preview" tabindex="-1" aria-labelledby="quality-form-preview-modal-title" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <div>
                    <h5 class="modal-title" id="quality-form-preview-modal-title">{{ $previewTitle }}</h5>
                    <p class="text-body-secondary small mb-0 text-break" data-preview-name></p>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body" data-preview-content aria-live="polite"></div>
            @if ($showLayoutOption ?? false)
                <div class="modal-footer" data-preview-layout-controls hidden>
                    <span class="small text-body-secondary me-auto" data-preview-layout-status role="status"></span>
                    <button type="button" class="btn btn-outline-primary" data-preview-render-pdf>Render PDF Layout</button>
                </div>
            @endif
        </div>
    </div>
</div>
