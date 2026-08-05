<?php
/**
 * Minimal, dependency-free .xlsx reader for bulk roster import
 * (admin/manage_class_roster.php). Reads the first worksheet's cell values
 * as plain strings -- good enough for the simple "email [, username]"
 * column layout this app expects, not a general-purpose spreadsheet
 * library (no formulas, styles, multiple sheets, merged cells, etc.).
 *
 * .xlsx is a ZIP archive of XML files; this uses PHP's built-in
 * ZipArchive and SimpleXML (both standard extensions) instead of a
 * Composer package like PhpSpreadsheet, consistent with this app's
 * existing preference for dependency-free implementations of small,
 * well-specified formats (see includes/totp.php and
 * includes/report_card_render.php's print-CSS-instead-of-a-PDF-library
 * rationale for the same reasoning applied elsewhere).
 */

/** A..Z, AA..AZ, ... spreadsheet column letters to a 0-based index. */
function xlsx_column_letters_to_index(string $letters): int {
    $index = 0;
    for ($i = 0; $i < strlen($letters); $i++) {
        $index = $index * 26 + (ord(strtoupper($letters[$i])) - ord('A') + 1);
    }
    return $index - 1;
}

/**
 * @return array<int, array<int, string>> One array per row, cell values
 *         indexed 0..n by column position (gaps for genuinely empty cells
 *         are filled with '').
 * @throws RuntimeException if the file isn't a readable .xlsx / has no
 *         worksheet -- callers should catch this and show a friendly error
 *         rather than let it become an uncaught 500.
 */
function read_xlsx_rows(string $filePath): array {
    $zip = new ZipArchive();
    if ($zip->open($filePath) !== true) {
        throw new RuntimeException('Could not open the file as a .xlsx (zip) archive.');
    }

    // Shared strings: xlsx stores each distinct text value once in
    // xl/sharedStrings.xml and cells reference it by index, rather than
    // inlining every string directly in the sheet XML.
    $shared_strings = [];
    $shared_xml = $zip->getFromName('xl/sharedStrings.xml');
    if ($shared_xml !== false) {
        $shared = @simplexml_load_string($shared_xml);
        if ($shared !== false) {
            foreach ($shared->si as $si) {
                // A shared string is either a plain <t> or several <r><t>
                // "rich text" runs -- concatenate every <t> under this <si>
                // regardless of nesting so formatted text still reads whole.
                $text = '';
                foreach ($si->xpath('.//*[local-name()="t"]') as $t) {
                    $text .= (string) $t;
                }
                $shared_strings[] = $text;
            }
        }
    }

    // xl/worksheets/sheet1.xml is what every common tool (Excel, Google
    // Sheets export, LibreOffice, openpyxl) names the first sheet; fall
    // back to the first file under xl/worksheets/ for the rare writer that
    // names it differently, rather than failing outright.
    $sheet_xml = $zip->getFromName('xl/worksheets/sheet1.xml');
    if ($sheet_xml === false) {
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if ($name !== false && preg_match('#^xl/worksheets/[^/]+\.xml$#', $name)) {
                $sheet_xml = $zip->getFromName($name);
                break;
            }
        }
    }
    $zip->close();

    if ($sheet_xml === false || $sheet_xml === null) {
        throw new RuntimeException('Could not find a worksheet inside this .xlsx file.');
    }

    $sheet = @simplexml_load_string($sheet_xml);
    if ($sheet === false || !isset($sheet->sheetData)) {
        throw new RuntimeException('Could not parse the worksheet inside this .xlsx file.');
    }

    $rows = [];
    foreach ($sheet->sheetData->row as $row_xml) {
        $cells_by_col = [];
        $next_col = 0;
        foreach ($row_xml->c as $cell) {
            // Cell reference like "C3" tells us which column this is, so a
            // genuinely empty cell in between two others still leaves a gap
            // instead of shifting later columns left.
            $ref = (string) $cell['r'];
            if (preg_match('/^([A-Za-z]+)/', $ref, $m)) {
                $next_col = xlsx_column_letters_to_index($m[1]);
            }
            $type = (string) $cell['t'];
            if ($type === 's') {
                $value = $shared_strings[(int) ($cell->v ?? -1)] ?? '';
            } elseif ($type === 'inlineStr') {
                $value = (string) ($cell->is->t ?? '');
            } else {
                $value = isset($cell->v) ? (string) $cell->v : '';
            }
            $cells_by_col[$next_col] = $value;
            $next_col++;
        }
        if (empty($cells_by_col)) {
            $rows[] = [];
            continue;
        }
        ksort($cells_by_col);
        $max_col = max(array_keys($cells_by_col));
        $normalized = [];
        for ($i = 0; $i <= $max_col; $i++) {
            $normalized[] = $cells_by_col[$i] ?? '';
        }
        $rows[] = $normalized;
    }

    return $rows;
}
