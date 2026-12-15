<?php
declare(strict_types=1);

/**
 * Minimal .xlsx reader (ZipArchive + DOM; no Composer dependency).
 *
 * Returns sheets in workbook order:
 *   [ ['name' => string, 'rows' => [ ['row' => int, 'cells' => [colIndex => string]], ... ]], ... ]
 * Empty cells are omitted; 'row' is the Excel row number.
 *
 * @throws RuntimeException when the file is missing or not a readable .xlsx workbook.
 */
function xlsx_read_workbook(string $path, int $maxRowsPerSheet = 10000): array
{
    if (!is_file($path) || !is_readable($path)) {
        throw new RuntimeException('The Excel file could not be read.');
    }
    if (!class_exists('ZipArchive')) {
        throw new RuntimeException('The PHP zip extension is required to read .xlsx files. Enable extension=zip in php.ini.');
    }
    $zip = new ZipArchive();
    if ($zip->open($path) !== true) {
        throw new RuntimeException('The file is not a valid .xlsx workbook. In Excel use Save As > Excel Workbook (.xlsx) and try again.');
    }

    try {
        $shared = [];
        $sharedXml = $zip->getFromName('xl/sharedStrings.xml');
        if (is_string($sharedXml) && $sharedXml !== '') {
            $dom = new DOMDocument();
            if (!@$dom->loadXML($sharedXml, LIBXML_NONET | LIBXML_COMPACT)) {
                throw new RuntimeException('The workbook shared strings are unreadable.');
            }
            foreach ($dom->getElementsByTagNameNS('*', 'si') as $si) {
                $shared[] = xlsx_collect_text($si);
            }
        }

        $rels = [];
        $relsXml = $zip->getFromName('xl/_rels/workbook.xml.rels');
        if (is_string($relsXml) && $relsXml !== '') {
            $dom = new DOMDocument();
            if (@$dom->loadXML($relsXml, LIBXML_NONET | LIBXML_COMPACT)) {
                foreach ($dom->getElementsByTagNameNS('*', 'Relationship') as $rel) {
                    $rels[$rel->getAttribute('Id')] = $rel->getAttribute('Target');
                }
            }
        }

        $wbXml = $zip->getFromName('xl/workbook.xml');
        if (!is_string($wbXml) || $wbXml === '') {
            throw new RuntimeException('The file is not a valid .xlsx workbook. In Excel use Save As > Excel Workbook (.xlsx) and try again.');
        }
        $wb = new DOMDocument();
        if (!@$wb->loadXML($wbXml, LIBXML_NONET | LIBXML_COMPACT)) {
            throw new RuntimeException('The workbook is unreadable.');
        }

        $sheets = [];
        $index = 0;
        foreach ($wb->getElementsByTagNameNS('*', 'sheet') as $sheetEl) {
            $index++;
            $name = $sheetEl->getAttribute('name');
            $rid = '';
            foreach ($sheetEl->attributes as $attr) {
                if ($attr->localName === 'id') {
                    $rid = $attr->value;
                    break;
                }
            }
            $target = $rels[$rid] ?? ('worksheets/sheet' . $index . '.xml');
            $sheetXml = $zip->getFromName(xlsx_resolve_target($target));
            if (!is_string($sheetXml) || $sheetXml === '') {
                continue;
            }
            $sheets[] = [
                'name' => $name,
                'rows' => xlsx_parse_sheet($sheetXml, $shared, $name, $maxRowsPerSheet),
            ];
        }
        if (!$sheets) {
            throw new RuntimeException('The workbook has no readable worksheets.');
        }
        return $sheets;
    } finally {
        $zip->close();
    }
}

function xlsx_resolve_target(string $target): string
{
    $target = str_replace('\\', '/', $target);
    if (str_starts_with($target, '/')) {
        return ltrim($target, '/');
    }
    $parts = explode('/', 'xl/' . $target);
    $out = [];
    foreach ($parts as $part) {
        if ($part === '' || $part === '.') {
            continue;
        }
        if ($part === '..') {
            array_pop($out);
            continue;
        }
        $out[] = $part;
    }
    return implode('/', $out);
}

function xlsx_collect_text(DOMNode $node): string
{
    $text = '';
    foreach ($node->getElementsByTagNameNS('*', 't') as $t) {
        $text .= $t->textContent;
    }
    return $text;
}

function xlsx_col_index(string $letters): int
{
    $number = 0;
    $len = strlen($letters);
    for ($i = 0; $i < $len; $i++) {
        $number = $number * 26 + (ord($letters[$i]) - 64);
    }
    return $number - 1;
}

function xlsx_parse_sheet(string $xml, array $shared, string $sheetName, int $maxRows): array
{
    $dom = new DOMDocument();
    if (!@$dom->loadXML($xml, LIBXML_NONET | LIBXML_COMPACT)) {
        throw new RuntimeException('Worksheet "' . $sheetName . '" is unreadable.');
    }
    $xpath = new DOMXPath($dom);
    $rowNodes = $xpath->query('//*[local-name()="sheetData"]/*[local-name()="row"]');
    $rows = [];
    $rowNumber = 0;
    if ($rowNodes !== false) {
        foreach ($rowNodes as $rowNode) {
            if (!$rowNode instanceof DOMElement) {
                continue;
            }
            $rowNumber = $rowNode->hasAttribute('r') ? (int)$rowNode->getAttribute('r') : $rowNumber + 1;
            $cells = [];
            $col = -1;
            foreach ($rowNode->childNodes as $cellNode) {
                if (!$cellNode instanceof DOMElement || $cellNode->localName !== 'c') {
                    continue;
                }
                $ref = $cellNode->getAttribute('r');
                if ($ref !== '' && preg_match('/^([A-Z]+)/i', $ref, $m)) {
                    $col = xlsx_col_index(strtoupper($m[1]));
                } else {
                    $col++;
                }
                $value = xlsx_cell_value($cellNode, $shared);
                if ($value !== null) {
                    $cells[$col] = $value;
                }
            }
            $hasContent = false;
            foreach ($cells as $value) {
                if (trim($value) !== '') {
                    $hasContent = true;
                    break;
                }
            }
            if (!$hasContent) {
                continue;
            }
            if (count($rows) >= $maxRows) {
                throw new RuntimeException('Worksheet "' . $sheetName . '" has more than ' . $maxRows . ' rows; split the library into smaller files.');
            }
            ksort($cells);
            $rows[] = ['row' => $rowNumber, 'cells' => $cells];
        }
    }
    return $rows;
}

function xlsx_cell_value(DOMElement $cell, array $shared): ?string
{
    $type = $cell->getAttribute('t');
    $raw = null;
    $inline = null;
    foreach ($cell->childNodes as $child) {
        if (!$child instanceof DOMElement) {
            continue;
        }
        if ($child->localName === 'v' && $raw === null) {
            $raw = $child->textContent;
        } elseif ($child->localName === 'is' && $inline === null) {
            $inline = $child;
        }
    }
    if ($type === 'inlineStr') {
        return $inline !== null ? xlsx_collect_text($inline) : ($raw ?? null);
    }
    if ($raw === null) {
        return null;
    }
    if ($type === 's') {
        return $shared[(int)$raw] ?? null;
    }
    if ($type === 'e') {
        return null;
    }
    if ($type === 'b') {
        return $raw === '1' ? 'TRUE' : 'FALSE';
    }
    return $raw;
}
