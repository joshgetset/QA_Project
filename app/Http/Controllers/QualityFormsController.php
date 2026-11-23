<?php

namespace App\Http\Controllers;

use App\Models\QualityFormDocument;
use App\Models\QualityFormTemplate;
use App\Services\QualityFormBranding;
use App\Services\QualityFormImport;
use App\Services\QualityFormPdfPreview;
use App\Services\QualityFormPreview;
use App\Services\QualityFormWordEditor;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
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

        return view('personal.quality-forms', [
            'canImport' => $canImport,
            'zipAvailable' => class_exists(ZipArchive::class),
            'uploadLimit' => min(QualityFormImport::MAX_UPLOAD_KIB * 1024, UploadedFile::getMaxFilesize()),
            'documents' => $canImport ? QualityFormDocument::latest()->orderByDesc('id')
                ->when($office !== null, fn ($query) => $query->where('office_code', $office))
                ->paginate(25)->withQueryString() : null,
            'offices' => $offices,
            'office' => $office,
        ]);
    }

    public function store(Request $request, QualityFormImport $importer)
    {
        abort_unless($this->canImport($request), 403);
        abort_unless(class_exists(ZipArchive::class), 503);
        $validated = $request->validate([
            'office_code' => ['required', 'string', Rule::in(array_keys(config('quality_forms.offices')))],
            'files' => ['required', 'array', 'max:20'],
            'files.*' => ['required', 'file', 'extensions:doc,docx,zip', 'max:'.QualityFormImport::MAX_UPLOAD_KIB],
        ]);

        $files = $request->file('files');
        $archives = array_filter($files, fn (UploadedFile $file) => strtolower($file->getClientOriginalExtension()) === 'zip');
        if ($archives !== [] && count($files) !== 1) {
            throw ValidationException::withMessages(['files' => 'Select Word files together, or upload one ZIP by itself.']);
        }

        $userId = $request->user()->id;
        $office = $validated['office_code'];
        if ($archives !== []) {
            $summary = $importer->import(reset($archives), $userId, $office);
        } else {
            $summary = ['imported' => 0, 'duplicates' => 0, 'skipped' => 0, 'failed' => 0];
            foreach ($files as $file) {
                try {
                    $result = $importer->importWordFile($file, $userId, $office);
                } catch (Throwable $exception) {
                    report($exception);
                    $result = 'failed';
                }
                $summary[$result]++;
            }
        }

        return to_route('quality-forms', ['office' => $office])->with('quality_forms_import', $summary);
    }

    public function template(Request $request, QualityFormBranding $branding, QualityFormPreview $preview)
    {
        abort_unless($this->canImport($request), 403);

        $template = QualityFormTemplate::current();
        $documents = QualityFormDocument::where('filename', 'like', '%.docx')->orderBy('filename')->get(['id', 'filename', 'storage_path']);
        $selected = $documents->firstWhere('id', $request->integer('document')) ?? $documents->first();
        $sections = null;
        $disk = Storage::disk('local');
        if ($selected !== null) {
            try {
                $sections = $this->previewSections($selected, $template?->settings, $branding, $preview);
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        $publishedImages = [];
        foreach (['header', 'footer'] as $part) {
            $image = $template?->settings[$part]['image'] ?? null;
            if ($image && $disk->exists($image['path'])) {
                $format = $image['extension'] === 'png' ? 'png' : 'jpeg';
                $publishedImages[$part] = 'data:image/'.$format.';base64,'.base64_encode($disk->get($image['path']));
            }
        }

        return view('personal.quality-forms-template', [
            'template' => $template,
            'documents' => $documents,
            'selected' => $selected,
            'sections' => $sections,
            'publishedImages' => $publishedImages,
        ]);
    }

    public function preview(Request $request, QualityFormDocument $document, QualityFormPdfPreview $pdf)
    {
        abort_unless($this->canImport($request), 403);
        abort_unless(strtolower(pathinfo($document->filename, PATHINFO_EXTENSION)) === 'docx', 422);
        abort_unless(Storage::disk('local')->exists($document->currentStoragePath()), 404);
        $path = Storage::disk('local')->path($document->currentStoragePath());
        if ($request->boolean('layout') && ($converted = $pdf->convert($path))) {
            return response()->file($converted, [
                'Content-Type' => 'application/pdf',
                'Cache-Control' => 'private, no-store',
                'X-Content-Type-Options' => 'nosniff',
            ])->deleteFileAfterSend();
        }
        return $this->previewFile($path, temporary: false);
    }

    public function previewDraft(Request $request, QualityFormDocument $document, QualityFormBranding $branding)
    {
        abort_unless($this->canImport($request), 403);
        abort_unless(strtolower(pathinfo($document->filename, PATHINFO_EXTENSION)) === 'docx', 422);
        abort_unless(Storage::disk('local')->exists($document->currentStoragePath()), 404);
        [$settings, $uploads] = $this->templateSettings($request, $document->id);

        return $this->previewFile($branding->brandedCopy($document, $settings, $uploads));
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

    private function previewSections(
        QualityFormDocument $document,
        ?array $settings,
        QualityFormBranding $branding,
        QualityFormPreview $preview,
    ): array {
        if ($settings !== null) {
            foreach (['header', 'footer'] as $part) {
                // The editor restores positions interactively from the original image slots.
                $settings[$part]['image'] = null;
                $settings[$part]['embedded_images'] = array_filter(
                    $settings[$part]['embedded_images'] ?? [],
                    fn (array $edit): bool => ! empty($edit['removed'])
                );
            }
        }
        $copy = $branding->brandedCopy($document, $settings);
        try {
            return $preview->sections($copy, includeSharedImages: false);
        } finally {
            unlink($copy);
        }
    }

    public function publishTemplate(Request $request)
    {
        abort_unless($this->canImport($request), 403);
        [$settings, $uploads] = $this->templateSettings($request);

        $disk = Storage::disk('local');
        foreach ($uploads as $part => $file) {
            $path = $settings[$part]['image']['path'];
            abort_unless($disk->putFileAs(dirname($path), $file, basename($path), ['visibility' => 'private']), 500);
        }

        QualityFormTemplate::create([
            'settings' => $settings,
            'created_by' => $request->user()->id,
        ]);

        return to_route('quality-forms.template', $request->only('document'))
            ->with('quality_forms_template', 'Header and footer template saved.');
    }

    private function templateSettings(Request $request, ?int $previewDocumentId = null): array
    {
        $rules = [
            'document' => ['required_with:footer_fields', 'nullable', 'integer', Rule::exists('quality_form_documents', 'id')->whereNull('deleted_at')],
            'footer_fields' => ['sometimes', 'array:code,revision,date'],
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
                $embeddedChanges[$part][$hash] = ($edit['removed'] ?? false)
                    ? ['removed' => true]
                    : ['x' => (float) $edit['x'], 'y' => (float) $edit['y']];
            }
        }
        $previous = QualityFormTemplate::current()?->settings ?? [];
        $settings = ['document_fields' => $previous['document_fields'] ?? []];
        if (! empty($validated['footer_fields'])) {
            $documentId = $previewDocumentId ?? (int) $validated['document'];
            $settings['document_fields'][$documentId] = array_replace(
                $settings['document_fields'][$documentId] ?? [],
                array_map(fn ($value) => $value ?? '', $validated['footer_fields'])
            );
        }
        $uploads = [];
        foreach (['header', 'footer'] as $part) {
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
            }
            $settings[$part]['image'] = $image;
            $settings[$part]['embedded_images'] = array_replace(
                $previous[$part]['embedded_images'] ?? [],
                $embeddedChanges[$part] ?? []
            );
        }

        return [$settings, $uploads];
    }

    public function editFile(Request $request, QualityFormDocument $document, QualityFormWordEditor $editor)
    {
        abort_unless($this->canImport($request), 403);
        abort_unless(extension_loaded('zip') && strtolower(pathinfo($document->filename, PATHINFO_EXTENSION)) === 'docx', 422, 'Editing requires a .docx file.');
        $disk = Storage::disk('local');
        abort_unless($disk->exists($document->currentStoragePath()), 404);

        $response = $this->previewFile($editor->copyDocument($document));
        $response->headers->set('X-Quality-Form-Revision', (string) ($document->latestFileRevision?->id ?? 0));

        return $response;
    }

    public function saveFile(Request $request, QualityFormDocument $document, QualityFormWordEditor $editor)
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
            $revision = DB::transaction(function () use ($document, $request, $editor, $data, $disk, $path, &$written) {
                $locked = QualityFormDocument::query()->lockForUpdate()->findOrFail($document->id);
                abort_if((int) $data['base_revision'] !== ($locked->latestFileRevision?->id ?? 0), 409, 'A newer revision was saved. Reopen the file before editing it again.');
                abort_unless($disk->exists($locked->currentStoragePath()), 404);
                $temporary = $editor->copyDocument($locked, $data['paragraphs']);
                $stream = null;
                try {
                    $stream = fopen($temporary, 'rb');
                    abort_unless($stream, 500, 'The Word revision could not be saved.');
                    $written = true;
                    abort_unless($disk->put($path, $stream, ['visibility' => 'private']), 500, 'The Word revision could not be saved.');

                    return $locked->latestFileRevision()->create(['saved_by' => $request->user()->getAuthIdentifier(), 'storage_path' => $path]);
                } finally {
                    if (is_resource($stream)) {
                        fclose($stream);
                    }
                    unlink($temporary);
                }
            });
        } catch (\Throwable $exception) {
            if ($written) {
                $disk->delete($path);
            }
            throw $exception;
        }

        return response()->json(['revision' => $revision->id]);
    }

    public function download(Request $request, QualityFormDocument $document)
    {
        abort_unless($this->canImport($request), 403);
        $disk = Storage::disk('local');
        $path = $document->currentStoragePath();
        abort_unless($disk->exists($path), 404);

        $headers = [
            'Content-Type' => 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ];
        return $disk->download($path, $document->filename, $headers);
    }

    public function destroy(Request $request, QualityFormDocument $document)
    {
        abort_unless($this->canImport($request), 403);
        $document->delete();

        return to_route('quality-forms', $request->only('office'))
            ->with('quality_forms_deleted', 'Form removed from the library.');
    }

    private function canImport(Request $request): bool
    {
        $email = strtolower((string) $request->user()->email);
        $domain = config('quality_forms.importer_domain');

        return in_array($email, config('quality_forms.importers'), true)
            || ($domain !== '' && str_ends_with($email, '@'.$domain));
    }
}
