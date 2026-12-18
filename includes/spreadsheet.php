<?php

/** Read the first worksheet of an XLSX workbook as header-keyed rows. */
function read_xlsx_rows(string $path): array
{
    if (!class_exists(ZipArchive::class)) {
        throw new RuntimeException('XLSX uploads require the PHP zip extension.');
    }

    $archive = new ZipArchive();
    if ($archive->open($path) !== true) {
        throw new RuntimeException('The Excel workbook could not be opened.');
    }

    try {
        $workbook = read_xlsx_xml($archive, 'xl/workbook.xml');
        $relationships = read_xlsx_xml($archive, 'xl/_rels/workbook.xml.rels');
        if (!isset($workbook->sheets->sheet[0])) {
            throw new RuntimeException('The workbook has no worksheets.');
        }
        $relationship_id = (string) $workbook->sheets->sheet[0]->attributes(
            'http://schemas.openxmlformats.org/officeDocument/2006/relationships'
        )['id'];
        $sheet_path = '';
        foreach ($relationships->Relationship as $relationship) {
            if ((string) $relationship['Id'] === $relationship_id) {
                $target = ltrim((string) $relationship['Target'], '/');
                if (str_starts_with($target, 'xl/')) {
                    $sheet_path = $target;
                } elseif (str_starts_with($target, 'worksheets/') && !str_contains($target, '..')) {
                    $sheet_path = 'xl/' . $target;
                }
                break;
            }
        }
        if ($sheet_path === '') {
            throw new RuntimeException('The workbook has no readable first worksheet.');
        }

        $sheet = read_xlsx_xml($archive, $sheet_path);
        $shared_strings = [];
        if ($archive->locateName('xl/sharedStrings.xml') !== false) {
            $strings = read_xlsx_xml($archive, 'xl/sharedStrings.xml');
            foreach ($strings->si as $item) {
                $text = '';
                if (isset($item->t)) {
                    $text = (string) $item->t;
                } else {
                    foreach ($item->r as $run) {
                        $text .= (string) $run->t;
                    }
                }
                $shared_strings[] = $text;
            }
        }

        if (!isset($sheet->sheetData)) {
            throw new RuntimeException('The first worksheet contains no tabular data.');
        }
        $grid = [];
        foreach ($sheet->sheetData->row as $row) {
            $row_number = (int) $row['r'];
            foreach ($row->c as $cell) {
                $column = xlsx_column_index((string) $cell['r']);
                $type = (string) $cell['t'];
                $value = isset($cell->v) ? (string) $cell->v : '';
                if ($type === 's') {
                    $value = $shared_strings[(int) $value] ?? '';
                } elseif ($type === 'inlineStr') {
                    $value = (string) ($cell->is->t ?? '');
                }
                $grid[$row_number][$column] = $value;
            }
        }

        if (!$grid) {
            return [];
        }
        ksort($grid);
        $header_row = array_shift($grid);
        if (!$header_row) {
            return [];
        }
        ksort($header_row);
        $headers = [];
        for ($column = 1, $max = max(array_keys($header_row)); $column <= $max; $column++) {
            $headers[$column] = trim((string) ($header_row[$column] ?? ''));
        }
        if (isset($headers[1])) {
            $headers[1] = preg_replace('/^\xEF\xBB\xBF/', '', $headers[1]);
        }

        $rows = [];
        foreach ($grid as $cells) {
            $row = [];
            foreach ($headers as $column => $header) {
                if ($header !== '') {
                    $row[$header] = trim((string) ($cells[$column] ?? ''));
                }
            }
            if (array_filter($row, static fn($value) => $value !== '')) {
                $rows[] = $row;
            }
        }
        return $rows;
    } finally {
        $archive->close();
    }
}

/** Parse a workbook XML part without allowing network access. */
function read_xlsx_xml(ZipArchive $archive, string $part): SimpleXMLElement
{
    $content = $archive->getFromName($part);
    if ($content === false || strlen($content) > 10 * 1024 * 1024) {
        throw new RuntimeException('The Excel workbook contains an invalid or oversized part.');
    }
    $previous_error_mode = libxml_use_internal_errors(true);
    try {
        $xml = simplexml_load_string($content, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOBLANKS);
        if (!$xml) {
            throw new RuntimeException('The Excel workbook contains invalid XML.');
        }
        return $xml;
    } finally {
        libxml_clear_errors();
        libxml_use_internal_errors($previous_error_mode);
    }
}

/** Convert an XLSX cell reference to a one-based column number. */
function xlsx_column_index(string $reference): int
{
    preg_match('/^[A-Z]+/i', $reference, $matches);
    $index = 0;
    foreach (str_split(strtoupper($matches[0] ?? '')) as $letter) {
        $index = $index * 26 + ord($letter) - 64;
    }
    return $index;
}
