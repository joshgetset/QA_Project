<?php

namespace App\Services;

use App\Models\QualityFormDocument;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use ZipArchive;

class QualityFormWordEditor
{
    public const FONTS = ['Aptos', 'Arial', 'Calibri', 'Cambria', 'Courier New', 'Georgia', 'Times New Roman', 'Verdana'];

    private const WORD = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';

    public function copyDocument(QualityFormDocument $document, ?array $changes = null): string
    {
        return $this->copy(Storage::disk('local')->path($document->currentStoragePath()), $changes);
    }

    public function copy(string $source, ?array $changes = null): string
    {
        $path = tempnam(sys_get_temp_dir(), 'qf-word-');
        $package = new ZipArchive;
        $opened = false;

        try {
            $opened = $path !== false && copy($source, $path) && $package->open($path) === true;
            abort_unless($opened, 422, 'This Word file could not be opened.');
            $document = new DOMDocument;
            $xml = $package->getFromName('word/document.xml', 12000001);
            abort_unless($xml && strlen($xml) <= 12000000 && @$document->loadXML($xml, LIBXML_NONET) && !$document->doctype, 422, 'This Word document could not be read.');
            $xpath = new DOMXPath($document);
            $xpath->registerNamespace('w', self::WORD);
            $paragraphs = $this->paragraphs($xpath);

            if ($changes === null) {
                $id = 0;
                foreach ($xpath->query('//w:bookmarkStart/@w:id') as $attribute) {
                    $id = max($id, (int) $attribute->value);
                }
                foreach ($paragraphs as $index => $paragraph) {
                    $runs = iterator_to_array($xpath->query('w:r', $paragraph));
                    $this->mark($paragraph, $runs[0] ?? null, 'QamsBody_'.$index, ++$id);
                    foreach ($runs as $number => $run) {
                        $this->mark($paragraph, $run, "QamsRun_{$index}_$number", ++$id);
                    }
                }
            } else {
                $originalRuns = [];
                foreach ($paragraphs as $index => $paragraph) {
                    $originalRuns[$index] = array_map(
                        fn ($run) => $xpath->query('w:rPr', $run)->item(0)?->cloneNode(true),
                        iterator_to_array($xpath->query('w:r', $paragraph)),
                    );
                }
                foreach ($changes as $change) {
                    $index = $change['index'];
                    $paragraph = $paragraphs[$index] ?? null;
                    if (!$paragraph) {
                        throw ValidationException::withMessages(['paragraphs' => 'This part of the document cannot be edited.']);
                    }
                    if (!empty($change['remove'])) {
                        $parent = $paragraph->parentNode;
                        if ($parent->localName === 'tc' && $xpath->query('w:p', $parent)->length === 1) {
                            $this->replace($xpath, $paragraph, ['segments' => []], $originalRuns, $index);
                        } else {
                            $parent->removeChild($paragraph);
                        }
                        continue;
                    }
                    $properties = $xpath->query('w:pPr', $paragraph)->item(0)?->cloneNode(true);
                    $this->replace($xpath, $paragraph, $change, $originalRuns, $index);
                    foreach ($change['following'] ?? [] as $following) {
                        $next = $this->element($paragraph, 'p');
                        if ($properties) {
                            $next->appendChild($properties->cloneNode(true));
                        }
                        $paragraph->parentNode->insertBefore($next, $paragraph->nextSibling);
                        $this->replace($xpath, $next, $following, $originalRuns, $index);
                        $paragraph = $next;
                    }
                }
            }

            abort_unless($package->addFromString('word/document.xml', $document->saveXML()), 500);
            $closed = $package->close();
            $opened = false;
            abort_unless($closed, 500);

            return $path;
        } catch (\Throwable $exception) {
            if ($opened) {
                $package->close();
            }
            if ($path !== false) {
                @unlink($path);
            }
            throw $exception;
        }
    }

    private function paragraphs(DOMXPath $xpath): array
    {
        return iterator_to_array($xpath->query(
            '/w:document/w:body//w:p[
                not(ancestor::w:drawing | ancestor::w:txbxContent | ancestor::w:sdt | ancestor::w:ins | ancestor::w:del)
                and not(w:pPr/w:sectPr | w:r/w:br[@w:type and @w:type != "textWrapping"])
                and not(*[not(self::w:pPr or self::w:r)])
                and not(w:r/*[not(self::w:rPr or self::w:t or self::w:br or self::w:tab or self::w:cr or self::w:lastRenderedPageBreak)])
            ]'
        ));
    }

    private function mark(DOMElement $paragraph, ?DOMElement $before, string $name, int $id): void
    {
        $start = $this->element($paragraph, 'bookmarkStart', ['id' => $id, 'name' => $name]);
        $end = $this->element($paragraph, 'bookmarkEnd', ['id' => $id]);
        $paragraph->insertBefore($start, $before);
        $paragraph->insertBefore($end, $before);
    }

    private function replace(DOMXPath $xpath, DOMElement $paragraph, array $change, array $originalRuns, int $index): void
    {
        foreach ($xpath->query('w:r', $paragraph) as $run) {
            $paragraph->removeChild($run);
        }
        if (isset($change['align'])) {
            $properties = $xpath->query('w:pPr', $paragraph)->item(0) ?? $paragraph->prependChild($this->element($paragraph, 'pPr'));
            $this->property($xpath, $properties, 'jc', $change['align']);
        }
        foreach ($change['segments'] as $segment) {
            $value = $segment['text'] ?? '';
            if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $value)) {
                throw ValidationException::withMessages(['paragraphs' => 'The text contains an unsupported control character.']);
            }
            $run = $this->element($paragraph, 'r');
            $source = $originalRuns[$segment['origin'] ?? $index][$segment['run'] ?? -1] ?? null;
            $properties = $source?->cloneNode(true) ?? $this->element($paragraph, 'rPr');
            if (isset($segment['font'])) {
                $previous = $xpath->query('w:rFonts', $properties)->item(0);
                $font = $this->element($properties, 'rFonts', array_fill_keys(['ascii', 'hAnsi', 'eastAsia', 'cs'], $segment['font']));
                if ($previous) {
                    $properties->replaceChild($font, $previous);
                } else {
                    $style = $xpath->query('w:rStyle', $properties)->item(0);
                    $properties->insertBefore($font, $style ? $style->nextSibling : $properties->firstChild);
                }
            }
            foreach (['bold' => 'b', 'italic' => 'i', 'underline' => 'u', 'size' => 'sz', 'color' => 'color'] as $field => $name) {
                if (isset($segment[$field])) {
                    $val = match ($field) {
                        'bold', 'italic' => $segment[$field] ? '1' : '0',
                        'underline' => $segment[$field] ? 'single' : 'none',
                        default => $segment[$field],
                    };
                    $this->property($xpath, $properties, $name, $val);
                }
            }
            if ($properties->hasChildNodes()) {
                $run->appendChild($properties);
            }
            foreach (preg_split('/(\n|\t)/', $value, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) as $text) {
                $node = $this->element($run, match ($text) {
                    "\n" => 'br',
                    "\t" => 'tab',
                    default => 't',
                });
                if ($node->localName === 't') {
                    $node->setAttributeNS('http://www.w3.org/XML/1998/namespace', 'xml:space', 'preserve');
                    $node->appendChild($paragraph->ownerDocument->createTextNode($text));
                }
                $run->appendChild($node);
            }
            $paragraph->appendChild($run);
        }
    }

    private function property(DOMXPath $xpath, DOMElement $properties, string $name, string|int $value): void
    {
        foreach ($xpath->query("w:$name", $properties) as $old) {
            $properties->removeChild($old);
        }
        $following = $name === 'jc'
            ? 'w:textDirection | w:textAlignment | w:textboxTightWrap | w:outlineLvl | w:divId | w:cnfStyle | w:rPr | w:pPrChange'
            : 'w:rPrChange';
        $properties->insertBefore($this->element($properties, $name, ['val' => $value]), $xpath->query($following, $properties)->item(0));
    }

    private function element(DOMElement $context, string $name, array $attributes = []): DOMElement
    {
        $node = $context->ownerDocument->createElementNS(self::WORD, "w:$name");
        foreach ($attributes as $key => $value) {
            $node->setAttributeNS(self::WORD, "w:$key", (string) $value);
        }

        return $node;
    }
}
