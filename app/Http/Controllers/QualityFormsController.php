<?php

namespace App\Http\Controllers;

use App\Models\QualityFormDocument;
use App\Models\QualityFormTemplate;
use App\Services\QualityFormBranding;
use App\Services\QualityFormBrandedDrivePreview;
use App\Services\QualityFormImport;
use App\Services\QualityFormPdfPreview;
use App\Services\QualityFormPdfToWord;
use App\Services\QualityFormPreview;
use App\Services\QualityFormStorage;
use App\Services\QualityFormWordEditor;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Throwable;
use ZipArchive;

class QualityFormsController extends Controller
{
    public function index(Request $request)
    {
        $canImport = $this->canImport($request);
        $offices = config('quality_forms.offices');
        $office = $request->query('office');
        $office = is_string($office) && array_key_exists($office, $offices) ? $office : null;
        $status = $request->query('status');
        $status = is_string($status) && isset(QualityFormDocument::STATUSES[$status]) ? $status : null;
        $search = $request->query('search');
        $search = is_string($search) ? trim($search) : '';
        $filenamePattern = '%'.strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';

        return view('personal.quality-forms', [
            'canImport' => $canImport,
            'zipAvailable' => class_exists(ZipArchive::class),
            'uploadLimit' => min(QualityFormImport::MAX_UPLOAD_KIB * 1024, UploadedFile::getMaxFilesize()),
            'documents' => $canImport ? QualityFormDocument::with('latestFileRevision')->latest()->orderByDesc('id')
                ->when($office !== null, fn ($query) => $query->where('office_code', $office))
                ->when($status !== null, fn ($query) => $query->where('status', $status))
                ->when($search !== '', fn ($query) => $query->whereRaw("LOWER(filename) LIKE LOWER(?) ESCAPE '!'", [$filenamePattern]))
                ->paginate(15)->withQueryString() : null,
            'offices' => $offices,
            'office' => $office,
            'status' => $status,
            'statuses' => QualityFormDocument::STATUSES,
            'search' => $search,
        ]);
    }

    public function store(Request $request, QualityFormImport $importer)
    {
        abort_unless($this->canImport($request), 403);
        abort_unless(class_exists(ZipArchive::class), 503);
        $validated = $request->validate([
            'office_code' => ['required', 'string', Rule::in(array_keys(config('quality_forms.offices')))],
            'files' => ['required', 'array', 'max:20'],
            'files.*' => ['required', 'file', 'extensions:doc,docx,pdf,zip', 'max:'.QualityFormImport::MAX_UPLOAD_KIB],
        ]);

        $files = $request->file('files');
        $archives = array_filter($files, fn (UploadedFile $file) => strtolower($file->getClientOriginalExtension()) === 'zip');
        if ($archives !== [] && count($files) !== 1) {
            throw ValidationException::withMessages(['files' => 'Select Word or PDF files together, or upload one ZIP by itself.']);
        }

        $userId = $request->user()->id;
        $office = $validated['office_code'];
        if ($request->header('X-Quality-Forms-Progress') === '1') {
            return response()->stream(function () use ($files, $archives, $userId, $office, $importer) {
                set_time_limit(0);
                $emit = static function (array $event): void {
                    echo json_encode($event, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR)."\n";
                    if (ob_get_level() > 0) {
                        ob_flush();
                    }
                    flush();
                };

                try {
                    $summary = $this->importFiles($files, $archives, $userId, $office, $importer, $emit);
                    $emit(['type' => 'complete', 'summary' => $summary, 'url' => route('quality-forms', ['office' => $office])]);
                } catch (ValidationException $exception) {
                    $emit(['type' => 'error', 'message' => $exception->validator->errors()->first()]);
                } catch (Throwable $exception) {
                    report($exception);
                    $emit(['type' => 'error', 'message' => 'The import stopped before completion. Check the forms list for files already imported.']);
                }
            }, 200, [
                'Content-Type' => 'application/x-ndjson',
                'Cache-Control' => 'no-store, no-transform',
                'X-Accel-Buffering' => 'no',
            ]);
        }

        return to_route('quality-forms', ['office' => $office])
            ->with('quality_forms_import', $this->importFiles($files, $archives, $userId, $office, $importer));
    }

    private function importFiles(array $files, array $archives, int $userId, string $office, QualityFormImport $importer, ?callable $progress = null): array
    {
        if ($archives !== []) {
            $summary = $importer->import(reset($archives), $userId, $office, $progress);
        } else {
            $summary = ['imported' => 0, 'duplicates' => 0, 'skipped' => 0, 'failed' => 0];
            $progress && $progress(['type' => 'total', 'total' => count($files)]);
            foreach (array_values($files) as $index => $file) {
                $name = $file->getClientOriginalName();
                $progress && $progress(['type' => 'file', 'id' => $index, 'name' => $name, 'status' => 'uploading']);
                try {
                    $result = $importer->importFile($file, $userId, $office);
                } catch (Throwable $exception) {
                    report($exception);
                    $result = 'failed';
                }
                $summary[$result]++;
                $progress && $progress(['type' => 'file', 'id' => $index, 'name' => $name, 'status' => $result]);
            }
        }

        if ($summary['imported'] > 0) {
            $previews = app(QualityFormBrandedDrivePreview::class);
            QualityFormDocument::with('latestFileRevision')->where('office_code', $office)
                ->where('filename', 'like', '%.docx')->get()
                ->each(fn (QualityFormDocument $document) => $previews->dispatch($document));
        }

        return $summary;
    }

    public function template(Request $request, QualityFormBranding $branding, QualityFormPreview $preview)
    {
        abort_unless($this->canImport($request), 403);

        $mode = $request->query('mode') === 'file' || $request->filled('document') ? 'file' : 'all';
        $editorOnly = $request->boolean('editor');
        $shared = QualityFormTemplate::current();
        $docs = QualityFormDocument::where('filename', 'like', '%.docx')->orderBy('filename');
        $documents = $editorOnly ? collect() : (clone $docs)->get(['id', 'filename']);
        $selected = $mode === 'file' && $request->filled('document')
            ? (clone $docs)->find($request->integer('document'))
            : null;
        abort_if($editorOnly && $mode === 'file' && ! $selected, 404);
        $fileTemplate = $selected ? QualityFormTemplate::current($selected->id) : null;
        $editorSettings = $selected
            ? QualityFormTemplate::effectiveSettings($shared, $fileTemplate, $selected->id) ?? []
            : array_intersect_key($shared?->settings ?? [], ['header' => true, 'footer' => true]);
        $sections = null;
        $disk = Storage::disk('local');
        if ($selected !== null) {
            try {
                $sections = $this->previewSections($selected, $editorSettings ?: null, $branding, $preview, true);
            } catch (Throwable $exception) {
                report($exception);
            }
        } else {
            $copy = null;
            $sourcePath = $this->sharedPreviewSource($shared);
            try {
                $copy = $branding->brandedCopy(null, $editorSettings ?: null, blankBody: true, sourcePath: $sourcePath);
                $sections = $preview->sections($copy);
            } catch (Throwable $exception) {
                report($exception);
            } finally {
                if ($copy !== null && is_file($copy)) {
                    unlink($copy);
                }
                if ($sourcePath !== null && is_file($sourcePath)) {
                    unlink($sourcePath);
                }
            }
        }

        $publishedImages = [];
        foreach (['header', 'footer'] as $part) {
            $image = $editorSettings[$part]['image'] ?? null;
            if ($image && $disk->exists($image['path'])) {
                $format = $image['extension'] === 'png' ? 'png' : 'jpeg';
                $publishedImages[$part] = 'data:image/'.$format.';base64,'.base64_encode($disk->get($image['path']));
            }
        }

        return view($editorOnly ? 'personal.partials.quality-form-settings-editor' : 'personal.quality-forms-template', [
            'mode' => $editorOnly && ! $selected ? 'all' : $mode,
            'editorSettings' => $editorSettings,
            'fileSettings' => $fileTemplate?->settings ?? [],
            'documents' => $documents,
            'selected' => $selected,
            'sections' => $sections,
            'publishedImages' => $publishedImages,
        ]);
    }

    public function preview(Request $request, QualityFormDocument $document, QualityFormPdfPreview $pdf, QualityFormBranding $branding)
    {
        abort_unless($this->canImport($request), 403);
        $extension = strtolower(pathinfo($document->filename, PATHINFO_EXTENSION));
        abort_unless(in_array($extension, ['doc', 'docx', 'pdf'], true), 422);
        if ($document->usesDrivePdfPreview()) {
            return $this->streamDrivePreview($request, $document, $pdf);
        }
        $path = $pdf->cachedDrivePreview($document, $extension);
        if ($path === null) {
            $source = $extension === 'docx' ? $branding->effectivePath($document) : $document->localPath();
            abort_unless(is_file($source), 404);
            $path = $extension === 'pdf' ? $pdf->cacheDrivePdf($document, $source) : $pdf->convert($source, $extension);
            if ($path === null && $request->header('Sec-Fetch-Dest') === 'iframe') {
                return response()->view('personal.partials.quality-form-preview-unavailable', ['document' => $document], 503);
            }
            abort_unless($path, 503, 'The Word layout preview is unavailable.');
        }

        $response = response()->file($path, [
            'Content-Type' => 'application/pdf',
            'X-Content-Type-Options' => 'nosniff',
        ]);
        $name = pathinfo($document->filename, PATHINFO_FILENAME).'.pdf';
        $response->setContentDisposition(
            ResponseHeaderBag::DISPOSITION_INLINE,
            $name,
            str_replace('%', '', Str::ascii($name)),
        );
        $response->setPrivate()->setMaxAge(0)->setAutoEtag();
        $response->isNotModified($request);

        return $response;
    }

    private function streamDrivePreview(Request $request, QualityFormDocument $document, QualityFormPdfPreview $pdf)
    {
        $id = $pdf->drivePreviewId($document);
        if ($id === null) {
            return response()->view('personal.partials.quality-form-preview-unavailable', [
                'document' => $document,
                'message' => 'The PDF preview is being prepared.',
            ], 503, ['Retry-After' => '5', 'Cache-Control' => 'no-store']);
        }

        $remote = app(QualityFormStorage::class)->openPreviewPdf($id, $request->header('Range'));
        $body = $remote->toPsrResponse()->getBody();
        if (! in_array($remote->status(), [200, 206, 416], true)) {
            $body->close();
            return response()->view('personal.partials.quality-form-preview-unavailable', ['document' => $document], 503);
        }
        $headers = ['Cache-Control' => 'private, no-store', 'Accept-Ranges' => 'bytes'];
        if ($remote->header('Content-Range')) {
            $headers['Content-Range'] = $remote->header('Content-Range');
        }
        if ($remote->status() === 416) {
            $body->close();
            return response('', 416, $headers);
        }
        if ($remote->header('Content-Length') !== '') {
            $headers['Content-Length'] = $remote->header('Content-Length');
        }
        $headers['Content-Type'] = 'application/pdf';
        $headers['X-Content-Type-Options'] = 'nosniff';
        $response = response()->stream(function () use ($body) {
            try {
                while (! $body->eof()) {
                    echo $body->read(65536);
                }
            } finally {
                $body->close();
            }
        }, $remote->status(), $headers);
        $name = pathinfo($document->filename, PATHINFO_FILENAME).'.pdf';
        $response->headers->set('Content-Disposition', $response->headers->makeDisposition(
            ResponseHeaderBag::DISPOSITION_INLINE,
            $name,
            str_replace('%', '', Str::ascii($name)),
        ));

        return $response;
    }

    public function previewDraft(Request $request, QualityFormDocument $document, QualityFormBranding $branding)
    {
        abort_unless($this->canImport($request), 403);
        abort_unless(strtolower(pathinfo($document->filename, PATHINFO_EXTENSION)) === 'docx', 422);
        abort_unless(is_file($document->localPath()), 404);
        [$settings, $uploads, $documentId] = $this->templateSettings($request);
        abort_unless($document->id === $documentId, 422);

        $settings = array_replace(
            QualityFormTemplate::effectiveSettings(QualityFormTemplate::current(), null, $documentId) ?? [],
            $settings
        );

        return $this->previewFile($branding->brandedCopy($document, $settings ?: null, $uploads));
    }

    public function previewSharedDraft(Request $request, QualityFormBranding $branding, QualityFormPdfPreview $renderer)
    {
        abort_unless($this->canImport($request), 403);
        abort_unless($request->input('mode') === 'all', 422);
        [$settings, $uploads] = $this->templateSettings($request);
        $sourcePath = $this->sharedPreviewSource(QualityFormTemplate::current());
        try {
            $copy = $branding->brandedCopy(null, $settings, $uploads, blankBody: true, sourcePath: $sourcePath);
        } finally {
            if ($sourcePath !== null && is_file($sourcePath)) {
                unlink($sourcePath);
            }
        }
        if ($request->query('layout') !== 'pdf') {
            return $this->previewFile($copy);
        }

        try {
            $pdf = $renderer->convertDraft($copy);
        } finally {
            unlink($copy);
        }
        abort_unless($pdf, 503, 'The blank form preview is unavailable.');

        return response()->file($pdf, [
            'Content-Type' => 'application/pdf',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ])->deleteFileAfterSend();
    }

    public function previewFont(Request $request, QualityFormDocument $document)
    {
        abort_unless($this->canImport($request), 403);
        abort_unless(strtolower(pathinfo($document->filename, PATHINFO_EXTENSION)) === 'docx', 422);

        $device = $request->validate([
            'event' => ['required', Rule::in(['preview_loaded', 'local_font_granted', 'pdf_requested'])],
            'source' => ['required', Rule::in(['browser_local', 'permitted_local', 'unavailable', 'saved_typography'])],
            'computed_font_family' => ['nullable', 'string', 'max:512'],
        ]);
        $face = match ($device['source']) {
            'browser_local' => 'QAMS Aptos',
            'permitted_local' => 'QAMS Local Aptos',
            default => null,
        };
        $fontFamily = $device['computed_font_family'] ?? null;
        $stack = array_map(fn (string $family) => trim($family, " \"'"), explode(',', $fontFamily ?? ''));

        return response()->json([
            'document_id' => $document->id,
            'event' => $device['event'],
            'expected_font' => $device['source'] === 'saved_typography' ? null : 'Aptos',
            'aptos_face_loaded' => $face !== null,
            'loaded_face' => $face,
            'source' => $device['source'],
            'computed_font_family' => $fontFamily,
            'aptos_ready_for_regular_text' => $face !== null && in_array($face, $stack, true),
            'evidence' => 'Browser font availability and computed style for a regular text element.',
        ], 200, ['Cache-Control' => 'private, no-store']);
    }

    private function previewFile(string $path, bool $temporary = true)
    {
        return response()->file($path, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ])->deleteFileAfterSend($temporary);
    }

    private function sharedPreviewSource(?QualityFormTemplate $template): ?string
    {
        $encoded = $template?->preview_document;
        $bytes = is_string($encoded) ? base64_decode($encoded, true) : false;
        if (! is_string($bytes) || $bytes === '') {
            return null;
        }

        $path = tempnam(sys_get_temp_dir(), 'qams-shared-preview-');
        if ($path === false || file_put_contents($path, $bytes) !== strlen($bytes)) {
            if (is_string($path) && is_file($path)) {
                unlink($path);
            }

            return null;
        }

        return $path;
    }

    private function previewSections(
        QualityFormDocument $document,
        ?array $settings,
        QualityFormBranding $branding,
        QualityFormPreview $preview,
        bool $includeDocumentFields,
    ): array {
        if ($settings !== null) {
            foreach (['header', 'footer'] as $part) {
                if (! isset($settings[$part])) {
                    continue;
                }
                // The editor restores positions interactively from the original image slots.
                $settings[$part]['image'] = null;
                $settings[$part]['embedded_images'] = array_filter(
                    $settings[$part]['embedded_images'] ?? [],
                    fn (array $edit): bool => ! empty($edit['removed'])
                );
            }
        }
        if ($settings === null) {
            return $preview->sections(
                $document->localPath(),
                includeDocumentFields: $includeDocumentFields,
            );
        }
        $copy = $branding->brandedCopy($document, $settings);
        try {
            return $preview->sections($copy, includeSharedImages: false, includeDocumentFields: $includeDocumentFields);
        } finally {
            unlink($copy);
        }
    }

    public function publishTemplate(Request $request)
    {
        abort_unless($this->canImport($request), 403);
        [$settings, $uploads, $documentId] = $this->templateSettings($request);

        $disk = Storage::disk('local');
        foreach ($uploads as $part => $file) {
            $path = $settings[$part]['image']['path'];
            abort_unless($disk->putFileAs(dirname($path), $file, basename($path), ['visibility' => 'private']), 500);
        }

        QualityFormTemplate::create([
            'settings' => $settings,
            'created_by' => $request->user()->id,
            'document_id' => $documentId,
            'applies_to_files' => true,
            'preview_document' => $documentId ? null : QualityFormTemplate::current()?->preview_document,
        ]);

        $previews = app(QualityFormBrandedDrivePreview::class);
        if ($documentId) {
            $document = QualityFormDocument::with('latestFileRevision')->find($documentId);
            if ($document) {
                $previews->dispatch($document);
            }
        } else {
            QualityFormDocument::with('latestFileRevision')->where('filename', 'like', '%.docx')->get()
                ->each(fn (QualityFormDocument $document) => $previews->dispatch($document));
        }

        return to_route('quality-forms.template', $documentId ? ['mode' => 'file', 'document' => $documentId] : [])
            ->with('quality_forms_template', $documentId ? 'Settings saved for the selected form.' : 'Shared header and footer settings saved.');
    }

    private function templateSettings(Request $request): array
    {
        $rules = [
            'mode' => ['required', 'in:all,file'],
            'document' => ['required_if:mode,file', 'prohibited_if:mode,all', 'nullable', 'integer', Rule::exists('quality_form_documents', 'id')->whereNull('deleted_at')->where(fn ($query) => $query->where('filename', 'like', '%.docx'))],
            'parts' => ['sometimes', 'array:header,footer'],
            'parts.*' => ['boolean'],
            'footer_fields' => ['prohibited_if:mode,all', 'sometimes', 'array:code,revision,date'],
            'footer_fields.*' => ['nullable', 'string', 'max:120', 'not_regex:/[\x00-\x1F]/'],
        ];
        foreach (['header', 'footer'] as $part) {
            $rules[$part] = ['required', 'array:font,size,style,color,preserve_typography'];
            $rules["$part.preserve_typography"] = ['sometimes', 'boolean'];
            $rules["$part.font"] = ['required', 'string', 'max:80', 'regex:/^[\pL\pN ._-]+$/u'];
            $rules["$part.size"] = ['required', 'integer', 'between:6,36'];
            $rules["$part.style"] = ['required', 'in:regular,bold,italic,bold_italic'];
            $rules["$part.color"] = ['required', 'regex:/^#[a-fA-F0-9]{6}$/D'];
            $rules[$part.'_image'] = ['nullable', 'image', 'mimes:png,jpg,jpeg', 'max:2048', 'dimensions:max_width=4096,max_height=4096'];
            $rules[$part.'_remove_image'] = ['nullable', 'boolean'];
            $rules[$part.'_image_x'] = ['nullable', 'numeric', 'between:0,100'];
            $rules[$part.'_image_y'] = ['nullable', 'numeric', 'between:0,100'];
            $rules[$part.'_image_scale'] = ['nullable', 'numeric', 'between:25,200'];
            $rules[$part.'_embedded_images'] = ['nullable', 'json', 'max:10000'];
        }

        $validated = $request->validate($rules);
        $embeddedChanges = [];
        foreach (['header', 'footer'] as $part) {
            $key = $part.'_embedded_images';
            $changes = json_decode($validated[$key] ?? '{}', true);
            if (! is_array($changes) || count($changes) > 50) {
                throw ValidationException::withMessages([$key => 'Too many embedded images were edited.']);
            }
            foreach ($changes as $hash => $edit) {
                if (! preg_match('/^[a-f0-9]{64}$/D', (string) $hash) || ! is_array($edit)
                    || (! ($edit['removed'] ?? false)
                        && (! is_numeric($edit['x'] ?? null) || ! is_numeric($edit['y'] ?? null)
                            || $edit['x'] < 0 || $edit['x'] > 100 || $edit['y'] < 0 || $edit['y'] > 100))) {
                    throw ValidationException::withMessages([$key => 'An embedded image has an invalid position.']);
                }
                $scale = $edit['scale'] ?? 100;
                if (! is_numeric($scale) || $scale < 25 || $scale > 200) {
                    throw ValidationException::withMessages([$key => 'Set the embedded logo size between 25% and 200%.']);
                }
                $embeddedChanges[$part][$hash] = ($edit['removed'] ?? false)
                    ? ['removed' => true]
                    : ['x' => (float) $edit['x'], 'y' => (float) $edit['y'], 'scale' => (float) $scale];
            }
        }
        $documentId = $validated['mode'] === 'file' ? (int) $validated['document'] : null;
        $shared = QualityFormTemplate::current();
        $file = $documentId ? QualityFormTemplate::current($documentId) : null;
        $previous = $documentId
            ? QualityFormTemplate::effectiveSettings($shared, $file, $documentId) ?? []
            : $shared?->settings ?? [];
        $parts = $documentId ? array_keys(array_filter($validated['parts'] ?? [])) : ['header', 'footer'];
        $settings = [];
        if ($documentId && in_array('footer', $parts, true)) {
            $settings['document_fields'][$documentId] = array_replace(
                $file?->settings['document_fields'][$documentId] ?? [],
                array_map(fn ($value) => $value ?? '', $validated['footer_fields'] ?? [])
            );
        }
        $uploads = [];
        foreach ($parts as $part) {
            $settings[$part] = $validated[$part];
            $image = $previous[$part]['image'] ?? null;
            if ($file = $request->file($part.'_image')) {
                $uploads[$part] = $file;
                [$width, $height, $type] = getimagesize($file->getPathname());
                $extension = $type === IMAGETYPE_PNG ? 'png' : 'jpg';
                $path = 'quality-forms/branding/'.hash_file('sha256', $file->getPathname()).'.'.$extension;
                $image = compact('path', 'extension', 'width', 'height');
            } elseif ($request->boolean($part.'_remove_image')) {
                $image = null;
            }
            if ($image !== null) {
                $image['x'] = (float) ($validated[$part.'_image_x'] ?? $image['x'] ?? 50);
                $image['y'] = (float) ($validated[$part.'_image_y'] ?? $image['y'] ?? 0);
                $image['scale'] = (float) ($validated[$part.'_image_scale'] ?? $image['scale'] ?? 100);
            }
            $settings[$part]['image'] = $image;
            $settings[$part]['embedded_images'] = array_replace(
                $previous[$part]['embedded_images'] ?? [],
                $embeddedChanges[$part] ?? []
            );
        }

        return [$settings, $uploads, $documentId];
    }

    public function editFile(Request $request, QualityFormDocument $document, QualityFormWordEditor $editor)
    {
        abort_unless($this->canImport($request), 403);
        abort_unless(extension_loaded('zip') && strtolower(pathinfo($document->filename, PATHINFO_EXTENSION)) === 'docx', 422, 'Editing requires a .docx file.');
        abort_unless(is_file($document->localPath()), 404);

        $response = $this->previewFile($editor->copyDocument($document));
        $response->headers->set('X-Quality-Form-Revision', (string) ($document->latestFileRevision?->id ?? 0));

        return $response;
    }

    public function saveFile(Request $request, QualityFormDocument $document, QualityFormWordEditor $editor, QualityFormStorage $storage, QualityFormBrandedDrivePreview $drivePreviews)
    {
        abort_unless($this->canImport($request), 403);
        abort_unless(extension_loaded('zip') && strtolower(pathinfo($document->filename, PATHINFO_EXTENSION)) === 'docx', 422, 'Editing requires a .docx file.');
        abort_if(strlen($request->getContent()) > 2000000, 413, 'The changes exceed the save limit.');
        $input = json_decode($request->getContent(), true);
        abort_unless(is_array($input), 422, 'Invalid document changes.');
        $rules = [
            'base_revision' => 'required|integer|min:0',
            'paragraphs' => 'required|array|max:1000',
            'paragraphs.*' => 'required|array:index,align,segments,remove,following',
            'paragraphs.*.index' => 'required|integer|min:0|distinct',
            'paragraphs.*.remove' => 'sometimes|accepted',
            'paragraphs.*.following' => 'sometimes|array|max:100',
            'paragraphs.*.following.*' => 'required|array:align,segments',
        ];
        foreach (['paragraphs.*', 'paragraphs.*.following.*'] as $prefix) {
            $rules += [
                "$prefix.align" => 'sometimes|in:left,center,right,both',
                "$prefix.segments" => 'array|max:1000',
                "$prefix.segments.*" => 'required|array:text,run,origin,bold,italic,underline,size,color,font',
                "$prefix.segments.*.text" => 'present|string|max:100000',
                "$prefix.segments.*.run" => 'sometimes|integer|min:0',
                "$prefix.segments.*.origin" => 'sometimes|integer|min:0',
                "$prefix.segments.*.bold" => 'sometimes|boolean',
                "$prefix.segments.*.italic" => 'sometimes|boolean',
                "$prefix.segments.*.underline" => 'sometimes|boolean',
                "$prefix.segments.*.size" => 'sometimes|integer|between:12,144',
                "$prefix.segments.*.color" => 'sometimes|regex:/\A[0-9a-fA-F]{6}\z/',
                "$prefix.segments.*.font" => ['sometimes', Rule::in(QualityFormWordEditor::FONTS)],
            ];
        }
        $data = Validator::make($input, $rules)->validate();
        foreach ($data['paragraphs'] as $change) {
            abort_unless(!empty($change['remove']) || isset($change['segments']), 422, 'The paragraph changes are incomplete.');
            foreach ($change['following'] ?? [] as $following) {
                abort_unless(isset($following['segments']), 422, 'The new paragraph is incomplete.');
            }
        }
        $disk = Storage::disk('local');
        $path = 'quality-forms/revisions/'.Str::uuid().'.docx';
        $written = false;

        try {
            $revision = DB::transaction(function () use ($document, $request, $editor, $data, $disk, $storage, &$path, &$written) {
                $locked = QualityFormDocument::query()->lockForUpdate()->findOrFail($document->id);
                abort_if((int) $data['base_revision'] !== ($locked->latestFileRevision?->id ?? 0), 409, 'A newer revision was saved. Reopen the file before editing it again.');
                abort_unless(is_file($locked->localPath()), 404);
                $temporary = $editor->copyDocument($locked, $data['paragraphs']);
                $stream = null;
                try {
                    $stream = fopen($temporary, 'rb');
                    abort_unless($stream, 500, 'The Word revision could not be saved.');
                    if ($storage->driveId($locked->storage_path) !== null) {
                        $path = $storage->upload($stream, $locked->filename, (string) $locked->office_code);
                    } else {
                        abort_unless($disk->put($path, $stream, ['visibility' => 'private']), 500, 'The Word revision could not be saved.');
                    }
                    $written = true;
                    $revision = $locked->latestFileRevision()->create(['saved_by' => $request->user()->getAuthIdentifier(), 'storage_path' => $path]);
                    $locked->setRelation('latestFileRevision', $revision);
                    $storage->syncCatalog($locked);

                    return $revision;
                } finally {
                    if (is_resource($stream)) {
                        fclose($stream);
                    }
                    unlink($temporary);
                }
            });
        } catch (\Throwable $exception) {
            if ($written) {
                if ($storage->driveId($path) !== null) {
                    $storage->discard($path);
                } else {
                    $disk->delete($path);
                }
            }
            throw $exception;
        }

        $document->unsetRelation('latestFileRevision');
        $document->load('latestFileRevision');
        $drivePreviews->dispatch($document);

        return response()->json(['revision' => $revision->id]);
    }

    public function download(Request $request, QualityFormDocument $document, QualityFormBranding $branding)
    {
        abort_unless($this->canImport($request), 403);
        $effective = $branding->effectivePath($document);
        abort_unless(is_file($effective), 404);

        $headers = [
            'Content-Type' => 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ];
        return response()->download($effective, $document->filename, $headers);
    }

    public function downloadWord(Request $request, QualityFormDocument $document, QualityFormPdfToWord $converter)
    {
        abort_unless($this->canImport($request), 403);
        abort_unless(strtolower(pathinfo($document->filename, PATHINFO_EXTENSION)) === 'pdf', 422);
        $path = $document->localPath();
        abort_unless(is_file($path), 404);

        $word = $converter->convert($path);
        $filename = pathinfo($document->filename, PATHINFO_FILENAME).'.docx';

        return response()->download($word, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ])->deleteFileAfterSend();
    }

    public function brandedDrivePreview(Request $request, QualityFormDocument $document, QualityFormBrandedDrivePreview $previews)
    {
        abort_unless($this->canImport($request), 403);
        abort_unless(strtolower(pathinfo($document->filename, PATHINFO_EXTENSION)) === 'docx', 404);
        $id = $previews->driveId($document);

        return response()->json([
            'ready' => $id !== null,
            'url' => $id ? 'https://drive.google.com/file/d/'.$id.'/preview' : null,
        ], $id ? 200 : 202, ['Cache-Control' => 'no-store']);
    }

    public function updateStatus(Request $request, QualityFormDocument $document, QualityFormStorage $storage)
    {
        abort_unless($this->canImport($request), 403);
        $validated = $request->validate([
            'document_status' => ['present', 'nullable', 'string', Rule::in(array_keys(QualityFormDocument::STATUSES))],
        ]);

        DB::transaction(function () use ($document, $validated, $storage) {
            $document->status = $validated['document_status'];
            $document->save();
            $storage->syncCatalog($document);
        });

        return to_route('quality-forms', $request->query());
    }

    public function destroy(Request $request, QualityFormDocument $document, QualityFormStorage $storage)
    {
        abort_unless($this->canImport($request), 403);
        DB::transaction(function () use ($document, $storage) {
            $document->delete();
            $storage->syncCatalog($document);
        });

        return to_route('quality-forms', $request->only('office', 'status', 'search'))
            ->with('quality_forms_deleted', 'Form removed from the library.');
    }

    private function canImport(Request $request): bool
    {
        return $request->user()->canImportQualityForms();
    }
}
