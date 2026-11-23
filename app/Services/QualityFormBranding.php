<?php

namespace App\Services;

use App\Models\QualityFormDocument;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;
use ZipArchive;

class QualityFormBranding
{
    public function __construct(private QualityFormFooterFields $footerFields) {}

    private const WORD = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
    private const PACKAGE_REL = 'http://schemas.openxmlformats.org/package/2006/relationships';
    private const TYPES = 'http://schemas.openxmlformats.org/package/2006/content-types';
    private const OFFICE_REL = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    private const DRAWING = 'http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing';

    private const PROPERTY_ORDER = [
        'rStyle', 'rFonts', 'b', 'bCs', 'i', 'iCs', 'caps', 'smallCaps', 'strike', 'dstrike',
        'outline', 'shadow', 'emboss', 'imprint', 'noProof', 'snapToGrid', 'vanish', 'webHidden',
        'color', 'spacing', 'w', 'kern', 'position', 'sz', 'szCs',
    ];

    public function brandedCopy(
        QualityFormDocument $document,
        ?array $settings,
        array $uploadedImages = [],
        bool $uniformTypography = false,
    ): string
    {
        $source = Storage::disk('local')->path($document->currentStoragePath());
        $copy = tempnam(sys_get_temp_dir(), 'qf-');
        if ($copy === false) {
            throw new RuntimeException('Could not create a temporary Word copy.');
        }

        try {
            if (! copy($source, $copy)) {
                throw new RuntimeException('Could not read the original Word file.');
            }
            $package = new ZipArchive();
            if ($package->open($copy) !== true) {
                throw new RuntimeException('Could not open the Word file.');
            }

            try {
                $images = [];
                $types = null;
                foreach (['header', 'footer'] as $section) {
                    if (! empty($settings[$section]['image'])) {
                        $types ??= $this->loadPackageXml($package, '[Content_Types].xml');
                        $images[$section] = $this->addImage(
                            $package, $types, $section, $settings[$section]['image'], $uploadedImages[$section] ?? null
                        );
                    }
                }
                for ($index = 0, $count = $package->numFiles; $index < $count; $index++) {
                    $name = $package->getNameIndex($index);
                    if (! preg_match('~^word/(header|footer)[^/]*\.xml$~', $name, $part)) {
                        if ($uniformTypography && !$document->latestFileRevision && preg_match('~^word/(?:document|styles|footnotes|endnotes|theme/theme\d+)\.xml$~', $name)) {
                            $xml = $package->getFromIndex($index);
                            if ($xml !== false && ($updated = $this->useAptos($xml, $uniformTypography)) !== $xml
                                && ! $package->addFromString($name, $updated)) {
                                throw new RuntimeException('Could not update the Word font references.');
                            }
                        }
                        continue;
                    }

                    $xml = $package->getFromIndex($index, 8 * 1024 * 1024);
                    if ($settings === null) {
                        if ($xml !== false && ($updated = $this->useAptos($xml, false)) !== $xml
                            && ! $package->addFromString($name, $updated)) {
                            throw new RuntimeException('Could not update the Word font references.');
                        }
                        continue;
                    }
                    $image = $images[$part[1]] ?? null;
                    $section = $settings[$part[1]];
                    if ($part[1] === 'footer') {
                        $section['document_fields'] = $settings['document_fields'][$document->id] ?? [];
                    }
                    $edits = $this->embeddedEdits($package, $name, $section['embedded_images'] ?? []);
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
                    if (! $package->addFromString($name, $this->useAptos($styled, false))) {
                        throw new RuntimeException('Could not update the Word header or footer.');
                    }
                }
                if ($types !== null && ! $package->addFromString('[Content_Types].xml', $types->saveXML())) {
                    throw new RuntimeException('Could not update the Word package manifest.');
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

        if ($edits !== []) {
            $this->moveEmbeddedImages($part, $edits, 2000000 + $partIndex * 100, $spacer);
        }

        if ($image !== null) {
            $this->insertImage($part, $image);
        }

        $xpath = new DOMXPath($part);
        $xpath->registerNamespace('w', self::WORD);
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
            if ($hash !== null && isset($edits[$hash]) && ($dimensions = @getimagesizefromstring($bytes))) {
                $matches[$link->getAttribute('Id')] = $edits[$hash] + [
                    'hash' => $hash,
                    'width' => $dimensions[0] * 9525,
                    'height' => $dimensions[1] * 9525,
                ];
            }
        }

        return $matches;
    }

    private function moveEmbeddedImages(DOMDocument $part, array $edits, int $nextId, ?string $spacer): void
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
                if (! empty($edit['removed'])) {
                    $drawing->parentNode?->removeChild($drawing);
                    break;
                }
                $attribute = $reference->hasAttributeNS(self::OFFICE_REL, 'embed') ? 'embed' : 'id';
                $reference->setAttributeNS(self::OFFICE_REL, 'r:'.$attribute, $spacer);
                if (isset($moved[$edit['hash']])) {
                    break;
                }

                $scale = min(1, 5943600 / $width, 1280160 / $height);
                $width = (int) round($width * $scale);
                $height = (int) round($height * $scale);
                $moved[$edit['hash']] = [
                    'relationship' => $relationship,
                    'id' => $nextId++,
                    'width' => $width,
                    'height' => $height,
                    'left' => (int) round((5943600 - $width) * $edit['x'] / 100),
                    'top' => (int) round((1280160 - $height) * $edit['y'] / 100),
                ];
                break;
            }
        }
        foreach ($moved as $image) {
            $this->insertImage($part, $image);
        }
    }

    private function addImage(ZipArchive $package, DOMDocument $types, string $section, array $image, ?UploadedFile $upload): array
    {
        $bytes = $upload?->getContent() ?? Storage::disk('local')->get($image['path']);
        if (! is_string($bytes)) {
            throw new RuntimeException('The published header or footer image is missing.');
        }
        $name = 'qams-'.$section.'-'.substr(hash('sha256', $bytes), 0, 16).'.'.$image['extension'];
        $this->packageImage($package, $types, $name, $image['extension'], $bytes);

        $scale = min(1508760 / $image['width'], 594360 / $image['height']);

        $width = (int) round($image['width'] * $scale);
        $height = (int) round($image['height'] * $scale);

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

    private function insertImage(DOMDocument $part, array $image): void
    {
        ['width' => $width, 'height' => $height, 'relationship' => $relationship, 'id' => $id, 'left' => $left, 'top' => $top] = $image;
        $relationship = htmlspecialchars($relationship, ENT_QUOTES | ENT_XML1, 'UTF-8');
        $imageMarkup = $part->createDocumentFragment();
        $imageMarkup->appendXML(<<<XML
            <w:p xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"
                xmlns:wp="http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing"
                xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main"
                xmlns:pic="http://schemas.openxmlformats.org/drawingml/2006/picture"
                xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">
              <w:pPr><w:spacing w:before="0" w:after="0" w:line="20" w:lineRule="exact"/></w:pPr>
              <w:r><w:drawing><wp:anchor distT="0" distB="0" distL="0" distR="0" simplePos="0" relativeHeight="251658240" behindDoc="0" locked="0" layoutInCell="1" allowOverlap="1">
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
              </wp:anchor></w:drawing></w:r>
            </w:p>
            XML);
        $part->documentElement->insertBefore($imageMarkup, $part->documentElement->firstChild);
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
