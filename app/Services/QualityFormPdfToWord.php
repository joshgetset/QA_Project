<?php

namespace App\Services;

use RuntimeException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

class QualityFormPdfToWord
{
    public function convert(string $source): string
    {
        $python = config('quality_forms.pdf_to_word_python');
        abort_unless(is_string($python) && is_file($python), 503, 'The PDF-to-Word converter is unavailable.');

        $output = tempnam(sys_get_temp_dir(), 'qams-docx-');
        if ($output === false) {
            throw new RuntimeException('Unable to create the Quality Forms Word download.');
        }

        $converted = false;
        try {
            $process = new Process([
                $python, base_path('scripts/quality-form-pdf-to-word.py'), $source, $output,
            ], timeout: 75);
            $exitCode = $process->run();
            abort_if($exitCode === 3, 422, 'This PDF contains pages without selectable text. Run OCR before converting it to an editable Word file.');

            clearstatcache(true, $output);
            abort_unless($exitCode === 0 && filesize($output) > 0, 422, 'This PDF could not be converted to an editable Word file.');
            $converted = true;

            return $output;
        } catch (ProcessTimedOutException) {
            abort(504, 'The PDF took too long to convert to Word.');
        } finally {
            if (! $converted) {
                unlink($output);
            }
        }
    }
}
