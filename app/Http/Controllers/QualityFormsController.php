<?php

namespace App\Http\Controllers;

use App\Models\QualityFormDocument;
use App\Models\QualityFormDownloadRequest;
use App\Models\QualityFormTemplate;
use App\Services\QualityFormBranding;
use App\Services\QualityFormImport;
use App\Services\QualityFormPdfToWord;
use App\Services\QualityFormPreview;
use App\Services\QualityFormStorage;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\DB;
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
        $documents = QualityFormDocument::with('latestFileRevision')->latest()->orderByDesc('id')
            ->when($office !== null, fn ($query) => $query->where('office_code', $office))
            ->when($status !== null, fn ($query) => $query->where('status', $status))
            ->when($search !== '', fn ($query) => $query->whereRaw("LOWER(filename) LIKE LOWER(?) ESCAPE '!'", [$filenamePattern]))
            ->paginate(10)->withQueryString();
        $userDownloadRequests = $request->user()->qualityFormDownloadRequests();
        $downloadRequestStatuses = (clone $userDownloadRequests)
            ->whereIn('quality_form_document_id', $documents->getCollection()->modelKeys())
            ->get()
            ->keyBy('quality_form_document_id');
        $recentDownloadRequests = $canImport
            ? collect()
            : (clone $userDownloadRequests)->with('document')->latest()->orderByDesc('id')->limit(3)->get();
        $downloadRequestCounts = $canImport
            ? collect()
            : $userDownloadRequests->selectRaw('status, COUNT(*) AS total')->groupBy('status')->pluck('total', 'status');
        $userDownloadedFileCount = $canImport
            ? 0
            : (int) $request->user()->qualityFormDownloadRequests()->sum('download_count');

        $officeFormCounts = collect();
        $topDownloadedForms = collect();
        $recentQualityFormActivity = collect();
        $recentAddedCount = 0;
        $recentRevisedCount = 0;

        if ($canImport) {
            $topDownloadedForms = QualityFormDocument::query()
                ->where('download_count', '>', 0)
                ->orderByDesc('download_count')
                ->orderBy('filename')
                ->limit(5)
                ->get()
                ->map(fn (QualityFormDocument $document) => [
                    'name' => $document->display_filename,
                    'office' => $offices[$document->office_code ?? ''] ?? 'Unassigned',
                    'downloads' => (int) $document->download_count,
                ]);

            $recentCutoff = now()->subDays(30);
            $recentlyRevised = QualityFormDocument::with('latestFileRevision')
                ->whereHas('latestFileRevision', fn ($query) => $query->where('created_at', '>=', $recentCutoff))
                ->get()
                ->map(fn (QualityFormDocument $document) => [
                    'name' => $document->display_filename,
                    'office' => $offices[$document->office_code ?? ''] ?? 'Unassigned',
                    'type' => 'Revised',
                    'at' => $document->latestFileRevision->created_at,
                ]);

            $recentRevisedCount = $recentlyRevised->count();
            // No approval status or approval date is tracked yet, so importing a file
            // must not be counted as an approved addition.
            $recentQualityFormActivity = $recentlyRevised
                ->sortByDesc('at')
                ->take(6)
                ->values();
        }

        return view('personal.quality-forms', [
            'canImport' => $canImport,
            'zipAvailable' => class_exists(ZipArchive::class),
            'uploadLimit' => min(QualityFormImport::MAX_UPLOAD_KIB * 1024, UploadedFile::getMaxFilesize()),
            'uploadBatchSize' => $this->uploadBatchSize(min(QualityFormImport::MAX_UPLOAD_KIB * 1024, UploadedFile::getMaxFilesize())),
            'documents' => $documents,
            'downloadRequestStatuses' => $downloadRequestStatuses,
            'recentDownloadRequests' => $recentDownloadRequests,
            'downloadRequestCounts' => $downloadRequestCounts,
            'userDownloadedFileCount' => $userDownloadedFileCount,
            'downloadStatuses' => QualityFormDownloadRequest::STATUSES,
            'offices' => $offices,
            'officeFormCounts' => $officeFormCounts,
            'topDownloadedForms' => $topDownloadedForms,
            'recentQualityFormActivity' => $recentQualityFormActivity,
            'recentAddedCount' => $recentAddedCount,
            'recentRevisedCount' => $recentRevisedCount,
            'office' => $office,
            'status' => $status,
            'statuses' => QualityFormDocument::STATUSES,
            'search' => $search,
            'allDocumentCount' => QualityFormDocument::withTrashed()->count(),
            'formMetrics' => [
                'total_active' => QualityFormDocument::whereNull('status')->count(),
                'downloads' => (int) QualityFormDocument::sum('download_count'),
                'newly_approved' => null,
                'revised' => QualityFormDocument::whereHas('latestFileRevision')->count(),
                'obsolete' => QualityFormDocument::where('status', 'obsolete')->count(),
                'due_for_review' => null,
            ],
        ]);
    }

    private function uploadBatchSize(int $uploadLimit): int
    {
        $phpFileLimit = max(1, (int) ini_get('max_file_uploads'));
        $postLimit = $this->iniSizeInBytes((string) ini_get('post_max_size'));
        $postFileLimit = $postLimit > 0 && $uploadLimit > 0
            ? max(1, (int) floor(($postLimit * 0.85) / $uploadLimit))
            : QualityFormImport::MAX_FILES_PER_REQUEST;

        return min(QualityFormImport::MAX_FILES_PER_REQUEST, $phpFileLimit, $postFileLimit);
    }

    private function iniSizeInBytes(string $size): int
    {
        $size = trim($size);
        if ($size === '' || $size === '0') {
            return 0;
        }
        if (! preg_match('/^([0-9]+(?:\.[0-9]+)?)\s*([KMG]?)B?$/i', $size, $matches)) {
            return 0;
        }

        $power = match (strtoupper($matches[2] ?? '')) {
            'K' => 1,
            'M' => 2,
            'G' => 3,
            default => 0,
        };

        return (int) ((float) $matches[1] * (1024 ** $power));
    }

    public function store(Request $request, QualityFormImport $importer, QualityFormStorage $storage)
    {
        abort_unless($this->canImport($request), 403);
        if (! $storage->usesDrive()) {
            return response()->json([
                'message' => 'Google Drive is not configured. Files were not imported, and no local copy was saved.',
            ], 503);
        }
        abort_unless(class_exists(ZipArchive::class), 503);
        $validated = $request->validate([
            'office_code' => ['required', 'string', Rule::in(array_keys(config('quality_forms.offices')))],
            'files' => ['required', 'array', 'max:'.QualityFormImport::MAX_FILES_PER_REQUEST],
            'files.*' => ['required', 'file', 'extensions:doc,docx,pdf,zip', 'max:'.QualityFormImport::MAX_UPLOAD_KIB],
        ]);

        $files = $request->file('files');
        $archives = array_filter($files, fn (UploadedFile $file) => strtolower($file->getClientOriginalExtension()) === 'zip');
        if ($archives !== [] && count($files) !== 1) {
            throw ValidationException::withMessages(['files' => 'Select Word or PDF files together, or upload one ZIP by itself.']);
        }

        $office = $validated['office_code'];
        $userId = $request->user()->id;
        $destination = route('quality-forms', ['office' => $office]);
        if ($request->header('X-Quality-Forms-Progress') === '1') {
            return response()->stream(function () use ($files, $archives, $userId, $office, $importer, $destination) {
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
                    $emit(['type' => 'complete', 'summary' => $summary, 'url' => $destination]);
                } catch (ValidationException $exception) {
                    $emit(['type' => 'error', 'message' => $exception->validator->errors()->first()]);
                } catch (Throwable $exception) {
                    report($exception);
                    $emit(['type' => 'error', 'message' => 'The import stopped before all files could be sent to Google Drive.']);
                }
            }, 200, [
                'Content-Type' => 'application/x-ndjson',
                'Cache-Control' => 'no-store, no-transform',
                'X-Accel-Buffering' => 'no',
            ]);
        }

        $summary = $this->importFiles($files, $archives, $userId, $office, $importer);

        return to_route('quality-forms', ['office' => $office])->with('quality_forms_import', $summary);
    }

    private function importFiles(array $files, array $archives, int $userId, string $office, QualityFormImport $importer, ?callable $progress = null): array
    {
        if ($archives !== []) {
            return $importer->import(reset($archives), $userId, $office, $progress);
        }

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
        // Keep Edit All anchored to the supplied standard QF regardless of import order.
        $standardPath = base_path('OJT-Forms-Ready/QF-IN08-MONTHLY-OJT-STATUS-REPORT-FILLED.docx');
        $standardDocument = (clone $docs)->where('filename', 'QF-IN08-MONTHLY-OJT-STATUS-REPORT-FILLED.docx')
            ->with('latestFileRevision')->first() ?? (clone $docs)->reorder('id')->with('latestFileRevision')->first();
        $selected = $mode === 'file' && $request->filled('document')
            ? (clone $docs)->with('latestFileRevision')->find($request->integer('document'))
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
            $sourceDocument = $mode === 'all' && ! is_file($standardPath) ? $standardDocument : null;
            $sourcePath = $mode === 'all' && is_file($standardPath)
                ? $standardPath
                : ($sourceDocument === null ? $this->sharedPreviewSource($shared) : null);
            try {
                if ($sourceDocument === null) {
                    $copy = $sourcePath;
                } else {
                    $copy = $sourceDocument->localPath();
                }
                $copy ??= $branding->brandedCopy(null, $editorSettings ?: null, blankBody: true);
                $sections = $preview->sections(
                    $copy,
                    includeSharedImages: true,
                    includeDocumentFields: false,
                    imageDimensions: $this->embeddedImageDimensions($editorSettings),
                );
            } catch (Throwable $exception) {
                report($exception);
            } finally {
                if ($copy !== null && $copy !== $sourceDocument?->localPath() && is_file($copy)) {
                    unlink($copy);
                }
                if ($sourcePath !== null && $sourcePath !== $standardPath && $sourcePath !== $copy && is_file($sourcePath)) {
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

    private function previewSections(
        QualityFormDocument $document,
        ?array $settings,
        QualityFormBranding $branding,
        QualityFormPreview $preview,
        bool $includeDocumentFields,
    ): array {
        $imageDimensions = $this->embeddedImageDimensions($settings);
        if ($settings !== null) {
            foreach (['header', 'footer'] as $part) {
                if (! isset($settings[$part])) {
                    continue;
                }
                $settings[$part]['image'] = null;
                // The editor applies saved embedded-image edits in the browser. Keep
                // this source preview unmodified so a saved scale is not applied twice.
                $settings[$part]['embedded_images'] = [];
            }
        }
        if ($settings === null) {
            return $preview->sections(
                $document->localPath(),
                includeDocumentFields: $includeDocumentFields,
                imageDimensions: $imageDimensions,
            );
        }
        $copy = $branding->brandedCopy($document, $settings);
        try {
            return $preview->sections(
                $copy,
                includeSharedImages: false,
                includeDocumentFields: $includeDocumentFields,
                imageDimensions: $imageDimensions,
            );
        } finally {
            unlink($copy);
        }
    }

    private function embeddedImageDimensions(?array $settings): array
    {
        $dimensions = [];
        foreach (['header', 'footer'] as $part) {
            foreach ($settings[$part]['embedded_images'] ?? [] as $hash => $edit) {
                $width = (int) ($edit['base_width'] ?? 0);
                $height = (int) ($edit['base_height'] ?? 0);
                if (preg_match('/^[a-f0-9]{64}$/D', (string) $hash) && $width > 0 && $height > 0) {
                    $dimensions[$hash] = [$width, $height];
                }
            }
        }

        return $dimensions;
    }

    public function previewWord(Request $request, QualityFormDocument $document, QualityFormBranding $branding)
    {
        abort_unless($this->canImport($request), 403);
        abort_unless(strtolower(pathinfo($document->filename, PATHINFO_EXTENSION)) === 'docx', 422);

        $path = $branding->effectivePath($document);
        abort_unless(is_file($path), 404);

        return response()->file($path, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ])->deleteFileAfterSend(QualityFormTemplate::effectiveSettings(
            QualityFormTemplate::current(), QualityFormTemplate::current($document->id), $document->id
        ) !== null);
    }

    public function previewSharedDraft(Request $request, QualityFormBranding $branding)
    {
        abort_unless($this->canImport($request), 403);
        abort_unless($request->input('mode') === 'all', 422);
        [$settings, $uploads, $documentId] = $this->templateSettings($request);
        $standardPath = base_path('OJT-Forms-Ready/QF-IN08-MONTHLY-OJT-STATUS-REPORT-FILLED.docx');
        $sample = QualityFormDocument::with('latestFileRevision')->where('filename', 'like', '%.docx')
            ->where('filename', 'QF-IN08-MONTHLY-OJT-STATUS-REPORT-FILLED.docx')
            ->first();
        $sample ??= QualityFormDocument::with('latestFileRevision')->where('filename', 'like', '%.docx')
            ->orderBy('id')->first();
        $sourcePath = is_file($standardPath) ? $standardPath : $sample?->localPath();
        if ($sourcePath === null) {
            $sourcePath = $this->sharedPreviewSource(QualityFormTemplate::current());
        }
        try {
            if ($sourcePath !== null || $sample === null) {
                $copy = $branding->brandedCopy(null, $settings, $uploads, blankBody: true, sourcePath: $sourcePath);
            } else {
                foreach (['header', 'footer'] as $part) {
                    if (isset($settings[$part])) {
                        $settings[$part]['existing_content_only'] = true;
                    }
                }
                $copy = $branding->brandedCopy($sample, $settings, $uploads, blankBody: true);
            }
        } finally {
            if ($sourcePath !== null && $sourcePath !== $standardPath && $sourcePath !== $sample?->localPath() && is_file($sourcePath)) {
                unlink($sourcePath);
            }
        }
        return $this->previewFile($copy)->deleteFileAfterSend();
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

        $message = $documentId ? 'Settings saved for the selected form.' : 'Shared header and footer settings saved.';
        if ($request->expectsJson()) {
            return response()->json([
                'message' => $message,
                'mode' => $documentId ? 'file' : 'all',
                'document' => $documentId,
            ]);
        }

        return to_route('quality-forms.template', $documentId ? ['mode' => 'file', 'document' => $documentId] : [])
            ->with('quality_forms_template', $message);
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
                $hasBaseWidth = is_array($edit) && array_key_exists('base_width', $edit);
                $hasBaseHeight = is_array($edit) && array_key_exists('base_height', $edit);
                if (! preg_match('/^[a-f0-9]{64}$/D', (string) $hash) || ! is_array($edit)
                    || (! ($edit['removed'] ?? false)
                        && (! is_numeric($edit['x'] ?? null) || ! is_numeric($edit['y'] ?? null)
                            || $edit['x'] < 0 || $edit['x'] > 100 || $edit['y'] < 0 || $edit['y'] > 100
                            || $hasBaseWidth !== $hasBaseHeight
                            || ($hasBaseWidth && (! is_numeric($edit['base_width']) || ! is_numeric($edit['base_height'])
                                || $edit['base_width'] < 1 || $edit['base_width'] > 5943600
                                || $edit['base_height'] < 1 || $edit['base_height'] > 5943600))))) {
                    throw ValidationException::withMessages([$key => 'An embedded image has an invalid position.']);
                }
                $scale = $edit['scale'] ?? 100;
                if (! is_numeric($scale) || $scale < 25 || $scale > 200) {
                    throw ValidationException::withMessages([$key => 'Set the embedded logo size between 25% and 200%.']);
                }
                $embeddedChanges[$part][$hash] = ($edit['removed'] ?? false)
                    ? ['removed' => true]
                    : [
                        'x' => (float) $edit['x'],
                        'y' => (float) $edit['y'],
                        'scale' => (float) $scale,
                        'positioned' => filter_var($edit['positioned'] ?? false, FILTER_VALIDATE_BOOLEAN),
                        ...($hasBaseWidth ? [
                            'base_width' => (int) $edit['base_width'],
                            'base_height' => (int) $edit['base_height'],
                        ] : []),
                    ];
            }
        }
        $documentId = $validated['mode'] === 'file' ? (int) $validated['document'] : null;
        $shared = QualityFormTemplate::current();
        $fileTemplate = $documentId ? QualityFormTemplate::current($documentId) : null;
        $previous = $documentId
            ? QualityFormTemplate::effectiveSettings($shared, $fileTemplate, $documentId) ?? []
            : $shared?->settings ?? [];
        $parts = $documentId ? array_keys(array_filter($validated['parts'] ?? [])) : ['header', 'footer'];
        $settings = [];
        if ($documentId && in_array('footer', $parts, true)) {
            $settings['document_fields'][$documentId] = array_replace(
                $fileTemplate?->settings['document_fields'][$documentId] ?? [],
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

    public function download(Request $request, QualityFormDocument $document, QualityFormBranding $branding)
    {
        $this->authorizeDownload($request, $document);
        $effective = $branding->effectivePath($document);
        abort_unless(is_file($effective), 404);
        $temporary = strtolower(pathinfo($document->filename, PATHINFO_EXTENSION)) === 'docx'
            && QualityFormTemplate::effectiveSettings(
                QualityFormTemplate::current(), QualityFormTemplate::current($document->id), $document->id
            ) !== null;
        $document->increment('download_count');
        $this->recordUserDownload($request, $document);

        $headers = [
            'Content-Type' => 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ];
        return response()->download($effective, $document->filename, $headers)->deleteFileAfterSend($temporary);
    }

    public function downloadWord(Request $request, QualityFormDocument $document, QualityFormPdfToWord $converter)
    {
        $this->authorizeDownload($request, $document);
        abort_unless(strtolower(pathinfo($document->filename, PATHINFO_EXTENSION)) === 'pdf', 422);
        $path = $document->localPath();
        abort_unless(is_file($path), 404);

        $word = $converter->convert($path);
        $document->increment('download_count');
        $this->recordUserDownload($request, $document);
        $filename = pathinfo($document->filename, PATHINFO_FILENAME).'.docx';

        return response()->download($word, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ])->deleteFileAfterSend();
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
        $locations = collect([$document->storage_path])
            ->merge($document->latestFileRevision()->pluck('storage_path'))
            ->merge(DB::connection('qams_warehouse')->table('quality_form_document_catalog')
                ->where('document_id', $document->id)
                ->get(['drive_file_id', 'current_drive_file_id', 'branded_drive_file_id'])
                ->flatMap(fn ($entry) => collect([$entry->drive_file_id, $entry->current_drive_file_id, $entry->branded_drive_file_id])
                    ->filter(fn ($id) => is_string($id) && $id !== '')
                    ->map(fn ($id) => str_starts_with($id, 'drive:') ? $id : 'drive:'.$id)))
            ->filter(fn ($location) => is_string($location) && $location !== '')
            ->unique()
            ->values();

        try {
            foreach ($locations as $location) {
                $storage->discard($location);
            }
            DB::transaction(function () use ($document, $storage) {
                $document->delete();
                $storage->syncCatalog($document);
            });
        } catch (Throwable $exception) {
            report($exception);
            if ($request->expectsJson()) {
                return response()->json(['message' => 'The form could not be fully deleted from Google Drive and the library.'], 502);
            }
            throw $exception;
        }

        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'The form was moved to Google Drive trash and soft-deleted from the library.',
                'redirect' => route('quality-forms', $request->only('office', 'status', 'search')),
            ]);
        }

        return to_route('quality-forms', $request->only('office', 'status', 'search'))
            ->with('quality_forms_deleted', 'Form moved to Google Drive trash and removed from the active library.');
    }

    public function destroyAll(Request $request, QualityFormStorage $storage)
    {
        abort_unless($this->canImport($request), 403);

        $documents = QualityFormDocument::withTrashed()->with('latestFileRevision')->get();
        $catalog = DB::connection('qams_warehouse')->table('quality_form_document_catalog')
            ->get(['drive_file_id', 'current_drive_file_id', 'branded_drive_file_id']);
        $locations = $documents->pluck('storage_path')
            ->merge(DB::table('quality_form_file_revisions')
                ->whereIn('quality_form_document_id', $documents->modelKeys())
                ->pluck('storage_path'))
            ->merge($catalog->flatMap(fn ($entry) => collect([
            $entry->drive_file_id,
            $entry->current_drive_file_id,
            $entry->branded_drive_file_id,
        ])->filter(fn ($id) => is_string($id) && $id !== '')
            ->map(fn ($id) => str_starts_with($id, 'drive:') ? $id : 'drive:'.$id)))
            ->filter(fn ($location) => is_string($location) && $location !== '')
            ->unique()
            ->values();

        try {
            foreach ($locations as $location) {
                if ($storage->driveId($location) !== null) {
                    $storage->discard($location);
                } else {
                    Storage::disk('local')->delete($location);
                }
            }

            DB::connection('qams_warehouse')->transaction(function () {
                DB::connection('qams_warehouse')->table('quality_form_document_catalog')->delete();
            });
            DB::transaction(function () use ($documents) {
                foreach ($documents as $document) {
                    $document->forceDelete();
                }
            });
        } catch (Throwable $exception) {
            report($exception);
            $message = 'Quality Forms could not all be removed from Google Drive and the databases. Some Google Drive files may already be in trash; retry to finish cleanup.';

            if ($request->expectsJson()) {
                return response()->json(['message' => $message], 502);
            }

            throw $exception;
        }

        $message = sprintf(
            '%s Quality Form record(s) were permanently removed from the databases; their Google Drive files were moved to trash.',
            number_format($documents->count())
        );

        if ($request->expectsJson()) {
            return response()->json(['message' => $message, 'redirect' => route('quality-forms')]);
        }

        return to_route('quality-forms')->with('quality_forms_deleted', $message);
    }

    private function canImport(Request $request): bool
    {
        return $request->user()->canImportQualityForms();
    }

    private function authorizeDownload(Request $request, QualityFormDocument $document): void
    {
        if ($request->user()->canManageQualityForms()) {
            return;
        }

        abort_unless(QualityFormDownloadRequest::query()
            ->where('user_id', $request->user()->id)
            ->where('quality_form_document_id', $document->id)
            ->where('status', 'approved')
            ->exists(), 403, 'DIO approval is required before downloading this form.');
    }

    private function recordUserDownload(Request $request, QualityFormDocument $document): void
    {
        if ($request->user()->canManageQualityForms()) {
            return;
        }

        QualityFormDownloadRequest::query()
            ->where('user_id', $request->user()->id)
            ->where('quality_form_document_id', $document->id)
            ->where('status', 'approved')
            ->increment('download_count');
    }
}
