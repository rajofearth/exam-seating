<?php
declare(strict_types=1);

require_once __DIR__ . '/data.php';

const PAPER_FIELDS = ['className', 'courseCode', 'courseName', 'semesterLine', 'date', 'time'];

/**
 * Pure PHP PDF attendance-sheet parser for Deogiri College PDFs.
 * Supports FlateDecode streams, ASCII hex/literal strings, CID fonts with ToUnicode CMaps,
 * graphics state transforms (q/Q/cm), and per-character positioned text runs.
 * Zero external libraries or CLI binaries required.
 *
 * @return array<string, mixed>
 */
function parseAttendancePdf(string $binary, string $fileName, array $papers = [], bool $trustedSample = false): array
{
    // Only reuse the original import, never edited fields, room assignments or IDs.
    $id = 'pdf-' . bin2hex(random_bytes(12));
    $key = hash($trustedSample ? 'xxh128' : 'sha512', $binary);
    foreach ($papers as $paper) {
        if (($paper['_source'] ?? null) === $key && $paper['fileName'] === $fileName) {
            return ['id' => $id, 'assignments' => [], 'includedInJumbo' => true]
                + $paper['_original'] + $paper;
        }
    }
    $objects = pdfExtractObjects($binary);
    $allLines = $fonts = [];
    foreach (pdfCollectPageIds($objects) as $pageId) {
        $page = $objects[$pageId]['dict'];
        $streams = [];
        foreach (pdfRefs($page, 'Contents') as $ref) $streams[] = $objects[$ref]['stream'] ?? '';
        $items = pdfExtractTextItems(implode("\n", $streams), pdfFonts($page, $objects, $fonts));
        array_push($allLines, ...pdfItemsToLines($items));
    }
    if (!$allLines) {
        $items = [];
        foreach ($objects as $obj) {
            if (str_contains($obj['stream'] ?? '', 'BT')) array_push($items, ...pdfExtractTextItems($obj['stream'], []));
        }
        $allLines = pdfItemsToLines($items);
    }

    $headerBlob = implode("\n", array_slice($allLines, 0, 15));

    $field = static fn(string $pattern, string $default) =>
        preg_match($pattern, $headerBlob, $m) ? trim($m[1]) : $default;
    $rawDate = $field('~Date:\s*([0-9A-Za-z/ .-]+?)(?=\s+Time:|\n|$)~i', '30-10-2026');
    $rawTime = $field('/Time:\s*([0-9.: ]+(?:AM|PM)\s+To\s+[0-9.: ]+(?:AM|PM))/i', '10:00 AM to 11.00 AM');
    $rawTime = preg_replace('/\bTo\b/i', 'to', $rawTime);
    $courseCode = $field('/Course Code:\s*([^\n]+?)(?=\s+Course Name:|\n|$)/i', 'DSC-1/COURSE/101');
    $courseName = $field('/Course Name:\s*([^\n]+)/i', 'Subject Paper');
    $className = pdfInferClassName($headerBlob, $fileName);
    $semesterLine = pdfInferSemesterLine($headerBlob);
    $isAfternoon = preg_match('/(?:12|[1-5])[.:]\d+\s*PM/i', $rawTime);
    $students = [];
    foreach ($allLines as $line) {
        if (!preg_match('/^(\d{1,4})\s+(\d{7,14})\s+(.+?)\s+([A-Z]{2,}[A-Z0-9]{4,})$/', $line, $m)) continue;
        $students[$m[4]] ??= ['sr' => (int)$m[1], 'prn' => $m[2], 'name' => trim($m[3]), 'seatNo' => $m[4]];
    }
    $students = array_values($students);
    $isArtsOrComm = (bool) preg_match('/\b(B\.A\.|B\.Com|BBA|BCA\s*M|BFSI|Music|Theatre)\b/i', $className);

    $paper = [
        'id' => $id,
        '_source' => $key,
        'fileName' => $fileName,
        'className' => $className,
        'courseCode' => $courseCode,
        'courseName' => $courseName,
        'examTitle' => 'End Semester Examination (UG) October/ November-2026',
        'semesterLine' => $semesterLine,
        'sessionName' => $isAfternoon ? 'Afternoon Session' : 'Morning Session',
        'date' => pdfNormalizeDate($rawDate),
        'time' => $rawTime,
        'facultyLines' => $isArtsOrComm ? ARTS_COMMERCE_FACULTY_LINES : SCIENCE_FACULTY_LINES,
        'students' => $students,
        'assignments' => [],
        'includedInJumbo' => true,
    ];
    $paper['_original'] = array_intersect_key($paper, array_flip(PAPER_FIELDS));
    return $paper;
}

function pdfExtractObjects(string $binary): array {
    $objects = [];
    preg_match_all('/(\d+)\s+\d+\s+obj\b(.*?)endobj/s', $binary, $matches, PREG_SET_ORDER);
    foreach ($matches as [, $id, $body]) {
        $dict = $body;
        $stream = null;
        $start = strpos($body, 'stream');
        $end = strrpos($body, 'endstream');
        if ($start !== false && $end > $start + 6) {
            $dict = substr($body, 0, $start);
            $start += 6;
            if ($body[$start] === "\r") $start++;
            if ($body[$start] === "\n") $start++;
            $raw = substr($body, $start, $end - $start);
            // A final newline may be compressed data, so prefer the declared byte count.
            $len = preg_match('~/Length\s+(\d+)\b~', $dict, $m) ? (int)$m[1] : 0;
            $stream = $len && $len <= strlen($raw) ? substr($raw, 0, $len) : preg_replace('/\r?\n$/', '', $raw);
            if (stripos($dict, '/Fl') !== false) {
                $stream = @zlib_decode($stream) ?: @zlib_decode($raw) ?: $stream;
            }
        }
        $objects[(int)$id] = compact('dict', 'stream');
    }
    return $objects;
}

// A PDF reference may be a single object or an ordered array of objects.
function pdfRefs(string $dict, string $field): array {
    if (!preg_match("~/{$field}\s*(\[[^]]*]|\d+\s+\d+\s+R)~", $dict, $m)) return [];
    preg_match_all('/(\d+)\s+\d+\s+R/', $m[1], $refs);
    return $refs[1];
}

function pdfCollectPageIds(array $objects): array {
    $pages = $seen = $fallback = [];
    $catalog = $root = null;
    foreach ($objects as $id => ['dict' => $dict]) {
        if (preg_match('~/Type\s*/Page\b~', $dict)) $fallback[] = $id;
        elseif (preg_match('~/Type\s*/Catalog\b~', $dict)) $catalog = pdfRefs($dict, 'Pages')[0] ?? null;
        elseif (preg_match('~/Type\s*/Pages\b~', $dict) && !str_contains($dict, '/Parent')) $root ??= $id;
    }
    if ($catalog === null && $root === null) return $fallback;
    $stack = [$catalog ?? $root];
    while ($stack) {
        $id = array_pop($stack);
        if (!isset($objects[$id]) || isset($seen[$id])) continue;
        $seen[$id] = true;
        $dict = $objects[$id]['dict'];
        if (preg_match('~/Type\s*/Page\b~', $dict)) $pages[] = $id;
        else array_push($stack, ...array_reverse(pdfRefs($dict, 'Kids')));
    }
    return $pages ?: $fallback;
}

function pdfFonts(string $page, array $objects, array &$cache): array {
    $fonts = [];
    $resources = $objects[pdfRefs($page, 'Resources')[0] ?? -1]['dict'] ?? $page;
    $dict = preg_match('~/Font\s*<<(.*?)>>~s', $resources, $m)
        ? $m[1] : ($objects[pdfRefs($resources, 'Font')[0] ?? -1]['dict'] ?? '');
    preg_match_all('~/([\w.+-]+)\s+(\d+)\s+\d+\s+R~', $dict, $refs, PREG_SET_ORDER);
    foreach ($refs as [, $name, $id]) {
        if (!isset($objects[$id])) continue;
        if (!isset($cache[$id])) {
            $font = $objects[$id]['dict'];
            $cid = $objects[pdfRefs($font, 'DescendantFonts')[0] ?? -1]['dict'] ?? '';
            $cmap = $objects[pdfRefs($font, 'ToUnicode')[0] ?? -1]['stream'] ?? '';
            $defaultWidth = preg_match('~/DW\s+(-?[\d.]+)~', $cid, $m) ? (float)$m[1] : 500;
            $widths = pdfWidths($cid);
            [$map, $twoByte] = pdfUnicodeMap($cmap);
            if (!$cmap) $twoByte = (bool)preg_match('~/(Identity-H|Type0)~i', $font);
            $cache[$id] = compact('map', 'twoByte', 'widths', 'defaultWidth');
        }
        $fonts[$name] = $cache[$id];
    }
    return $fonts;
}

function pdfWidths(string $cid): array {
    if (!preg_match('~/W\s*\[((?:[^\[\]]++|\[[^]]*])*)]~', $cid, $m)) return [];
    preg_match_all('/(\d+)\s*(?:\[([^]]*)]|(\d+)\s+(-?[\d.]+))/', $m[1], $entries, PREG_SET_ORDER);
    $widths = [];
    foreach ($entries as $entry) {
        $first = (int)$entry[1];
        if (isset($entry[3])) {
            $last = min($first + 2047, (int)$entry[3]);
            for ($i = $first; $i <= $last; $i++) $widths[$i] = (float)$entry[4];
        } else {
            preg_match_all('/-?[\d.]+/', $entry[2], $values);
            foreach ($values[0] as $i => $w) $widths[$first + $i] = (float)$w;
        }
    }
    return $widths;
}

function pdfUtf8(int $cp): string {
    if ($cp < 128) return chr($cp);
    if ($cp < 2048) return pack('CC', 192 | ($cp >> 6), 128 | ($cp & 63));
    if ($cp < 65536) return pack('CCC', 224 | ($cp >> 12), 128 | (($cp >> 6) & 63), 128 | ($cp & 63));
    return pack('CCCC', 240 | ($cp >> 18), 128 | (($cp >> 12) & 63), 128 | (($cp >> 6) & 63), 128 | ($cp & 63));
}

function pdfUnicodeMap(string $cmap): array {
    $map = [];
    $twoByte = false;
    preg_match_all('/beginbf(char|range)(.*?)endbf\1/s', $cmap, $blocks, PREG_SET_ORDER);
    foreach ($blocks as [, $type, $body]) {
        $range = $type === 'range' ? '<([\da-f]+)>\s*' : '()';
        preg_match_all('/<([\da-f]+)>\s*' . $range . '(<[\da-f]+>|\[[^]]*])/i', $body, $rows, PREG_SET_ORDER);
        foreach ($rows as [, $start, $end, $target]) {
            $twoByte = $twoByte || strlen($start) >= 4;
            $first = hexdec($start);
            preg_match_all('/<([\da-f]+)>/i', $target, $dest);
            if ($end !== '' && $target[0] === '<') {
                $base = hexdec($dest[1][0]);
                $last = min(hexdec($end), $first + 4095);
                for ($i = $first; $i <= $last; $i++) $map[$i] = pdfUtf8($base + $i - $first);
            } else {
                foreach ($dest[1] as $offset => $hex) {
                    $raw = pack('H*', $hex);
                    $map[$first + $offset] = strlen($raw) < 2 ? $raw : implode('', array_map('pdfUtf8', unpack('n*', $raw)));
                }
            }
        }
    }
    return [$map, $twoByte];
}

function pdfMatMul(array $m1, array $m2): array
{
    return [
        $m1[0] * $m2[0] + $m1[1] * $m2[2],
        $m1[0] * $m2[1] + $m1[1] * $m2[3],
        $m1[2] * $m2[0] + $m1[3] * $m2[2],
        $m1[2] * $m2[1] + $m1[3] * $m2[3],
        $m1[4] * $m2[0] + $m1[5] * $m2[2] + $m2[4],
        $m1[4] * $m2[1] + $m1[5] * $m2[3] + $m2[5],
    ];
}

/**
 * Extracts positioned text runs from a PDF page content stream.
 * Uses C-speed PCRE scanning to skip non-text vector drawing operators outside BT...ET blocks.
 *
 * @param array<string, array{map:array<int,string>, twoByte:bool, widths?:array<int,float>, defaultWidth?:float}> $fontCmaps
 * @return array<int, array{str:string, x:float, y:float, width:float}>
 */
function pdfExtractTextItems(string $stream, array $fontCmaps): array
{
    $items = [];
    $ctm = [1.0, 0.0, 0.0, 1.0, 0.0, 0.0];
    $ctmStack = [];
    $leading = 0.0;
    $fontSize = 10.0;
    $currentFont = '';

    // Single C-level scan matching only BT...ET blocks, q, Q, and 6-number cm transforms
    $num = '[-+]?(?:\d+\.?\d*|\.\d+)';
    $matrix = str_repeat("($num)\s+", 6);
    $outerPattern = '/\bBT\b(.*?)\bET\b|' . $matrix . 'cm\b|\b([qQ])\b/s';

    if (!preg_match_all($outerPattern, $stream, $matches, PREG_SET_ORDER)) {
        return $items;
    }

    $btTokenPattern = '/\((?:\\\\.|[^\\\\()])*\)|<[0-9A-Fa-f\s]*>|\/[A-Za-z0-9_.\-+]+|\[|\]|[-+]?(?:\d+\.?\d*|\.\d+)|[A-Za-z\'*"]+/s';
    // Common browser-generated glyphs use a flipped identity matrix with a horizontal offset.
    $glyph = '~^\s*/([\w.+-]+)\s+([\d.]+)\s+Tf\s+1 0 0 -1 0 0 Tm\s+(?:([-\d.]+) 0 Td\s+)?<([\da-f]{4})>\s+Tj\s*$~i';

    foreach ($matches as $m) {
        if (!empty($m[8])) {
            if ($m[8] === 'q') {
                $ctmStack[] = $ctm;
            } elseif (!empty($ctmStack)) {
                $ctm = array_pop($ctmStack);
            }
            continue;
        }

        if (isset($m[2]) && $m[2] !== '') {
            $cm = [
                (float) $m[2], (float) $m[3], (float) $m[4],
                (float) $m[5], (float) $m[6], (float) $m[7],
            ];
            $ctm = pdfMatMul($cm, $ctm);
            continue;
        }

        $btBody = $m[1];
        if ($btBody === '') {
            continue;
        }

        if (preg_match($glyph, $btBody, $g) && !empty($fontCmaps[$g[1]]['twoByte']) && !empty($fontCmaps[$g[1]]['map'])) {
            $currentFont = $g[1];
            $fontSize = (float)$g[2];
            $font = $fontCmaps[$currentFont];
            $cid = hexdec($g[4]);
            $text = $font['map'][$cid] ?? '';
            if ($text === '') continue;
            $dx = (float)$g[3];
            $width = $font['widths'][$cid] ?? $font['defaultWidth'];
            $items[] = [
                'str' => $text, 'x' => $ctm[4] + $dx * $ctm[0], 'y' => $ctm[5] + $dx * $ctm[1],
                'width' => $width / 1000 * ($fontSize ?: 10) * (hypot($ctm[0], $ctm[1]) ?: 1),
            ];
            continue;
        }

        $tm = [1, 0, 0, 1, 0, 0];
        $args = [];
        preg_match_all($btTokenPattern, $btBody, $tokens);
        foreach ($tokens[0] as $tok) {
            if ($tok === '[' || $tok === ']') continue;
            if (is_numeric($tok) || str_contains('/(<', $tok[0])) {
                $args[] = $tok;
                continue;
            }
            $n = count($args);
            $last = $args[$n - 1] ?? '';
            if ($tok === 'Tf' && $n >= 2) {
                $currentFont = ltrim($args[$n - 2], '/');
                $fontSize = abs((float)$last);
            } elseif ($tok === 'TL') {
                $leading = (float)$last;
            } elseif ($tok === 'Tm' && $n >= 6) {
                $tm = array_map('floatval', array_slice($args, -6));
            } elseif (($tok === 'Td' || $tok === 'TD') && $n >= 2) {
                if ($tok === 'TD') $leading = -(float)$last;
                $tm = pdfMatMul([1, 0, 0, 1, (float)$args[$n - 2], (float)$last], $tm);
            } elseif (in_array($tok, ['T*', "'", '"'], true)) {
                $tm = pdfMatMul([1, 0, 0, 1, 0, -$leading], $tm);
            }
            if ($n && in_array($tok, ['Tj', 'TJ', "'", '"'], true)) {
                $font = $fontCmaps[$currentFont] ?? [];
                $text = '';
                $units = null;
                foreach ($tok === 'TJ' ? $args : [$last] as $part) {
                    if (is_numeric($part)) {
                        if ($part < -180) $text .= ' ';
                        continue;
                    }
                    $hex = $part[0] === '<';
                    $value = substr($part, 1, -1);
                    $raw = $hex ? pack('H*', preg_replace('/\s+/', '', $value)) : pdfUnescapeLiteral($value);
                    $text .= pdfDecode($raw, $font);
                    if ($tok !== 'TJ' && $hex && !empty($font['widths'])) {
                        $units = 0;
                        foreach (unpack($font['twoByte'] ? 'n*' : 'C*', $raw) as $code) {
                            $units += $font['widths'][$code] ?? $font['defaultWidth'];
                        }
                    }
                }
                if ($text !== '') {
                    [$a, $b, , , $x, $y] = pdfMatMul($tm, $ctm);
                    $width = ($units === null ? strlen($text) * 0.45 : $units / 1000) * ($fontSize ?: 10) * (hypot($a, $b) ?: 1);
                    $items[] = ['str' => $text, 'x' => $x, 'y' => $y, 'width' => $width];
                }
            }
            $args = [];
        }
    }
    return $items;
}

function pdfDecode(string $raw, array $font): string {
    if (empty($font['map'])) return $raw;
    $wide = $font['twoByte'];
    $text = '';
    foreach (unpack($wide ? 'n*' : 'C*', $raw) as $code) {
        $text .= $font['map'][$code] ?? ($wide ? '' : chr($code));
    }
    return $text;
}

function pdfUnescapeLiteral(string $raw): string
{
    if (!str_contains($raw, '\\')) {
        return $raw;
    }
    return (string) preg_replace_callback('/\\\\([nrtbf()\\\\]|\r\n|\r|\n|[0-7]{1,3})/', static function (array $m): string {
        $seq = $m[1];
        return match ($seq) {
            'n' => "\n",
            'r' => "\r",
            't' => "\t",
            'b' => "\x08",
            'f' => "\f",
            '(' => '(',
            ')' => ')',
            '\\' => '\\',
            "\r\n", "\r", "\n" => '',
            default => chr((int) octdec($seq)),
        };
    }, $raw);
}

function pdfItemsToLines(array $items): array
{
    if (count($items) === 0) {
        return [];
    }

    // Skip comparison sorting for sheets already in reading order.
    $prev = $items[0];
    $ordered = true;
    foreach ($items as $item) {
        $dy = $prev['y'] - $item['y'];
        if ($dy < 0 || ($dy <= 3.5 && $item['x'] < $prev['x'])) {
            $ordered = false;
            usort($items, static fn($a, $b) => abs($a['y'] - $b['y']) > 3
                ? $b['y'] <=> $a['y'] : $a['x'] <=> $b['x']);
            break;
        }
        $prev = $item;
    }

    $lines = [];
    $n = count($items);
    for ($i = 0; $i < $n; $i = $end) {
        $end = $i + 1;
        while ($end < $n && abs($items[$i]['y'] - $items[$end]['y']) <= 3.5) $end++;
        $row = array_slice($items, $i, $end - $i);
        if (!$ordered) usort($row, static fn($a, $b) => $a['x'] <=> $b['x']);
        $line = '';
        $right = INF;
        foreach ($row as $item) {
            if ($item['x'] - $right > 2.2) $line .= ' ';
            $line .= $item['str'];
            $right = $item['x'] + $item['width'];
        }
        $line = trim(preg_replace('/\s+/', ' ', $line));
        if ($line !== '') $lines[] = $line;
    }
    return $lines;
}

function pdfNormalizeDate(string $raw): string
{
    if (!preg_match('/(\d{1,2})[\-\/.](\d{1,2})[\-\/.](\d{4})/', $raw, $m)) {
        return trim($raw);
    }
    $month = (int)$m[2];
    $label = $month >= 1 && $month <= 12 ? gmdate('F', gmmktime(0, 0, 0, $month, 1, 2000)) : $m[2];
    return (int)$m[1] . " $label $m[3]";
}

function pdfInferSemesterLine(string $headerText): string
{
    if (!preg_match('/Sem\.?\s*(I{1,3}|IV|V|VI|[1-6])/i', $headerText, $m)) {
        return 'First Year Semester I (Regular)';
    }
    $sem = strtoupper($m[1]);
    return match ($sem) {
        'I', '1' => 'First Year Semester I (Regular)',
        'II', '2' => 'First Year Semester II (Regular)',
        'III', '3' => 'Second Year Semester III (Regular)',
        'IV', '4' => 'Second Year Semester IV (Regular)',
        'V', '5' => 'Third Year Semester V (Regular)',
        'VI', '6' => 'Third Year Semester VI (Regular)',
        default => 'Semester ' . $sem . ' (Regular)',
    };
}

function pdfInferClassName(string $headerText, string $fileName): string
{
    if (preg_match('/Attendance Sheet\s+(.+?)\s+Sem\./i', $headerText, $m)) {
        $name = (string) preg_replace('/B\.Sc\.Computer Science/i', 'B.Sc. Computer Sci.', $m[1]);
        return trim((string) preg_replace('/\s+/', ' ', $name));
    }
    $fallback = (string) preg_replace('/\.pdf$/i', '', $fileName);
    $fallback = (string) preg_replace('/[_\-]+/', ' ', $fallback);
    return trim($fallback);
}
