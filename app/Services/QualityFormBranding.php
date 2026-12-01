<?php

namespace App\Services;

use App\Models\QualityFormDocument;
use App\Models\QualityFormTemplate;
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;
use ZipArchive;

class QualityFormBranding
{
    public function __construct(
        private QualityFormFooterFields $footerFields,
    ) {}

    private const WORD = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
    private const PACKAGE_REL = 'http://schemas.openxmlformats.org/package/2006/relationships';
    private const TYPES = 'http://schemas.openxmlformats.org/package/2006/content-types';
    private const OFFICE_REL = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    private const DRAWING = 'http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing';
    private const STANDARD_LOGO_SIZES = [
        'header' => [
            'bce680ab009804d03faeb05e89e32516693ea45897d64bee0f04ab9466ed5c49' => [2833370, 894715],
            'f739d8ae9faa00873b01599bcbe9d56ccbba75729de4a91a46649a881a164ecc' => [758825, 839470],
            '5e12e33563a506485a99f91c061b2511ef9b0fb10c85b0a685ba11bd97b435f2' => [758825, 839470],
        ],
        'footer' => [
            '8e8eefd59820a921416d770099d01346ce93c54fe346df9d052f7a6293526ab3' => [914400, 914400],
            '242169d9194c04e8f5c4421b24a9aaca0d9933f77d24cae193464ab92901aeb2' => [1625600, 914400],
        ],
    ];

    private const PROPERTY_ORDER = [
        'rStyle', 'rFonts', 'b', 'bCs', 'i', 'iCs', 'caps', 'smallCaps', 'strike', 'dstrike',
        'outline', 'shadow', 'emboss', 'imprint', 'noProof', 'snapToGrid', 'vanish', 'webHidden',
        'color', 'spacing', 'w', 'kern', 'position', 'sz', 'szCs',
    ];

    public function effectivePath(QualityFormDocument $document): string
    {
        $source = $document->localPath();
        if (strtolower(pathinfo($document->filename, PATHINFO_EXTENSION)) !== 'docx') {
            return $source;
        }
        $settings = QualityFormTemplate::effectiveSettings(
            QualityFormTemplate::current(), QualityFormTemplate::current($document->id), $document->id
        );
        if ($settings === null) {
            return $source;
        }

        return $this->brandedCopy($document, $settings);
    }

    public function brandedCopy(
        ?QualityFormDocument $document,
        ?array $settings,
        array $uploadedImages = [],
        bool $uniformTypography = false,
        bool $blankBody = false,
        ?string $sourcePath = null,
    ): string
    {
        $copy = tempnam(sys_get_temp_dir(), 'qf-');
        if ($copy === false) {
            throw new RuntimeException('Could not create a temporary Word copy.');
        }

        try {
            if ($document !== null && ! copy($document->localPath(), $copy)) {
                throw new RuntimeException('Could not read the original Word file.');
            }
            if ($document === null) {
                if ($sourcePath !== null) {
                    if (! is_file($sourcePath) || ! copy($sourcePath, $copy)) {
                        throw new RuntimeException('Could not read the shared preview Word file.');
                    }
                } else {
                    $this->createBlankPackage($copy);
                }
            }
            $package = new ZipArchive();
            if ($package->open($copy) !== true) {
                throw new RuntimeException('Could not open the Word file.');
            }

            try {
                $images = [];
                $types = null;
                $documentXml = null;
                $documentRelationships = null;
                $newParts = [];
                $populated = [];
                for ($index = 0, $count = $package->numFiles; $index < $count; $index++) {
                    $name = $package->getNameIndex($index);
                    if (preg_match('~^word/(header|footer)[^/]*\.xml$~', $name, $part)
                        && ! empty($settings[$part[1]]['existing_content_only'])) {
                        $xml = $package->getFromIndex($index, 8 * 1024 * 1024);
                        if (is_string($xml) && $this->hasSectionContent($xml)) {
                            $populated[$name] = $part[1];
                        }
                    }
                }
                foreach (['header', 'footer'] as $section) {
                    if (! empty($settings[$section]['image'])) {
                        if (! empty($settings[$section]['existing_content_only']) && ! in_array($section, $populated, true)) {
                            continue;
                        }
                        $types ??= $this->loadPackageXml($package, '[Content_Types].xml');
                        $part = $this->ensurePart($package, $types, $section, $documentXml, $documentRelationships);
                        if ($part !== null) {
                            $newParts[$part[0]] = $part[1];
                        }
                        $images[$section] = $this->addImage(
                            $package, $types, $section, $settings[$section]['image'], $uploadedImages[$section] ?? null
                        );
                    }
                }
                for ($index = 0, $count = $package->numFiles; $index < $count; $index++) {
                    $name = $package->getNameIndex($index);
                    if (! preg_match('~^word/(header|footer)[^/]*\.xml$~', $name, $part)) {
                        if ($name === 'word/document.xml') {
                            $documentEdits = array_replace(
                                $settings['footer']['embedded_images'] ?? [],
                                $settings['header']['embedded_images'] ?? [],
                            );
                            $bodyEdits = $this->embeddedEdits($package, $name, $documentEdits);
                            if ($bodyEdits !== []) {
                                $xml = $package->getFromIndex($index, 16 * 1024 * 1024);
                                $body = new DOMDocument();
                                if (! is_string($xml) || ! $body->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)
                                    || $body->doctype !== null) {
                                    throw new RuntimeException('The Word document body is invalid.');
                                }
                                $hasMoves = array_filter($bodyEdits, fn ($edit) => empty($edit['removed']));
                                $spacer = null;
                                if ($hasMoves) {
                                    $types ??= $this->loadPackageXml($package, '[Content_Types].xml');
                                    $spacerBytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNgYAAAAAMAASsJTYQAAAAASUVORK5CYII=');
                                    $this->packageImage($package, $types, 'qams-layout-spacer.png', 'png', $spacerBytes);
                                    $relationships = $this->loadPackageXml($package, 'word/_rels/document.xml.rels');
                                    $spacer = $this->linkImage($relationships, 'qams-layout-spacer.png');
                                    if (! $package->addFromString('word/_rels/document.xml.rels', $relationships->saveXML())) {
                                        throw new RuntimeException('Could not update the document image links.');
                                    }
                                }
                                $anchorParagraph = null;
                                $this->moveEmbeddedImages($body, $bodyEdits, 3000000, $spacer, $anchorParagraph);
                                if (! $package->addFromString($name, $body->saveXML())) {
                                    throw new RuntimeException('Could not update the Word document images.');
                                }
                            }
                        }
                        if ($uniformTypography && !$document?->latestFileRevision && preg_match('~^word/(?:document|styles|footnotes|endnotes|theme/theme\d+)\.xml$~', $name)) {
                            $xml = $package->getFromIndex($index);
                            if ($xml !== false && ($updated = $this->useAptos($xml, $uniformTypography)) !== $xml
                                && ! $package->addFromString($name, $updated)) {
                                throw new RuntimeException('Could not update the Word font references.');
                            }
                        }
                        continue;
                    }

                    if (! isset($settings[$part[1]])) {
                        continue;
                    }
                    if (! empty($settings[$part[1]]['existing_content_only']) && ! isset($populated[$name])) {
                        continue;
                    }
                    $xml = $newParts[$name] ?? $package->getFromIndex($index, 8 * 1024 * 1024);
                    $image = $images[$part[1]] ?? null;
                    $section = $settings[$part[1]];
                    if ($part[1] === 'footer') {
                        $section['document_fields'] = $settings['document_fields'][$document?->id] ?? [];
                        $section['hide_document_fields'] = $blankBody;
                    }
                    $edits = $this->embeddedEdits($package, $name, $section['embedded_images'] ?? []);
                    foreach ($edits as &$edit) {
                        $standardSize = (int) ($edit['base_width'] ?? 0) > 0 && (int) ($edit['base_height'] ?? 0) > 0
                            ? [(int) $edit['base_width'], (int) $edit['base_height']]
                            : (self::STANDARD_LOGO_SIZES[$part[1]][$edit['hash']] ?? null);
                        if ($standardSize !== null) {
                            // Hash only standardized source images; preserve the actual
                            // Word extent from this file so users retain its approved size.
                            $edit['standard_width'] = $standardSize[0];
                            $edit['standard_height'] = $standardSize[1];
                        }
                    }
                    unset($edit);
                    $hasMoves = array_filter($edits, fn ($edit) => empty($edit['removed']));
                    $relationshipPath = 'word/_rels/'.basename($name).'.rels';
                    $relationships = null;
                    if ($image !== null || $hasMoves) {
                        if ($package->locateName($relationshipPath) !== false) {
                            $relationships = $this->loadPackageXml($package, $relationshipPath);
                        } else {
                            $relationships = new DOMDocument('1.0', 'UTF-8');
                            $relationships->appendChild($relationships->createElementNS(self::PACKAGE_REL, 'Relationships'));
                        }
                    }
                    if ($image !== null) {
                        $image['relationship'] = $this->linkImage($relationships, $image['name']);
                        $image['id'] = 1000000 + $index;
                    }
                    $spacer = null;
                    if ($hasMoves) {
                        $types ??= $this->loadPackageXml($package, '[Content_Types].xml');
                        $this->packageImage($package, $types, 'qams-layout-spacer.png', 'png',
                            base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNgYAAAAAMAASsJTYQAAAAASUVORK5CYII='));
                        $spacer = $this->linkImage($relationships, 'qams-layout-spacer.png');
                    }
                    if ($relationships !== null && ! $package->addFromString($relationshipPath, $relationships->saveXML())) {
                        throw new RuntimeException('Could not link the branding image.');
                    }
                    if ($xml === false) {
                        throw new RuntimeException('Could not read the Word header or footer.');
                    }
                    $styled = $this->stylePart($xml, $section, $image, $edits, $index, $spacer);
                    if (! $package->addFromString($name, $styled)) {
                        throw new RuntimeException('Could not update the Word header or footer.');
                    }
                }
                $documentId = $document?->id;
                $bodyFields = $documentId ? ($settings['document_fields'][$documentId] ?? []) : [];
                $bodyImageEdits = array_replace(
                    $settings['header']['embedded_images'] ?? [],
                    $settings['footer']['embedded_images'] ?? [],
                );
                $bodyTypography = collect(['header', 'footer'])->contains(fn ($section) =>
                    isset($settings[$section]) && empty($settings[$section]['preserve_typography'])
                );
                if ($bodyFields !== [] || $bodyImageEdits !== [] || $bodyTypography) {
                    $documentXml ??= $this->loadPackageXml($package, 'word/document.xml');
                    $xpath = new DOMXPath($documentXml);
                    $xpath->registerNamespace('w', self::WORD);
                    foreach ($xpath->query('/w:document/w:body/w:p') as $paragraph) {
                        if ($paragraph instanceof DOMElement && $bodyFields !== []) {
                            $this->footerFields->applyBodyFields($paragraph, $bodyFields);
                        }
                    }
                    foreach (['header', 'footer'] as $sectionName) {
                        $section = $settings[$sectionName] ?? [];
                        if ($section !== [] && empty($section['preserve_typography'])) {
                            $this->styleDocumentBodySection($documentXml, $sectionName, $section);
                        }
                    }

                    $edits = $this->embeddedEdits($package, 'word/document.xml', $bodyImageEdits);
                    $hasMoves = array_filter($edits, fn ($edit) => empty($edit['removed']));
                    if ($edits !== []) {
                        $types ??= $this->loadPackageXml($package, '[Content_Types].xml');
                        $relationshipPath = 'word/_rels/document.xml.rels';
                        $documentRelationships ??= $package->locateName($relationshipPath) !== false
                            ? $this->loadPackageXml($package, $relationshipPath)
                            : new DOMDocument('1.0', 'UTF-8');
                        if ($documentRelationships->documentElement === null) {
                            $documentRelationships->appendChild($documentRelationships->createElementNS(self::PACKAGE_REL, 'Relationships'));
                        }
                        $spacer = null;
                        if ($hasMoves) {
                            $this->packageImage($package, $types, 'qams-layout-spacer.png', 'png',
                                base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNgYAAAAAMAASsJTYQAAAAASUVORK5CYII='));
                            $spacer = $this->linkImage($documentRelationships, 'qams-layout-spacer.png');
                        }
                        if (! $package->addFromString($relationshipPath, $documentRelationships->saveXML())) {
                            throw new RuntimeException('Could not link the edited document images.');
                        }
                        $anchorParagraph = null;
                        $this->moveEmbeddedImages($documentXml, $edits, 3000000, $spacer, $anchorParagraph);
                    }
                }
                if ($types !== null && ! $package->addFromString('[Content_Types].xml', $types->saveXML())) {
                    throw new RuntimeException('Could not update the Word package manifest.');
                }
                if ($blankBody) {
                    $documentXml ??= $this->loadPackageXml($package, 'word/document.xml');
                    $xpath = new DOMXPath($documentXml);
                    $xpath->registerNamespace('w', self::WORD);
                    $body = $xpath->query('/w:document/w:body')->item(0);
                    foreach (iterator_to_array($xpath->query('*[not(self::w:sectPr)]', $body)) as $child) {
                        $body->removeChild($child);
                    }
                    $body->insertBefore($documentXml->createElementNS(self::WORD, 'w:p'), $body->firstChild);
                }
                if (($documentXml !== null && ! $package->addFromString('word/document.xml', $documentXml->saveXML()))
                    || ($documentRelationships !== null && ! $package->addFromString('word/_rels/document.xml.rels', $documentRelationships->saveXML()))) {
                    throw new RuntimeException('Could not link new Word headers and footers.');
                }
            } finally {
                if (! $package->close()) {
                    throw new RuntimeException('Could not finish the branded Word copy.');
                }
            }

            return $copy;
        } catch (Throwable $exception) {
            unlink($copy);
            throw $exception;
        }
    }

    private function hasSectionContent(string $xml): bool
    {
        $part = new DOMDocument();
        if (! $part->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING) || $part->doctype !== null) {
            return false;
        }

        $xpath = new DOMXPath($part);
        $xpath->registerNamespace('w', self::WORD);
        if ($xpath->query('//w:drawing | //w:pict | //w:object | //w:fldSimple | //w:instrText')->length > 0) {
            return true;
        }
        foreach ($xpath->query('//w:t') as $text) {
            if (preg_match('/[^\p{Z}\s]/u', $text->textContent)) {
                return true;
            }
        }

        return false;
    }

    private function createBlankPackage(string $path): void
    {
        $package = new ZipArchive();
        if ($package->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Could not create a blank Word preview.');
        }
        try {
            $package->addFromString('[Content_Types].xml', '<Types xmlns="'.self::TYPES.'">'
                .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
                .'<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>'
                .'<Override PartName="/word/headerQams.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.header+xml"/>'
                .'<Override PartName="/word/footerQams.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.footer+xml"/>'
                .'</Types>');
            $package->addFromString('_rels/.rels', '<Relationships xmlns="'.self::PACKAGE_REL.'">'
                .'<Relationship Id="rId1" Type="'.self::OFFICE_REL.'/officeDocument" Target="word/document.xml"/></Relationships>');
            $package->addFromString('word/_rels/document.xml.rels', '<Relationships xmlns="'.self::PACKAGE_REL.'">'
                .'<Relationship Id="rIdHeader" Type="'.self::OFFICE_REL.'/header" Target="headerQams.xml"/>'
                .'<Relationship Id="rIdFooter" Type="'.self::OFFICE_REL.'/footer" Target="footerQams.xml"/>'
                .'</Relationships>');
            $package->addFromString('word/headerQams.xml', '<w:hdr xmlns:w="'.self::WORD.'"><w:p/></w:hdr>');
            $package->addFromString('word/footerQams.xml', '<w:ftr xmlns:w="'.self::WORD.'"><w:p/></w:ftr>');
            $package->addFromString('word/document.xml', '<w:document xmlns:w="'.self::WORD.'" xmlns:r="'.self::OFFICE_REL.'"><w:body><w:p/>'
                .'<w:sectPr><w:headerReference w:type="default" r:id="rIdHeader"/><w:footerReference w:type="default" r:id="rIdFooter"/><w:pgSz w:w="11906" w:h="16838"/>'
                .'<w:pgMar w:top="1440" w:right="1440" w:bottom="1440" w:left="1440" w:header="720" w:footer="720" w:gutter="0"/>'
                .'</w:sectPr></w:body></w:document>');
        } finally {
            if (! $package->close()) {
                throw new RuntimeException('Could not finish the blank Word preview.');
            }
        }
    }

    private function ensurePart(
        ZipArchive $package,
        DOMDocument $types,
        string $section,
        ?DOMDocument &$document,
        ?DOMDocument &$relationships,
    ): ?array {
        for ($index = 0; $index < $package->numFiles; $index++) {
            if (preg_match('~^word/'.$section.'[^/]*\.xml$~', $package->getNameIndex($index))) {
                return null;
            }
        }

        $name = $section.'Qams.xml';
        $root = $section === 'header' ? 'hdr' : 'ftr';
        $document ??= $this->loadPackageXml($package, 'word/document.xml');
        $relationshipsPath = 'word/_rels/document.xml.rels';
        if ($relationships === null && $package->locateName($relationshipsPath) !== false) {
            $relationships = $this->loadPackageXml($package, $relationshipsPath);
        } elseif ($relationships === null) {
            $relationships = new DOMDocument('1.0', 'UTF-8');
            $relationships->appendChild($relationships->createElementNS(self::PACKAGE_REL, 'Relationships'));
        }
        $id = 'rIdQams'.bin2hex(random_bytes(8));
        $relationship = $relationships->createElementNS(self::PACKAGE_REL, 'Relationship');
        $relationship->setAttribute('Id', $id);
        $relationship->setAttribute('Type', self::OFFICE_REL.'/'.$section);
        $relationship->setAttribute('Target', $name);
        $relationships->documentElement->appendChild($relationship);

        $override = $types->createElementNS(self::TYPES, 'Override');
        $override->setAttribute('PartName', '/word/'.$name);
        $override->setAttribute('ContentType', 'application/vnd.openxmlformats-officedocument.wordprocessingml.'.$section.'+xml');
        $types->documentElement->appendChild($override);

        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('w', self::WORD);
        $properties = iterator_to_array($xpath->query('/w:document/w:body/w:sectPr | /w:document/w:body//w:pPr/w:sectPr'));
        if ($properties === []) {
            $properties[] = $xpath->query('/w:document/w:body')->item(0)
                ->appendChild($document->createElementNS(self::WORD, 'w:sectPr'));
        }
        foreach ($properties as $property) {
            $selector = $section === 'header' ? '*[not(self::w:headerReference)]' : '*[not(self::w:headerReference or self::w:footerReference)]';
            $before = $xpath->query($selector, $property)->item(0);
            foreach (['default', 'first', 'even'] as $variant) {
                $reference = $document->createElementNS(self::WORD, 'w:'.$section.'Reference');
                $reference->setAttributeNS(self::WORD, 'w:type', $variant);
                $reference->setAttributeNS(self::OFFICE_REL, 'r:id', $id);
                $property->insertBefore($reference, $before);
            }
        }

        $path = 'word/'.$name;
        $xml = '<w:'.$root.' xmlns:w="'.self::WORD.'"><w:p/></w:'.$root.'>';
        if (! $package->addFromString($path, $xml)) {
            throw new RuntimeException('Could not add the Word '.$section.'.');
        }

        return [$path, $xml];
    }

    private function useAptos(string $xml, bool $uniformTypography): string
    {
        $xml = preg_replace('/(\s(?:w:(?:ascii|hAnsi|eastAsia|cs)|typeface)=")Cambria(")/i', '${1}Aptos$2', $xml);
        if (! $uniformTypography) {
            return $xml;
        }

        $xml = preg_replace_callback('/<w:rFonts\b[^>]*>/i', function ($match) {
            $font = $match[0];
            $normalized = '';
            foreach (['ascii', 'hAnsi', 'eastAsia', 'cs'] as $attribute) {
                preg_match('/\sw:'.$attribute.'="([^"]*)"/i', $font, $original);
                $family = $original[1] ?? '';
                if (! preg_match('/^(?:Cambria Math|Segoe UI Symbol|Symbol|Wingdings(?: [23])?|Webdings|Marlett)$/iD', $family)) {
                    $family = 'Aptos';
                }
                $normalized .= ' w:'.$attribute.'="'.$family.'"';
            }
            $font = preg_replace('/\s+w:(?:ascii|hAnsi|eastAsia|cs)(?:Theme)?="[^"]*"/i', '', $font);

            return preg_replace('/\s*(\/?>)$/', $normalized.'$1', $font);
        }, $xml);

        return preg_replace('/(<a:latin\s[^>]*?\btypeface=")[^"]*(")/i', '${1}Aptos$2', $xml);
    }

    private function stylePart(string $xml, array $settings, ?array $image, array $edits, int $partIndex, ?string $spacer): string
    {
        $part = new DOMDocument();
        if (! $part->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING) || $part->doctype !== null) {
            throw new RuntimeException('The Word header or footer is invalid.');
        }

        $anchorParagraph = null;
        if ($edits !== []) {
            $this->moveEmbeddedImages($part, $edits, 2000000 + $partIndex * 100, $spacer, $anchorParagraph);
        }

        if ($image !== null) {
            $this->insertImage($part, $image, $anchorParagraph);
        }

        $xpath = new DOMXPath($part);
        $xpath->registerNamespace('w', self::WORD);
        if ($part->documentElement->localName === 'hdr') {
            $this->compactMottoSpacing($xpath);
        }
        if (! empty($settings['hide_document_fields'])) {
            foreach ($xpath->query('//w:p') as $paragraph) {
                if ($this->footerFields->lines($paragraph)) {
                    // Keep the paragraph and its spacing so surrounding footer artwork stays aligned.
                    foreach (iterator_to_array($xpath->query('*[not(self::w:pPr)]', $paragraph)) as $child) {
                        $paragraph->removeChild($child);
                    }
                }
            }
        }
        if (! empty($settings['document_fields'])) {
            foreach ($xpath->query('//w:p') as $paragraph) {
                $this->footerFields->apply($paragraph, $settings['document_fields']);
            }
        }
        if (! empty($settings['preserve_typography'])) {
            return $part->saveXML();
        }
        foreach ($xpath->query('//w:r') as $run) {
            $properties = $xpath->query('w:rPr', $run)->item(0);
            if ($properties === null) {
                $properties = $run->insertBefore($part->createElementNS(self::WORD, 'w:rPr'), $run->firstChild);
            }

            $bold = in_array($settings['style'], ['bold', 'bold_italic'], true) ? '1' : '0';
            $italic = in_array($settings['style'], ['italic', 'bold_italic'], true) ? '1' : '0';
            $size = (string) ($settings['size'] * 2);
            $this->setProperty($properties, 'rFonts', array_fill_keys(['ascii', 'hAnsi', 'eastAsia', 'cs'], $settings['font']));
            foreach (['b' => $bold, 'bCs' => $bold, 'i' => $italic, 'iCs' => $italic,
                'color' => ltrim($settings['color'], '#'), 'sz' => $size, 'szCs' => $size] as $name => $value) {
                $this->setProperty($properties, $name, ['val' => $value]);
            }
        }

        return $part->saveXML();
    }

    private function styleDocumentBodySection(DOMDocument $document, string $sectionName, array $settings): void
    {
        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('w', self::WORD);
        $body = $xpath->query('/w:document/w:body')->item(0);
        if (! $body instanceof DOMElement) {
            return;
        }

        $paragraphs = [];
        if ($sectionName === 'header') {
            foreach ($body->childNodes as $block) {
                if (! $block instanceof DOMElement || $block->localName === 'sectPr') {
                    continue;
                }
                $text = trim($block->textContent);
                if ($block->localName === 'tbl' || preg_match('/^(?:Note\s*:|[1-9][.)]\s|INCOMPLETE\s+GRADE\b)/iu', $text)) {
                    break;
                }
                foreach ($xpath->query('.//w:p', $block) as $paragraph) {
                    $paragraphs[] = $paragraph;
                }
            }
        } else {
            foreach ($xpath->query('/w:document/w:body/w:p') as $paragraph) {
                if (preg_match('/(?:Doc\.?\s*Code\s*:|(?:REGISTRAR|INSTRUCTOR|STUDENT)[^\r\n]*COPY)/iu', $paragraph->textContent)) {
                    $paragraphs[] = $paragraph;
                }
            }
        }

        foreach ($paragraphs as $paragraph) {
            foreach ($xpath->query('.//w:r', $paragraph) as $run) {
                $properties = $xpath->query('w:rPr', $run)->item(0);
                if ($properties === null) {
                    $properties = $run->insertBefore($document->createElementNS(self::WORD, 'w:rPr'), $run->firstChild);
                }
                $bold = in_array($settings['style'] ?? 'regular', ['bold', 'bold_italic'], true) ? '1' : '0';
                $italic = in_array($settings['style'] ?? 'regular', ['italic', 'bold_italic'], true) ? '1' : '0';
                $size = (string) (($settings['size'] ?? 10) * 2);
                $this->setProperty($properties, 'rFonts', array_fill_keys(['ascii', 'hAnsi', 'eastAsia', 'cs'], $settings['font'] ?? 'Aptos'));
                foreach (['b' => $bold, 'bCs' => $bold, 'i' => $italic, 'iCs' => $italic,
                    'color' => ltrim($settings['color'] ?? '#000000', '#'), 'sz' => $size, 'szCs' => $size] as $name => $value) {
                    $this->setProperty($properties, $name, ['val' => $value]);
                }
            }
        }
    }

    private function compactMottoSpacing(DOMXPath $xpath): void
    {
        foreach ($xpath->query('//w:tc/w:p') as $paragraph) {
            if (! preg_match('/^\s*Excellence\s*\|\s*Service\s*\|/iu', $paragraph->textContent)) {
                continue;
            }

            $previous = $xpath->query('preceding-sibling::*[1][self::w:p]', $paragraph)->item(0);
            while ($previous && ! preg_match('/[^\p{Z}\s]/u', $previous->textContent)
                && ! $xpath->query('w:*[not(self::w:pPr or self::w:r)] | w:r/*[not(self::w:rPr or self::w:t)]', $previous)->length) {
                $previous->parentNode->removeChild($previous);
                $previous = $xpath->query('preceding-sibling::*[1][self::w:p]', $paragraph)->item(0);
            }

            $document = $paragraph->ownerDocument;
            $properties = $xpath->query('w:pPr', $paragraph)->item(0)
                ?? $paragraph->insertBefore($document->createElementNS(self::WORD, 'w:pPr'), $paragraph->firstChild);
            $spacing = $xpath->query('w:spacing', $properties)->item(0);
            if ($spacing === null) {
                $before = $xpath->query('w:ind | w:contextualSpacing | w:mirrorIndents | w:suppressOverlap | w:jc | w:textDirection | w:textAlignment | w:textboxTightWrap | w:outlineLvl | w:divId | w:cnfStyle | w:rPr | w:sectPr | w:pPrChange', $properties)->item(0);
                $spacing = $properties->insertBefore($document->createElementNS(self::WORD, 'w:spacing'), $before);
            }
            foreach (['beforeLines', 'afterLines', 'beforeAutospacing', 'afterAutospacing'] as $attribute) {
                $spacing->removeAttributeNS(self::WORD, $attribute);
            }
            foreach (['before' => '40', 'after' => '0', 'line' => '240', 'lineRule' => 'auto'] as $attribute => $value) {
                $spacing->setAttributeNS(self::WORD, 'w:'.$attribute, $value);
            }
        }
    }

    private function embeddedEdits(ZipArchive $package, string $part, array $edits): array
    {
        $path = 'word/_rels/'.basename($part).'.rels';
        if ($edits === [] || $package->locateName($path, ZipArchive::FL_UNCHANGED) === false) {
            return [];
        }

        $relationships = $this->loadPackageXml($package, $path, ZipArchive::FL_UNCHANGED);
        $matches = [];
        foreach ($relationships->documentElement->childNodes as $link) {
            if (! $link instanceof DOMElement || $link->getAttribute('TargetMode') === 'External'
                || ! str_ends_with($link->getAttribute('Type'), '/image')) {
                continue;
            }
            $target = $link->getAttribute('Target');
            if (! preg_match('~^(?:/word/)?media/[^/]+\.(png|jpe?g|gif|webp)$~iD', $target)) {
                continue;
            }
            $media = str_starts_with($target, '/') ? substr($target, 1) : 'word/'.$target;
            $entry = $package->statName($media);
            if (! $entry || $entry['size'] > 2 * 1024 * 1024) {
                continue;
            }
            $bytes = $package->getFromName($media);
            $hash = is_string($bytes) ? hash('sha256', $bytes) : null;
            if ($hash !== null && isset($edits[$hash])
                && (! empty($edits[$hash]['positioned']) || ! empty($edits[$hash]['removed']))
                && ($dimensions = @getimagesizefromstring($bytes))) {
                $matches[$link->getAttribute('Id')] = $edits[$hash] + [
                    'hash' => $hash,
                    'width' => $dimensions[0] * 9525,
                    'height' => $dimensions[1] * 9525,
                ];
            }
        }

        return $matches;
    }

    private function moveEmbeddedImages(
        DOMDocument $part,
        array $edits,
        int $nextId,
        ?string $spacer,
        ?DOMElement &$anchorParagraph,
    ): void
    {
        $xpath = new DOMXPath($part);
        $xpath->registerNamespace('a', 'http://schemas.openxmlformats.org/drawingml/2006/main');
        $xpath->registerNamespace('v', 'urn:schemas-microsoft-com:vml');
        $moved = [];
        foreach ($xpath->query('//a:blip | //v:imagedata') as $reference) {
            $relationship = $reference->getAttributeNS(self::OFFICE_REL, 'embed') ?: $reference->getAttributeNS(self::OFFICE_REL, 'id');
            $edit = $edits[$relationship] ?? null;
            if ($edit === null) {
                continue;
            }
            for ($drawing = $reference->parentNode; $drawing instanceof DOMElement; $drawing = $drawing->parentNode) {
                if ($drawing->namespaceURI !== self::WORD || ! in_array($drawing->localName, ['drawing', 'pict'], true)) {
                    continue;
                }
                $extent = $drawing->getElementsByTagNameNS(self::DRAWING, 'extent')->item(0);
                $width = (int) $extent?->getAttribute('cx') ?: $edit['width'];
                $height = (int) $extent?->getAttribute('cy') ?: $edit['height'];
                if (($edit['standard_width'] ?? 0) > 0 && ($edit['standard_height'] ?? 0) > 0) {
                    $width = (int) $edit['standard_width'];
                    $height = (int) $edit['standard_height'];
                }
                if (! empty($edit['removed'])) {
                    $drawing->parentNode?->removeChild($drawing);
                    break;
                }
                $attribute = $reference->hasAttributeNS(self::OFFICE_REL, 'embed') ? 'embed' : 'id';
                $reference->setAttributeNS(self::OFFICE_REL, 'r:'.$attribute, $spacer);
                $targetParagraph = $part->documentElement->localName === 'document'
                    ? $this->paragraphForNode($reference)
                    : $anchorParagraph;
                $moveKey = $part->documentElement->localName === 'document' && $targetParagraph !== null
                    ? $edit['hash'].':'.spl_object_id($targetParagraph)
                    : $edit['hash'];
                if (isset($moved[$moveKey])) {
                    break;
                }

                $scale = ($edit['scale'] ?? 100) / 100;
                if (($edit['standard_width'] ?? 0) > 0) {
                    $scale = min($scale, 5943600 / $width, 1280160 / $height);
                }
                $width = (int) round($width * $scale);
                $height = (int) round($height * $scale);
                $moved[$moveKey] = [
                    'relationship' => $relationship,
                    'id' => $nextId++,
                    'width' => $width,
                    'height' => $height,
                    'left' => (int) round((5943600 - $width) * $edit['x'] / 100),
                    'top' => (int) round((1280160 - $height) * $edit['y'] / 100),
                    'anchor' => $targetParagraph,
                ];
                break;
            }
        }
        foreach ($moved as $image) {
            $target = $image['anchor'] ?? $anchorParagraph;
            unset($image['anchor']);
            $this->insertImage($part, $image, $target);
        }
    }

    private function paragraphForNode(DOMNode $node): ?DOMElement
    {
        for ($parent = $node->parentNode; $parent instanceof DOMElement; $parent = $parent->parentNode) {
            if ($parent->namespaceURI === self::WORD && $parent->localName === 'p') {
                return $parent;
            }
        }

        return null;
    }

    private function addImage(ZipArchive $package, DOMDocument $types, string $section, array $image, ?UploadedFile $upload): array
    {
        $bytes = $upload?->getContent() ?? Storage::disk('local')->get($image['path']);
        if (! is_string($bytes)) {
            throw new RuntimeException('The published header or footer image is missing.');
        }
        $name = 'qams-'.$section.'-'.substr(hash('sha256', $bytes), 0, 16).'.'.$image['extension'];
        $this->packageImage($package, $types, $name, $image['extension'], $bytes);

        $hash = hash('sha256', $bytes);
        [$baseWidth, $baseHeight] = self::STANDARD_LOGO_SIZES[$section][$hash]
            ?? [$image['width'], $image['height']];
        $scale = ($image['scale'] ?? 100) / 100;
        $scale = min($scale, 5943600 / $baseWidth, 1280160 / $baseHeight);

        $width = (int) round($baseWidth * $scale);
        $height = (int) round($baseHeight * $scale);

        return [
            'name' => $name, 'width' => $width, 'height' => $height,
            'left' => (int) round((5943600 - $width) * ($image['x'] ?? 50) / 100),
            'top' => (int) round((1280160 - $height) * ($image['y'] ?? 0) / 100),
        ];
    }

    private function packageImage(ZipArchive $package, DOMDocument $types, string $name, string $extension, string $bytes): void
    {
        $path = 'word/media/'.$name;
        if ($package->locateName($path) !== false) {
            return;
        }
        $override = $types->createElementNS(self::TYPES, 'Override');
        $override->setAttribute('PartName', '/'.$path);
        $override->setAttribute('ContentType', $extension === 'png' ? 'image/png' : 'image/jpeg');
        $types->documentElement->appendChild($override);
        if (! $package->addFromString($path, $bytes)) {
            throw new RuntimeException('Could not package the branding image.');
        }
    }

    private function linkImage(DOMDocument $xml, string $name): string
    {
        $relationship = 'rIdQams'.substr(hash('sha256', $name), 0, 16);
        foreach ($xml->documentElement->childNodes as $item) {
            if ($item instanceof DOMElement && $item->getAttribute('Id') === $relationship) {
                return $relationship;
            }
        }
        $node = $xml->createElementNS(self::PACKAGE_REL, 'Relationship');
        $node->setAttribute('Id', $relationship);
        $node->setAttribute('Type', 'http://schemas.openxmlformats.org/officeDocument/2006/relationships/image');
        $node->setAttribute('Target', 'media/'.$name);
        $xml->documentElement->appendChild($node);
        return $relationship;
    }

    private function loadPackageXml(ZipArchive $package, string $path, int $flags = 0): DOMDocument
    {
        $contents = $package->getFromName($path, 8 * 1024 * 1024, $flags);
        $xml = new DOMDocument();
        if (! $contents || ! $xml->loadXML($contents, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING) || $xml->doctype !== null) {
            throw new RuntimeException('Could not read the Word package manifest.');
        }

        return $xml;
    }

    private function insertImage(DOMDocument $part, array $image, ?DOMElement &$anchorParagraph): void
    {
        ['width' => $width, 'height' => $height, 'relationship' => $relationship, 'id' => $id, 'left' => $left, 'top' => $top] = $image;
        $relationship = htmlspecialchars($relationship, ENT_QUOTES | ENT_XML1, 'UTF-8');
        $imageMarkup = $part->createDocumentFragment();
        $imageMarkup->appendXML(<<<XML
            <w:r xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"
                xmlns:wp="http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing"
                xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main"
                xmlns:pic="http://schemas.openxmlformats.org/drawingml/2006/picture"
                xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">
              <w:drawing><wp:anchor distT="0" distB="0" distL="0" distR="0" simplePos="0" relativeHeight="251658240" behindDoc="0" locked="0" layoutInCell="1" allowOverlap="1">
                <wp:simplePos x="0" y="0"/>
                <wp:positionH relativeFrom="column"><wp:posOffset>$left</wp:posOffset></wp:positionH>
                <wp:positionV relativeFrom="paragraph"><wp:posOffset>$top</wp:posOffset></wp:positionV>
                <wp:extent cx="$width" cy="$height"/>
                <wp:wrapNone/>
                <wp:docPr id="$id" name="Quality Forms branding image"/>
                <wp:cNvGraphicFramePr><a:graphicFrameLocks noChangeAspect="1"/></wp:cNvGraphicFramePr>
                <a:graphic><a:graphicData uri="http://schemas.openxmlformats.org/drawingml/2006/picture">
                  <pic:pic>
                    <pic:nvPicPr><pic:cNvPr id="0" name="Branding image"/><pic:cNvPicPr/></pic:nvPicPr>
                    <pic:blipFill><a:blip r:embed="$relationship"/><a:stretch><a:fillRect/></a:stretch></pic:blipFill>
                    <pic:spPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="$width" cy="$height"/></a:xfrm><a:prstGeom prst="rect"><a:avLst/></a:prstGeom></pic:spPr>
                  </pic:pic>
                </a:graphicData></a:graphic>
              </wp:anchor></w:drawing>
            </w:r>
            XML);
        if ($anchorParagraph === null) {
            if ($part->documentElement->localName === 'document') {
                $xpath = new DOMXPath($part);
                $xpath->registerNamespace('w', self::WORD);
                $first = $xpath->query('/w:document/w:body/w:p[1]')->item(0);
            } else {
                $first = $part->documentElement->firstElementChild;
            }
            if ($first?->namespaceURI === self::WORD && $first->localName === 'p') {
                $anchorParagraph = $first;
            } else {
                $anchorParagraph = $part->createElementNS(self::WORD, 'w:p');
                $properties = $anchorParagraph->appendChild($part->createElementNS(self::WORD, 'w:pPr'));
                $spacing = $properties->appendChild($part->createElementNS(self::WORD, 'w:spacing'));
                foreach (['before' => '0', 'after' => '0', 'line' => '1', 'lineRule' => 'exact'] as $name => $value) {
                    $spacing->setAttributeNS(self::WORD, 'w:'.$name, $value);
                }
                if ($part->documentElement->localName === 'document') {
                    $body = $xpath->query('/w:document/w:body')->item(0);
                    $body?->insertBefore($anchorParagraph, $body->firstChild);
                } else {
                    $part->documentElement->insertBefore($anchorParagraph, $part->documentElement->firstChild);
                }
            }
        }
        $anchorParagraph->appendChild($imageMarkup);
    }

    private function setProperty(DOMElement $properties, string $name, array $attributes): void
    {
        foreach (iterator_to_array($properties->getElementsByTagNameNS(self::WORD, $name)) as $existing) {
            if ($existing->parentNode === $properties) {
                $properties->removeChild($existing);
            }
        }

        $element = $properties->ownerDocument->createElementNS(self::WORD, 'w:'.$name);
        foreach ($attributes as $key => $value) {
            $element->setAttributeNS(self::WORD, 'w:'.$key, $value);
        }

        $rank = array_search($name, self::PROPERTY_ORDER, true);
        foreach ($properties->childNodes as $child) {
            if ($child instanceof DOMElement) {
                $childRank = array_search($child->localName, self::PROPERTY_ORDER, true);
                if ($childRank === false || $childRank > $rank) {
                    $properties->insertBefore($element, $child);

                    return;
                }
            }
        }
        $properties->appendChild($element);
    }
}
