<?php

namespace App\Services;

use DOMDocument;
use DOMElement;
use ZipArchive;

class QualityFormPreview
{
    public function __construct(private QualityFormFooterFields $footerFields) {}

    private const STANDARD_LOGO_SIZES = [
        'bce680ab009804d03faeb05e89e32516693ea45897d64bee0f04ab9466ed5c49' => [2833370, 894715],
        'f739d8ae9faa00873b01599bcbe9d56ccbba75729de4a91a46649a881a164ecc' => [758825, 839470],
        '5e12e33563a506485a99f91c061b2511ef9b0fb10c85b0a685ba11bd97b435f2' => [758825, 839470],
        '8e8eefd59820a921416d770099d01346ce93c54fe346df9d052f7a6293526ab3' => [914400, 914400],
        '242169d9194c04e8f5c4421b24a9aaca0d9933f77d24cae193464ab92901aeb2' => [1625600, 914400],
    ];

    private const WORD = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
    private const OFFICE_REL = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    private const DRAWING = 'http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing';

    public function sections(
        string $path,
        bool $includeSharedImages = true,
        bool $includeDocumentFields = true,
        array $imageDimensions = [],
    ): array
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
                $images = $this->images($package, $relationships, $includeSharedImages, $remainingImageBytes);
                $markup = $this->render($xml->documentElement, $images, $includeDocumentFields, $imageDimensions);
                $sections[$part[1]][basename($name)] = $part[1] === 'header'
                    ? $this->containAnchoredHeaderLogos($markup)
                    : $markup;
            }

            if (! $this->hasVisibleContent($sections['header']) || ! $this->hasVisibleContent($sections['footer'])) {
                $documentXml = $this->readXml($package, 'word/document.xml');
                $documentRelationships = $this->readXml($package, 'word/_rels/document.xml.rels');
                if ($documentXml !== null) {
                    $bodyImages = $this->images($package, $documentRelationships, $includeSharedImages, $remainingImageBytes);
                    if (! $this->hasVisibleContent($sections['header'])) {
                        $header = $this->documentBodyHeader($documentXml, $bodyImages, $includeDocumentFields);
                        if ($header !== '') {
                            $sections['header']['document-body-header'] = $header;
                        }
                    }
                    if (! $this->hasVisibleContent($sections['footer'])) {
                        $footer = $this->documentBodyFooter($documentXml, $bodyImages, $includeDocumentFields);
                        if ($footer !== '') {
                            $sections['footer']['document-body-footer'] = $footer;
                        }
                    }
                }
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

    private function images(ZipArchive $package, ?DOMDocument $relationships, bool $includeSharedImages, int &$remainingImageBytes): array
    {
        $images = [];
        foreach ($relationships?->documentElement->childNodes ?? [] as $link) {
            if (! $link instanceof DOMElement || $link->getAttribute('TargetMode') === 'External'
                || ! str_ends_with($link->getAttribute('Type'), '/image')) {
                continue;
            }
            $target = $link->getAttribute('Target');
            if (basename(str_replace('\\', '/', $target)) === 'qams-layout-spacer.png') {
                // This transparent replacement preserves Word's original layout
                // after a logo is moved. It is not an artwork item in the editor.
                continue;
            }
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
            if (! is_string($bytes)) {
                continue;
            }
            $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
            if (! in_array($mime, ['image/png', 'image/jpeg', 'image/gif', 'image/webp'], true)) {
                continue;
            }
            $images[$link->getAttribute('Id')] = [
                'source' => 'data:'.$mime.';base64,'.base64_encode($bytes),
                'hash' => hash('sha256', $bytes),
            ];
            $remainingImageBytes -= strlen($bytes);
        }

        return $images;
    }

    private function hasVisibleContent(array $parts): bool
    {
        foreach ($parts as $markup) {
            if (str_contains($markup, '<img')
                || preg_match('/[^\p{Z}\s]/u', html_entity_decode(strip_tags($markup), ENT_QUOTES | ENT_HTML5, 'UTF-8'))) {
                return true;
            }
        }

        return false;
    }

    private function documentBodyHeader(DOMDocument $document, array $images, bool $includeDocumentFields): string
    {
        $xpath = new \DOMXPath($document);
        $xpath->registerNamespace('w', self::WORD);
        $body = $xpath->query('/w:document/w:body')->item(0);
        if (! $body instanceof DOMElement) {
            return '';
        }

        $letterhead = '';
        $hasHeaderMarker = false;
        $index = 0;
        foreach ($body->childNodes as $block) {
            if (! $block instanceof DOMElement || $block->localName === 'sectPr' || $index++ >= 40) {
                continue;
            }
            $text = preg_replace('/\s+/u', ' ', trim($block->textContent));
            if ($block->localName === 'tbl' || preg_match('/^(?:Note\s*:|[1-9][.)]\s|INCOMPLETE\s+GRADE\b)/iu', $text)) {
                break;
            }
            $hasDrawing = $xpath->query('.//w:drawing | .//w:pict', $block)->length > 0;
            if ($text === '' && ! $hasDrawing) {
                continue;
            }
            $hasHeaderMarker = $hasHeaderMarker || $hasDrawing;
            if (! $hasDrawing) {
                continue;
            }
            $rendered = $this->render($block, $images, $includeDocumentFields);
            $letterhead .= $rendered;
        }

        if (! $hasHeaderMarker || $letterhead === '') {
            return '';
        }

        return '<table class="table table-sm table-bordered mb-1 quality-form-document-body-header"><tbody>'
            .'<tr><td class="quality-form-document-body-letterhead" colspan="2">'.$letterhead.'</td></tr>'
            .'</tbody></table>';
    }

    private function documentBodyFooter(DOMDocument $document, array $images, bool $includeDocumentFields): string
    {
        if (! $includeDocumentFields) {
            return '';
        }

        $xpath = new \DOMXPath($document);
        $xpath->registerNamespace('w', self::WORD);
        $renderedFields = false;
        foreach ($xpath->query('/w:document/w:body/w:p') as $paragraph) {
            if ($paragraph instanceof DOMElement && preg_match('/Doc\.?\s*Code\s*:/iu', $paragraph->textContent)) {
                $footer = $this->renderBodyFooter($paragraph, $images, ! $renderedFields);
                if (! $renderedFields && $footer !== '') {
                    $renderedFields = true;
                    return $footer;
                }
            }
        }

        return '';
    }

    private function renderBodyFooter(DOMElement $paragraph, array $images, bool $includeFields): string
    {
        $fields = '';
        if ($includeFields) {
            foreach ($this->footerFields->bodyFields($paragraph) as $field) {
                $fields .= '<label class="quality-form-footer-field"><span>'.e($field['label']).'</span>'
                    .'<input type="text" class="form-control form-control-sm" maxlength="120" readonly'
                    .' data-footer-field="'.$field['field'].'" value="'.e($field['value']).'"></label>';
            }
        }

        $artwork = '';
        $xpath = new \DOMXPath($paragraph->ownerDocument);
        $xpath->registerNamespace('w', self::WORD);
        foreach ($xpath->query('.//w:drawing | .//w:pict', $paragraph) as $drawing) {
            if ($drawing instanceof DOMElement) {
                $artwork .= $this->render($drawing, $images, true);
            }
        }
        if ($artwork === '' && $fields === '') {
            return '';
        }

        return '<table class="table table-sm table-bordered mb-1 quality-form-document-body-footer"><tbody><tr>'
            .($fields !== '' ? '<td class="quality-form-document-body-fields">'.$fields.'</td>' : '')
            .($artwork !== '' ? '<td class="quality-form-document-body-artwork"'.($fields === '' ? ' colspan="2"' : '').'>'.$artwork.'</td>' : '')
            .'</tr></tbody></table>';
    }

    private function render(DOMElement $node, array $images, bool $includeDocumentFields, array $imageDimensions = []): string
    {
        if (! $includeDocumentFields && $node->namespaceURI === self::WORD
            && in_array($node->localName, ['p', 'tr'], true)
            && $node->ownerDocument->documentElement->localName === 'hdr'
            && preg_match('/(?:Office\s+of\s+the\b|Email\b|School\s+Code\b|Contact\s+No\.?)/iu', $node->textContent)) {
            return '';
        }

        if (in_array($node->localName, ['blip', 'imagedata'], true)) {
            $id = $node->getAttributeNS(self::OFFICE_REL, 'embed') ?: $node->getAttributeNS(self::OFFICE_REL, 'id');

            if (! isset($images[$id])) {
                return '';
            }

            $style = 'max-height:5rem';
            $anchored = false;
            for ($ancestor = $node->parentNode; $ancestor instanceof DOMElement; $ancestor = $ancestor->parentNode) {
                if ($ancestor->namespaceURI === self::DRAWING && in_array($ancestor->localName, ['inline', 'anchor'], true)) {
                    $anchored = $ancestor->localName === 'anchor';
                    $extent = $ancestor->getElementsByTagNameNS(self::DRAWING, 'extent')->item(0);
                    $width = (int) $extent?->getAttribute('cx');
                    $height = (int) $extent?->getAttribute('cy');
                    [$width, $height] = $imageDimensions[$images[$id]['hash']]
                        ?? ($node->ownerDocument->documentElement->localName === 'hdr'
                            ? (self::STANDARD_LOGO_SIZES[$images[$id]['hash']] ?? [$width, $height])
                            : [$width, $height]);
                    if ($width > 0) {
                        $scale = $node->ownerDocument->documentElement->localName === 'hdr' ? 1 : min(1, 760 / ($width / 9525));
                        $style = 'width:'.round($width / 9525 * $scale, 2).'px';
                        if ($height > 0) {
                            $style .= ';height:'.round($height / 9525 * $scale, 2).'px';
                        }
                    }
                    if ($node->ownerDocument->documentElement->localName === 'ftr' && $anchored) {
                        $positionH = $ancestor->getElementsByTagNameNS(self::DRAWING, 'positionH')->item(0);
                        $positionV = $ancestor->getElementsByTagNameNS(self::DRAWING, 'positionV')->item(0);
                        $xOffset = (int) $positionH?->getElementsByTagNameNS(self::DRAWING, 'posOffset')->item(0)?->textContent;
                        $yOffset = (int) $positionV?->getElementsByTagNameNS(self::DRAWING, 'posOffset')->item(0)?->textContent;
                        if ($positionH?->getAttribute('relativeFrom') === 'column') {
                            $style .= ';position:relative;left:'.round($xOffset / 9525, 2).'px';
                        }
                        if ($positionV?->getAttribute('relativeFrom') === 'paragraph') {
                            $style .= ';top:'.round($yOffset / 9525, 2).'px';
                        }
                    }
                    break;
                }
            }

            return '<img class="img-fluid" style="'.$style.'" alt="Embedded image" draggable="false"'
                .' data-embedded-image="'.e($images[$id]['hash']).'"'
                .' data-word-width="'.(int) $width.'" data-word-height="'.(int) $height.'"'
                .($anchored ? ' data-word-anchor="1"' : '')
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
                    $preview = $this->render($child, $images, $includeDocumentFields, $imageDimensions);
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
                $content .= $this->render($child, $images, $includeDocumentFields, $imageDimensions);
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

    /** Place a standalone Word floating logo beside the existing header content in the preview. */
    private function containAnchoredHeaderLogos(string $markup): string
    {
        $document = new DOMDocument('1.0', 'UTF-8');
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<!doctype html><html><head><meta charset="utf-8"></head><body><div id="qams-header-preview">'.$markup.'</div></body></html>', LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $root = $document->getElementById('qams-header-preview');
        if (! $root) {
            return $markup;
        }

        foreach (iterator_to_array($root->childNodes) as $paragraph) {
            if (! $paragraph instanceof DOMElement || $paragraph->localName !== 'p'
                || trim($paragraph->textContent) !== ''
                || $paragraph->getElementsByTagName('img')->length === 0) {
                continue;
            }
            $hasAnchoredLogo = false;
            foreach ($paragraph->getElementsByTagName('img') as $logo) {
                if ($logo->hasAttribute('data-word-anchor')) {
                    $hasAnchoredLogo = true;
                    break;
                }
            }
            if (! $hasAnchoredLogo) {
                continue;
            }

            $table = $paragraph->nextSibling;
            while ($table && $table->nodeType !== XML_ELEMENT_NODE) {
                $table = $table->nextSibling;
            }
            if (! $table instanceof DOMElement || $table->localName !== 'table') {
                continue;
            }
            $body = $table->getElementsByTagName('tbody')->item(0);
            $firstRow = $body?->getElementsByTagName('tr')->item(0);
            if (! $body || ! $firstRow) {
                continue;
            }

            $logoCell = $firstRow->getElementsByTagName('td')->item(1)
                ?? $firstRow->getElementsByTagName('td')->item(0);
            if (! $logoCell) {
                continue;
            }
            $logoCell->setAttribute('class', trim($logoCell->getAttribute('class').' quality-form-preview-logo-cell'));
            $paragraph->setAttribute('class', trim($paragraph->getAttribute('class').' quality-form-preview-logo'));
            $logoCell->insertBefore($paragraph, $logoCell->firstChild);
        }

        $html = '';
        foreach ($root->childNodes as $child) {
            $html .= $document->saveHTML($child);
        }

        return $html;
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
