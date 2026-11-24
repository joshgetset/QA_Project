<?php

use App\Models\QualityFormDocument;
use App\Jobs\PrepareQualityFormPreview;
use App\Services\CesWarehouseSynchronizer;
use App\Services\GadWarehouseSynchronizer;
use App\Services\HrmisWarehouseSynchronizer;
use App\Services\QualityFormBranding;
use App\Services\QualityFormPdfPreview;
use App\Services\QualityFormStorage;
use Illuminate\Foundation\Console\ClosureCommand;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\URL;

Artisan::command('quality-forms:authorize-drive {--embedded : Use the embedded Google Picker}', function () {
    $required = [
        'quality_forms.drive.folder_id' => 'QUALITY_FORMS_DRIVE_FOLDER_ID',
        'services.google.client_id' => 'GOOGLE_CLIENT_ID',
        'services.google.client_secret' => 'GOOGLE_CLIENT_SECRET',
    ];
    if ($this->option('embedded')) {
        $required['quality_forms.drive.project_number'] = 'QUALITY_FORMS_DRIVE_PROJECT_NUMBER';
        $required['quality_forms.drive.picker_key'] = 'QUALITY_FORMS_DRIVE_PICKER_KEY';
    }
    foreach ($required as $key => $variable) {
        if (! config($key)) {
            $this->error("Set {$variable} in the server environment before authorizing Drive.");

            return 1;
        }
    }

    $this->line('Authorized Google OAuth redirect URI: '.route('quality-forms.drive-setup.callback'));
    $this->line('Open this private setup link within 20 minutes while signed in to QAMS:');
    $this->line(URL::temporarySignedRoute('quality-forms.drive-setup', now()->addMinutes(20),
        $this->option('embedded') ? ['embedded' => 1] : []));

    return 0;
})->purpose('Create a one-time setup link for Quality Forms Google Drive storage');

Artisan::command('quality-forms:prepare-previews {--drive-only}', function (QualityFormPdfPreview $renderer, QualityFormBranding $branding) {
    $ready = 0;
    $failed = 0;
    $pdfs = 0;

    $driveOnly = $this->option('drive-only');
    QualityFormDocument::with('latestFileRevision')
        ->chunkById(12, function ($documents) use ($driveOnly, $renderer, $branding, &$ready, &$failed, &$pdfs) {
        if ($driveOnly) {
            $documents = $documents->filter(fn (QualityFormDocument $document) => $document->usesDrivePdfPreview());
        }
        $previews = $renderer->prepareDocuments($documents, $branding);
        foreach ($documents as $document) {
            $extension = strtolower(pathinfo($document->filename, PATHINFO_EXTENSION));
            if (isset($previews[$document->id])) {
                if ($extension === 'pdf') {
                    $pdfs++;
                } else {
                    $ready++;
                }
                continue;
            }
            $failed++;
            $this->warn("Preview unavailable for {$document->filename} (ID {$document->id}).");
        }
        $this->line("Checked ".($ready + $pdfs + $failed)." forms.");
    });

    $this->info("{$ready} Word previews ready, {$pdfs} PDFs served directly, {$failed} unavailable.");

    return $failed ? 1 : 0;
})->purpose('Generate layout previews for all current Quality Forms');

Artisan::command('quality-forms:queue-previews', function (QualityFormPdfPreview $renderer) {
    QualityFormDocument::with('latestFileRevision')->chunkById(50, function ($documents) use ($renderer) {
        foreach ($documents as $document) {
            if ($document->usesDrivePdfPreview() && $renderer->drivePreviewId($document) === null) {
                PrepareQualityFormPreview::dispatch($document->id);
            }
        }
    });
})->purpose('Queue missing and outdated Drive previews');

Schedule::command('quality-forms:queue-previews')->everyMinute()->withoutOverlapping(5);

Artisan::command('quality-forms:number-drive-folders', function (QualityFormStorage $storage) {
    $failed = 0;
    $matched = 0;
    foreach (config('quality_forms.offices') as $code => $label) {
        try {
            if ($storage->renameOfficeFolder((string) $code) !== null) {
                $matched++;
                $this->line("Verified {$code} {$label}.");
            }
        } catch (\Throwable $exception) {
            report($exception);
            $this->warn("Could not update {$code} {$label}.");
            $failed++;
        }
    }
    $this->info("{$matched} existing folders verified, {$failed} errors.");

    return $failed ? 1 : 0;
})->purpose('Apply Owning Office numbering to existing Quality Forms folders in Drive');

Artisan::command('inspire', function () {
    /** @var ClosureCommand $this */
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('qams:warehouse:create', function () {
    $database = config('database.connections.qams_warehouse.database');
    if (! is_string($database) || ! preg_match('/^[A-Za-z0-9_]+$/D', $database)) {
        throw new RuntimeException('QAMS warehouse database name contains unsupported characters.');
    }

    DB::connection('qams_warehouse_admin')->statement(
        "CREATE DATABASE IF NOT EXISTS `$database` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
    );
    $this->info("Warehouse database `$database` is ready.");
})->purpose('Create the QAMS warehouse database if it does not exist');

Artisan::command('ces:sync-warehouse', function (CesWarehouseSynchronizer $synchronizer) {
    $results = $synchronizer->sync();
    $this->info('CES student-level warehouse data refreshed for '.count($results).' campuses.');
})->purpose('ETL student-level CES source data into the QAMS warehouse');

Artisan::command('hrmis:sync-warehouse', function (HrmisWarehouseSynchronizer $synchronizer) {
    $result = $synchronizer->sync();
    $this->info(
        'HRMIS warehouse refreshed: '.$result['employees_loaded'].' employees across '
        .$result['source_campuses'].' source campus IDs.'
    );
})->purpose('Stage HRMIS records and ETL employee snapshots into the QAMS warehouse');

Artisan::command('gad:sync-warehouse', function (GadWarehouseSynchronizer $synchronizer) {
    $counts = $synchronizer->sync();
    $this->info('GAD warehouse refreshed: '.json_encode($counts, JSON_THROW_ON_ERROR));
})->purpose('Fetch the GAD source API snapshot and publish validated warehouse facts');
