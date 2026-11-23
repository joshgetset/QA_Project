<?php

namespace App\Services;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

class QualityFormPdfPreview
{
    public function convert(string $source): ?string
    {
        $binary = config('quality_forms.office_binary');
        if (!is_string($binary) || !is_file($binary)) {
            return null;
        }

        $workspace = sys_get_temp_dir().DIRECTORY_SEPARATOR.'qams-word-'.Str::uuid();
        $output = null;
        try {
            File::makeDirectory($workspace, 0700);
            $input = $workspace.DIRECTORY_SEPARATOR.'form.docx';
            if (!copy($source, $input)) {
                return null;
            }
            $profile = str_replace('\\', '/', $workspace.DIRECTORY_SEPARATOR.'profile');
            $uri = (str_starts_with($profile, '/') ? 'file://' : 'file:///')
                .str_replace('%3A', ':', implode('/', array_map('rawurlencode', explode('/', $profile))));
            $process = new Process([
                $binary, '-env:UserInstallation='.$uri, '--headless',
                '--convert-to', 'pdf:writer_pdf_Export', '--outdir', $workspace, $input,
            ], $workspace, timeout: 25);
            if ($process->run() !== 0) {
                return null;
            }
            $pdf = $workspace.DIRECTORY_SEPARATOR.'form.pdf';
            if (!is_file($pdf) || file_get_contents($pdf, false, null, 0, 5) !== '%PDF-') {
                return null;
            }
            $output = tempnam(sys_get_temp_dir(), 'qams-pdf-');
            if ($output === false || !copy($pdf, $output)) {
                if ($output) {
                    unlink($output);
                }
                return null;
            }

            return $output;
        } catch (\Throwable $exception) {
            if ($output && is_file($output)) {
                unlink($output);
            }
            report($exception);

            return null;
        } finally {
            File::deleteDirectory($workspace);
        }
    }
}
