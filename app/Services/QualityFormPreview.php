<?php

namespace App\Services;

use DOMDocument;
use DOMElement;
use ZipArchive;

class QualityFormPreview
{
    public function __construct(private QualityFormFooterFields $footerFields) {}

    private const WORD = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
    private const OFFICE_REL = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    private const DRAWING = 'http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing';

    public function sections(string $path, bool $includeSharedImages = true, bool $includeDocumentFields = true): array
    {
        $sections = ['header' => [], 'footer' => []];
        $package = new ZipArchive();
        if ($package->open($path, ZipArchive::RDONLY) !== true) {
            return $sections;
        }

        $remainingImageBytes = 8 * 1024 * 1024;
        try {
            for ($index = 0; $index < $package->numFiles; $index++) {
                $name = $package->getNameIndex($index);
                if (! preg_match('~^word/(header|footer)[^/]*\.xml$~', $name, $part)) {
                    continue;
                }
                $xml = $this->readXml($package, $name);
                if ($xml === null) {
                    continue;
                }
                $relationships = $this->readXml($package, 'word/_rels/'.basename($name).'.rels');
                $images = [];
                foreach ($relationships?->documentElement->childNodes ?? [] as $link) {
                    if (! $link instanceof DOMElement || $link->getAttribute('TargetMode') === 'External'
                        || ! str_ends_with($link->getAttribute('Type'), '/image')) {
                        continue;
                    }
                    $target = $link->getAttribute('Target');
                    if (! $includeSharedImages && str_starts_with($link->getAttribute('Id'), 'rIdQams')) {
                        continue;
                    }
                    if (! preg_match('~^(?:/word/)?media/[^/]+\.(png|jpe?g|gif|webp)$~iD', $target)) {
                        continue;
                    }
                    $limit = min(2 * 1024 * 1024, $remainingImageBytes);
                    $imagePath = str_starts_with($target, '/') ? substr($target, 1) : 'word/'.$target;
                    $metadata = $package->statName($imagePath);
                    if ($metadata === false || $metadata['size'] > $limit || $metadata['size'] === 0) {
                        continue;
                    }
                    $bytes = $package->getFromName($imagePath, $limit);
                    if (is_string($bytes)) {
                        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
                        if (in_array($mime, ['image/png', 'image/jpeg', 'image/gif', 'image/webp'], true)) {
                            $images[$link->getAttribute('Id')] = [
                                'source' => 'data:'.$mime.';base64,'.base64_encode($bytes),
                                'hash' => hash('sha256', $bytes),
                            ];
                            $remainingImageBytes -= strlen($bytes);
                        }
                    }
                }
                $sections[$part[1]][basename($name)] = $this->render($xml->documentElement, $images, $includeDocumentFields);
            }
        } finally {
            $package->close();
        }

        return $sections;
    }

    private function readXml(ZipArchive $package, string $path): ?DOMDocument
    {
        $content = $package->getFromName($path, 8 * 1024 * 1024);
        $xml = new DOMDocument();

        return $content && $xml->loadXML($content, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING) && $xml->doctype === null
            ? $xml : null;
    }

    private function render(DOMElement $node, array $images, bool $includeDocumentFields): string
    {
        if (in_array($node->localName, ['blip', 'imagedata'], true)) {
            $id = $node->getAttributeNS(self::OFFICE_REL, 'embed') ?: $node->getAttributeNS(self::OFFICE_REL, 'id');

            if (! isset($images[$id])) {
                return '';
            }

            $style = 'max-height:5rem';
            for ($ancestor = $node->parentNode; $ancestor instanceof DOMElement; $ancestor = $ancestor->parentNode) {
                if ($ancestor->namespaceURI === self::DRAWING && in_array($ancestor->localName, ['inline', 'anchor'], true)) {
                    $extent = $ancestor->getElementsByTagNameNS(self::DRAWING, 'extent')->item(0);
                    $width = (int) $extent?->getAttribute('cx');
                    if ($width > 0) {
                        $style = 'width:'.min(760, $width / 9525).'px';
                    }
                    break;
                }
            }

            return '<img class="img-fluid" style="'.$style.'" alt="Embedded image" draggable="false"'
                .' data-embedded-image="'.e($images[$id]['hash']).'"'
                .' src="'.e($images[$id]['source']).'">';
        }
        if ($node->localName === 't' && $node->namespaceURI === self::WORD) {
            return e($node->textContent);
        }
        if ($node->namespaceURI === self::WORD && in_array($node->localName, ['pPr', 'rPr', 'tblPr', 'trPr', 'tcPr'], true)) {
            return '';
        }
        if ($node->localName === 'AlternateContent') {
            foreach ($node->childNodes as $child) {
                if ($child instanceof DOMElement) {
                    $preview = $this->render($child, $images, $includeDocumentFields);
                    if (trim(strip_tags($preview, '<img>')) !== '') {
                        return $preview;
                    }
                }
            }

            return '';
        }

        $content = '';
        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMElement) {
                $content .= $this->render($child, $images, $includeDocumentFields);
            }
        }

        return match ($node->localName) {
            'tbl' => $this->table($node, $content),
            'tr' => '<tr>'.$content.'</tr>',
            'tc' => '<td colspan="'.max(1, min(63, (int) $this->property($node, 'tcPr')?->getElementsByTagNameNS(self::WORD, 'gridSpan')->item(0)?->getAttributeNS(self::WORD, 'val'))).'">'.$content.'</td>',
            'p' => $this->paragraph($node, $content, $includeDocumentFields),
            'r' => $this->run($node, $content),
            'br' => '<br>',
            'tab' => '&emsp;',
            default => $content,
        };
    }

    private function table(DOMElement $node, string $content): string
    {
        $widths = [];
        foreach ($this->property($node, 'tblGrid')?->childNodes ?? [] as $column) {
            if ($column instanceof DOMElement && $column->localName === 'gridCol') {
                $widths[] = max(1, (int) $column->getAttributeNS(self::WORD, 'w'));
            }
        }
        $columns = '';
        if ($widths) {
            $total = array_sum($widths);
            foreach ($widths as $width) {
                $columns .= '<col style="width:'.round($width / $total * 100, 4).'%">';
            }
            $columns = '<colgroup>'.$columns.'</colgroup>';
        }

        return '<table class="table table-sm table-bordered mb-1">'.$columns.'<tbody>'.$content.'</tbody></table>';
    }

    private function paragraph(DOMElement $node, string $content, bool $includeDocumentFields): string
    {
        if ($node->ownerDocument->documentElement->localName === 'ftr' && ($lines = $this->footerFields->lines($node))) {
            if (! $includeDocumentFields) {
                return '';
            }

            $fields = '';
            foreach ($lines as $line) {
                $fields .= '<label class="quality-form-footer-field"><span>'.e($line['label']).'</span>'
                    .'<input type="text" class="form-control form-control-sm" maxlength="120" readonly'
                    .' data-footer-field="'.$line['field'].'" value="'.e($line['value']).'"></label>';
            }

            return '<div class="quality-form-footer-fields">'.$fields.'</div>';
        }

        $properties = $this->property($node, 'pPr');
        $alignment = $properties ? $this->property($properties, 'jc')?->getAttributeNS(self::WORD, 'val') : null;
        $alignment = match ($alignment) {
            'center' => 'center',
            'right', 'end' => 'right',
            'both' => 'justify',
            default => 'left',
        };

        $motto = preg_match('/^\s*Excellence\s*\|\s*Service\s*\|/i', $node->textContent);

        return '<p class="mb-1'.($motto ? ' quality-form-motto' : '').'" style="text-align:'.$alignment.';white-space:'.($motto ? 'nowrap' : 'pre-wrap').'">'.($content ?: '&nbsp;').'</p>';
    }

    private function run(DOMElement $node, string $content): string
    {
        $properties = $this->property($node, 'rPr');
        if ($properties === null || $content === '') {
            return $content;
        }

        $css = [];
        $font = $this->property($properties, 'rFonts')?->getAttributeNS(self::WORD, 'ascii');
        if ($font && preg_match('/^[\pL\pN ._-]+$/u', $font)) {
            $css[] = "font-family:'$font',sans-serif";
        }
        $size = (int) $this->property($properties, 'sz')?->getAttributeNS(self::WORD, 'val');
        if ($size >= 8 && $size <= 144) {
            $css[] = 'font-size:'.($size / 2).'pt';
        }
        $color = $this->property($properties, 'color')?->getAttributeNS(self::WORD, 'val');
        if ($color && preg_match('/^[a-fA-F0-9]{6}$/D', $color)) {
            $css[] = 'color:#'.$color;
        }
        foreach (['b' => 'font-weight:bold', 'i' => 'font-style:italic'] as $name => $style) {
            $property = $this->property($properties, $name);
            if ($property !== null && ! in_array($property->getAttributeNS(self::WORD, 'val'), ['0', 'false', 'off'], true)) {
                $css[] = $style;
            }
        }

        return $css === [] ? $content : '<span style="'.e(implode(';', $css)).'">'.$content.'</span>';
    }

    private function property(DOMElement $node, string $name): ?DOMElement
    {
        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMElement && $child->namespaceURI === self::WORD && $child->localName === $name) {
                return $child;
            }
        }

        return null;
    }
}
