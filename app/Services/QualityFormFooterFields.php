<?php

namespace App\Services;

use DOMElement;
use DOMXPath;

class QualityFormFooterFields
{
    private const WORD = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';

    public function lines(DOMElement $paragraph): array
    {
        $xpath = new DOMXPath($paragraph->ownerDocument);
        $xpath->registerNamespace('w', self::WORD);
        $groups = [[]];
        foreach ($xpath->query('.//w:t | .//w:br | .//w:cr', $paragraph) as $node) {
            if ($node->localName === 't') {
                $groups[array_key_last($groups)][] = $node;
            } else {
                $groups[] = [];
            }
        }

        $lines = [];
        foreach ($groups as $nodes) {
            $text = implode('', array_map(fn ($node) => $node->textContent, $nodes));
            if (preg_match('/^(\s*(Doc\.?\s*Code|Revision|Date)\s*:\s*)(.*)$/iu', $text, $match)) {
                $field = match (strtolower($match[2])) {
                    'date' => 'date',
                    'revision' => 'revision',
                    default => 'code',
                };
                $lines[] = ['field' => $field, 'label' => $match[1], 'value' => $match[3], 'nodes' => $nodes];
            } elseif (trim($text) !== '') {
                return [];
            }
        }

        return $lines;
    }

    public function apply(DOMElement $paragraph, array $fields): void
    {
        foreach ($this->lines($paragraph) as $line) {
            if (! array_key_exists($line['field'], $fields)) {
                continue;
            }
            $remaining = mb_strlen($line['label']);
            $inserted = false;
            foreach ($line['nodes'] as $node) {
                $text = $node->textContent;
                $length = mb_strlen($text);
                if ($remaining >= $length && $node !== $line['nodes'][array_key_last($line['nodes'])]) {
                    $remaining -= $length;
                    continue;
                }
                $node->textContent = mb_substr($text, 0, $remaining).($inserted ? '' : $fields[$line['field']]);
                $inserted = true;
                $remaining = 0;
            }
        }
    }

    public function bodyFields(DOMElement $paragraph): array
    {
        $xpath = new DOMXPath($paragraph->ownerDocument);
        $xpath->registerNamespace('w', self::WORD);
        $fields = [];
        foreach ($xpath->query('.//w:t', $paragraph) as $node) {
            if (! preg_match('/^(\s*(Doc\.?\s*Code|Revision|Date)\s*:\s*)(.*)$/iu', $node->textContent, $match)) {
                continue;
            }
            $field = match (strtolower($match[2])) {
                'date' => 'date',
                'revision' => 'revision',
                default => 'code',
            };
            $fields[$field] ??= ['field' => $field, 'label' => $match[1], 'value' => $match[3]];
        }

        return array_values($fields);
    }

    public function applyBodyFields(DOMElement $paragraph, array $fields): void
    {
        $xpath = new DOMXPath($paragraph->ownerDocument);
        $xpath->registerNamespace('w', self::WORD);
        foreach ($xpath->query('.//w:t', $paragraph) as $node) {
            if (! preg_match('/^(\s*(Doc\.?\s*Code|Revision|Date)\s*:\s*)(.*)$/iu', $node->textContent, $match)) {
                continue;
            }
            $field = match (strtolower($match[2])) {
                'date' => 'date',
                'revision' => 'revision',
                default => 'code',
            };
            if (array_key_exists($field, $fields)) {
                $node->textContent = $match[1].$fields[$field];
            }
        }
    }
}
