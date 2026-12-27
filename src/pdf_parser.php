<?php
declare(strict_types=1);

require_once __DIR__ . '/data.php';

/**
 * Pure PHP PDF attendance-sheet parser for Deogiri College PDFs.
 * Supports FlateDecode streams, ASCII hex/literal strings, CID fonts with ToUnicode CMaps,
 * graphics state transforms (q/Q/cm), and per-character positioned text runs.
 * Zero external libraries or CLI binaries required.
 *
 * @return array<string, mixed>
 */
function parseAttendancePdf(string $binary, string $fileName): array
{
    $objects = pdfExtractObjects($binary);
    $pageIds = pdfCollectPageIds($objects);

    $allLines = [];
    foreach ($pageIds as $pageId) {
        if (!isset($objects[$pageId])) {
            continue;
        }
        $pageDict = $objects[$pageId]['dict'];
        $fontCmaps = pdfLoadPageFontCmaps($pageDict, $objects);
        $contentStreams = pdfLoadPageContentStreams($pageDict, $objects);
        $combinedStream = implode("\n", $contentStreams);
        if ($combinedStream === '') {
            continue;
        }
        $items = pdfExtractTextItems($combinedStream, $fontCmaps);
        $lines = pdfItemsToLines($items);
        foreach ($lines as $line) {
            $allLines[] = $line;
        }
    }

    // Fallback if page tree was non-standard: scan FlateDecode streams directly
    if (count($allLines) === 0) {
        $fallbackItems = [];
        foreach ($objects as $obj) {
            if ($obj['stream'] !== null && strpos($obj['stream'], 'BT') !== false) {
                $chunk = pdfExtractTextItems($obj['stream'], []);
                foreach ($chunk as $item) {
                    $fallbackItems[] = $item;
                }
            }
        }
        $allLines = pdfItemsToLines($fallbackItems);
    }

    $headerBlob = implode("\n", array_slice($allLines, 0, 15));

    $rawDate = '30-10-2026';
    if (preg_match('/Date:\s*([0-9A-Za-z\-\/. ]+?)(?=\s+Time:|\n|$)/i', $headerBlob, $m)) {
        $rawDate = trim($m[1]);
    }

    $rawTime = '10:00 AM to 11.00 AM';
    if (preg_match('/Time:\s*([0-9.: ]+(?:AM|PM)\s+To\s+[0-9.: ]+(?:AM|PM))/i', $headerBlob, $m)) {
        $rawTime = trim((string) preg_replace('/\bTo\b/i', 'to', $m[1]));
    }

    $courseCode = 'DSC-1/COURSE/101';
    if (preg_match('/Course Code:\s*([^\n]+?)(?=\s+Course Name:|\n|$)/i', $headerBlob, $m)) {
        $courseCode = trim($m[1]);
    }

    $courseName = 'Subject Paper';
    if (preg_match('/Course Name:\s*([^\n]+)/i', $headerBlob, $m)) {
        $courseName = trim($m[1]);
    }

    $className = pdfInferClassName($headerBlob, $fileName);
    $semesterLine = pdfInferSemesterLine($headerBlob);
    $isAfternoon = (bool) preg_match('/12\.\d+\s*PM|12:\d+\s*PM|[1-5]\.\d+\s*PM|[1-5]:\d+\s*PM/i', $rawTime);

    $studentRegex = '/^(\d{1,4})\s+(\d{7,14})\s+(.+?)\s+([A-Z]{2,}[A-Z0-9]{4,})$/';
    $seenSeats = [];
    $students = [];

    foreach ($allLines as $line) {
        if (!preg_match($studentRegex, $line, $m)) {
            continue;
        }
        $seatNo = trim($m[4]);
        if (isset($seenSeats[$seatNo])) {
            continue;
        }
        $seenSeats[$seatNo] = true;
        $students[] = [
            'sr' => (int) $m[1],
            'prn' => trim($m[2]),
            'name' => trim($m[3]),
            'seatNo' => $seatNo,
        ];
    }

    $isArtsOrComm = (bool) preg_match('/\b(B\.A\.|B\.Com|BBA|BCA\s*M|BFSI|Music|Theatre)\b/i', $className);

    return [
        'id' => 'pdf-' . (int) (microtime(true) * 1000) . '-' . bin2hex(random_bytes(3)),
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
}

/**
 * Extracts all indirect objects and decompresses FlateDecode streams.
 *
 * @return array<int, array{dict:string, stream:?string}>
 */
function pdfExtractObjects(string $binary): array
{
    $objects = [];
    if (!preg_match_all('/(\d+)\s+\d+\s+obj\b(.*?)endobj/s', $binary, $matches, PREG_SET_ORDER)) {
        return $objects;
    }

    foreach ($matches as $m) {
        $id = (int) $m[1];
        $body = $m[2];
        $dict = $body;
        $decodedStream = null;

        $streamPos = strpos($body, 'stream');
        if ($streamPos !== false) {
            $dict = substr($body, 0, $streamPos);
            $afterStream = $streamPos + 6;
            if (substr($body, $afterStream, 2) === "\r\n") {
                $afterStream += 2;
            } elseif (isset($body[$afterStream]) && ($body[$afterStream] === "\n" || $body[$afterStream] === "\r")) {
                $afterStream += 1;
            }
            $endStreamPos = strrpos($body, 'endstream');
            if ($endStreamPos !== false && $endStreamPos > $afterStream) {
                $rawStream = substr($body, $afterStream, $endStreamPos - $afterStream);
                if (preg_match('/\/Length\s+(\d+)\b/', $dict, $lm)) {
                    $declaredLen = (int) $lm[1];
                    if ($declaredLen > 0 && $declaredLen <= strlen($rawStream)) {
                        $exact = substr($rawStream, 0, $declaredLen);
                    } else {
                        $exact = (string) preg_replace('/\r?\n$/', '', $rawStream);
                    }
                } else {
                    $exact = (string) preg_replace('/\r?\n$/', '', $rawStream);
                }

                if (stripos($dict, '/FlateDecode') !== false || stripos($dict, '/Fl') !== false) {
                    $inflated = @gzuncompress($exact);
                    if ($inflated === false) {
                        $inflated = @gzinflate($exact);
                    }
                    if ($inflated === false) {
                        $alt = (string) preg_replace('/\r?\n$/', '', $rawStream);
                        $inflated = @gzuncompress($alt);
                        if ($inflated === false) {
                            $inflated = @gzinflate($alt);
                        }
                    }
                    $decodedStream = $inflated !== false ? $inflated : $exact;
                } else {
                    $decodedStream = $exact;
                }
            }
        }

        $objects[$id] = [
            'dict' => $dict,
            'stream' => $decodedStream,
        ];
    }

    return $objects;
}

/**
 * Returns ordered list of /Type /Page object IDs following /Pages /Kids tree.
 *
 * @param array<int, array{dict:string, stream:?string}> $objects
 * @return array<int, int>
 */
function pdfCollectPageIds(array $objects): array
{
    $rootPagesId = null;
    foreach ($objects as $id => $obj) {
        if (preg_match('/\/Type\s*\/Catalog\b/', $obj['dict']) && preg_match('/\/Pages\s+(\d+)\s+\d+\s+R/', $obj['dict'], $m)) {
            $rootPagesId = (int) $m[1];
            break;
        }
    }

    if ($rootPagesId === null) {
        foreach ($objects as $id => $obj) {
            if (preg_match('/\/Type\s*\/Pages\b/', $obj['dict']) && !preg_match('/\/Parent\s+\d+/', $obj['dict'])) {
                $rootPagesId = $id;
                break;
            }
        }
    }

    $pages = [];
    if ($rootPagesId !== null) {
        $visited = [];
        pdfWalkPagesTree($rootPagesId, $objects, $pages, $visited);
    }

    if (count($pages) === 0) {
        foreach ($objects as $id => $obj) {
            if (preg_match('/\/Type\s*\/Page\b(?!s)/', $obj['dict'])) {
                $pages[] = $id;
            }
        }
    }

    return $pages;
}

/**
 * @param array<int, array{dict:string, stream:?string}> $objects
 * @param array<int, int> $pages
 * @param array<int, bool> $visited
 */
function pdfWalkPagesTree(int $nodeId, array $objects, array &$pages, array &$visited): void
{
    if (isset($visited[$nodeId]) || !isset($objects[$nodeId])) {
        return;
    }
    $visited[$nodeId] = true;
    $dict = $objects[$nodeId]['dict'];

    if (preg_match('/\/Type\s*\/Page\b(?!s)/', $dict)) {
        $pages[] = $nodeId;
        return;
    }

    if (preg_match('/\/Kids\s*\[(.*?)\]/s', $dict, $m)) {
        if (preg_match_all('/(\d+)\s+\d+\s+R/', $m[1], $kids)) {
            foreach ($kids[1] as $kidId) {
                pdfWalkPagesTree((int) $kidId, $objects, $pages, $visited);
            }
        }
    }
}

/**
 * Resolves a page's /Resources /Font entries into ToUnicode lookup maps.
 *
 * @param array<int, array{dict:string, stream:?string}> $objects
 * @return array<string, array{map:array<int,string>, twoByte:bool}>
 */
function pdfLoadPageFontCmaps(string $pageDict, array $objects): array
{
    $fonts = [];
    $fontDictStr = '';

    if (preg_match('/\/Resources\s+(\d+)\s+\d+\s+R/', $pageDict, $rm) && isset($objects[(int) $rm[1]])) {
        $resources = $objects[(int) $rm[1]]['dict'];
    } else {
        $resources = $pageDict;
    }

    if (preg_match('/\/Font\s*<<(.*?)>>/s', $resources, $fm)) {
        $fontDictStr = $fm[1];
    } elseif (preg_match('/\/Font\s+(\d+)\s+\d+\s+R/', $resources, $fm) && isset($objects[(int) $fm[1]])) {
        $fontDictStr = $objects[(int) $fm[1]]['dict'];
    }

    if ($fontDictStr === '') {
        return $fonts;
    }

    if (preg_match_all('/\/([A-Za-z0-9_.\-+]+)\s+(\d+)\s+\d+\s+R/', $fontDictStr, $refs, PREG_SET_ORDER)) {
        foreach ($refs as $ref) {
            $fontKey = $ref[1];
            $fontObjId = (int) $ref[2];
            if (!isset($objects[$fontObjId])) {
                continue;
            }
            $fontDict = $objects[$fontObjId]['dict'];
            $isTwoByte = stripos($fontDict, '/Identity-H') !== false || stripos($fontDict, '/Type0') !== false;
            $map = [];
            $widths = [];
            $defaultWidth = 500.0;

            if (preg_match('/\/ToUnicode\s+(\d+)\s+\d+\s+R/', $fontDict, $tu)) {
                $tuId = (int) $tu[1];
                if (isset($objects[$tuId]['stream']) && $objects[$tuId]['stream'] !== null) {
                    $map = pdfParseToUnicodeCmap($objects[$tuId]['stream']);
                    $isTwoByte = $map['_twoByte'] ?? $isTwoByte;
                    unset($map['_twoByte']);
                }
            }

            if (preg_match('/\/DescendantFonts\s*\[\s*(\d+)\s+\d+\s+R/', $fontDict, $df)) {
                $dfId = (int) $df[1];
                if (isset($objects[$dfId]['dict'])) {
                    $dfDict = $objects[$dfId]['dict'];
                    if (preg_match('/\/DW\s+(-?\d+(?:\.\d+)?)/', $dfDict, $dwm)) {
                        $defaultWidth = (float) $dwm[1];
                    }
                    $widths = pdfParseCidWidths($dfDict);
                }
            }

            $fonts[$fontKey] = [
                'map' => $map,
                'twoByte' => $isTwoByte,
                'widths' => $widths,
                'defaultWidth' => $defaultWidth,
            ];
        }
    }

    return $fonts;
}

/**
 * Parses CIDFont /W width array into [cid => widthIn1000Units].
 *
 * @return array<int, float>
 */
function pdfParseCidWidths(string $dfDict): array
{
    $widths = [];
    $wPos = strpos($dfDict, '/W');
    if ($wPos === false) {
        return $widths;
    }
    $openPos = strpos($dfDict, '[', $wPos);
    if ($openPos === false) {
        return $widths;
    }
    $depth = 0;
    $len = strlen($dfDict);
    $endPos = $openPos;
    for ($i = $openPos; $i < $len; $i++) {
        if ($dfDict[$i] === '[') {
            $depth++;
        } elseif ($dfDict[$i] === ']') {
            $depth--;
            if ($depth === 0) {
                $endPos = $i;
                break;
            }
        }
    }
    $inner = substr($dfDict, $openPos + 1, max(0, $endPos - $openPos - 1));
    if (!preg_match_all('/\[[^\]]*\]|-?\d+(?:\.\d+)?/', $inner, $tokens)) {
        return $widths;
    }
    $toks = $tokens[0];
    $i = 0;
    $n = count($toks);
    while ($i < $n) {
        if (!is_numeric($toks[$i])) {
            $i++;
            continue;
        }
        $startCid = (int) $toks[$i++];
        if ($i >= $n) {
            break;
        }
        if ($toks[$i][0] === '[') {
            $listStr = trim($toks[$i++], '[]');
            if (preg_match_all('/-?\d+(?:\.\d+)?/', $listStr, $nums)) {
                foreach ($nums[0] as $off => $wVal) {
                    $widths[$startCid + $off] = (float) $wVal;
                }
            }
        } elseif ($i + 1 < $n && is_numeric($toks[$i]) && is_numeric($toks[$i + 1])) {
            $endCid = (int) $toks[$i++];
            $wVal = (float) $toks[$i++];
            for ($c = $startCid; $c <= $endCid && $c - $startCid < 2048; $c++) {
                $widths[$c] = $wVal;
            }
        }
    }
    return $widths;
}

/**
 * Parses PDF ToUnicode CMap (beginbfchar / beginbfrange).
 *
 * @return array<int|string, mixed>
 */
function pdfParseToUnicodeCmap(string $cmap): array
{
    $map = [];
    $twoByte = false;

    // beginbfchar sections
    if (preg_match_all('/beginbfchar\s*(.*?)\s*endbfchar/s', $cmap, $blocks)) {
        foreach ($blocks[1] as $block) {
            if (preg_match_all('/<([0-9A-Fa-f]+)>\s*<([0-9A-Fa-f]+)>/', $block, $pairs, PREG_SET_ORDER)) {
                foreach ($pairs as $p) {
                    if (strlen($p[1]) >= 4) {
                        $twoByte = true;
                    }
                    $code = (int) hexdec($p[1]);
                    $map[$code] = pdfHexUtf16ToUtf8($p[2]);
                }
            }
        }
    }

    // beginbfrange sections
    if (preg_match_all('/beginbfrange\s*(.*?)\s*endbfrange/s', $cmap, $blocks)) {
        foreach ($blocks[1] as $block) {
            // Form 1: <start> <end> <dstStart>
            if (preg_match_all('/<([0-9A-Fa-f]+)>\s*<([0-9A-Fa-f]+)>\s*<([0-9A-Fa-f]+)>/', $block, $ranges, PREG_SET_ORDER)) {
                foreach ($ranges as $r) {
                    if (strlen($r[1]) >= 4) {
                        $twoByte = true;
                    }
                    $start = (int) hexdec($r[1]);
                    $end = (int) hexdec($r[2]);
                    $dst = (int) hexdec($r[3]);
                    $len = min(4096, $end - $start + 1);
                    for ($i = 0; $i < $len; $i++) {
                        $map[$start + $i] = pdfCodepointToUtf8($dst + $i);
                    }
                }
            }
            // Form 2: <start> <end> [<dst1> <dst2> ...]
            if (preg_match_all('/<([0-9A-Fa-f]+)>\s*<([0-9A-Fa-f]+)>\s*\[(.*?)\]/s', $block, $arrRanges, PREG_SET_ORDER)) {
                foreach ($arrRanges as $r) {
                    if (strlen($r[1]) >= 4) {
                        $twoByte = true;
                    }
                    $start = (int) hexdec($r[1]);
                    if (preg_match_all('/<([0-9A-Fa-f]+)>/', $r[3], $dsts)) {
                        foreach ($dsts[1] as $offset => $hexDst) {
                            $map[$start + $offset] = pdfHexUtf16ToUtf8($hexDst);
                        }
                    }
                }
            }
        }
    }

    $map['_twoByte'] = $twoByte;
    return $map;
}

function pdfHexUtf16ToUtf8(string $hex): string
{
    $len = strlen($hex);
    if ($len === 0) {
        return '';
    }
    if ($len % 2 !== 0) {
        $hex .= '0';
        $len++;
    }
    if ($len >= 4) {
        $out = '';
        for ($i = 0; $i < $len; $i += 4) {
            $cp = (int) hexdec(substr($hex, $i, 4));
            $out .= pdfCodepointToUtf8($cp);
        }
        return $out;
    }
    return chr((int) hexdec($hex));
}

function pdfCodepointToUtf8(int $cp): string
{
    if ($cp < 0x80) {
        return chr($cp);
    }
    if ($cp < 0x800) {
        return chr(0xC0 | ($cp >> 6)) . chr(0x80 | ($cp & 0x3F));
    }
    if ($cp < 0x10000) {
        return chr(0xE0 | ($cp >> 12)) . chr(0x80 | (($cp >> 6) & 0x3F)) . chr(0x80 | ($cp & 0x3F));
    }
    return chr(0xF0 | ($cp >> 18))
        . chr(0x80 | (($cp >> 12) & 0x3F))
        . chr(0x80 | (($cp >> 6) & 0x3F))
        . chr(0x80 | ($cp & 0x3F));
}

/**
 * Loads all content stream text for a single page.
 *
 * @param array<int, array{dict:string, stream:?string}> $objects
 * @return array<int, string>
 */
function pdfLoadPageContentStreams(string $pageDict, array $objects): array
{
    $streams = [];
    if (preg_match('/\/Contents\s+(\d+)\s+\d+\s+R/', $pageDict, $m)) {
        $id = (int) $m[1];
        if (isset($objects[$id]['stream']) && $objects[$id]['stream'] !== null) {
            $streams[] = $objects[$id]['stream'];
        }
    } elseif (preg_match('/\/Contents\s*\[(.*?)\]/s', $pageDict, $m)) {
        if (preg_match_all('/(\d+)\s+\d+\s+R/', $m[1], $refs)) {
            foreach ($refs[1] as $idStr) {
                $id = (int) $idStr;
                if (isset($objects[$id]['stream']) && $objects[$id]['stream'] !== null) {
                    $streams[] = $objects[$id]['stream'];
                }
            }
        }
    }
    return $streams;
}

/**
 * Multiplies two 2D PDF affine matrices [a, b, c, d, e, f].
 *
 * @param array{0:float,1:float,2:float,3:float,4:float,5:float} $m1
 * @param array{0:float,1:float,2:float,3:float,4:float,5:float} $m2
 * @return array{0:float,1:float,2:float,3:float,4:float,5:float}
 */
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
 *
 * @param array<string, array{map:array<int,string>, twoByte:bool}> $fontCmaps
 * @return array<int, array{str:string, x:float, y:float, width:float}>
 */
function pdfExtractTextItems(string $stream, array $fontCmaps): array
{
    $items = [];
    $len = strlen($stream);
    $i = 0;

    $ctm = [1.0, 0.0, 0.0, 1.0, 0.0, 0.0];
    $ctmStack = [];
    $tm = [1.0, 0.0, 0.0, 1.0, 0.0, 0.0];
    $tlm = [1.0, 0.0, 0.0, 1.0, 0.0, 0.0];
    $leading = 0.0;
    $fontSize = 10.0;
    $currentFont = '';
    $inText = false;
    $operands = [];

    while ($i < $len) {
        $ch = $stream[$i];

        // Skip whitespace
        if ($ch === ' ' || $ch === "\t" || $ch === "\r" || $ch === "\n" || $ch === "\f" || $ch === "\0") {
            $i++;
            continue;
        }

        // Skip comments
        if ($ch === '%') {
            while ($i < $len && $stream[$i] !== "\n" && $stream[$i] !== "\r") {
                $i++;
            }
            continue;
        }

        // Literal string (...)
        if ($ch === '(') {
            $str = pdfReadLiteralString($stream, $i);
            $operands[] = ['type' => 'str', 'val' => $str];
            continue;
        }

        // Hex string <...> (not dict <<)
        if ($ch === '<') {
            if ($i + 1 < $len && $stream[$i + 1] === '<') {
                $i += 2;
                continue;
            }
            $end = strpos($stream, '>', $i + 1);
            if ($end === false) {
                break;
            }
            $hex = (string) preg_replace('/\s+/', '', substr($stream, $i + 1, $end - $i - 1));
            $operands[] = ['type' => 'hex', 'val' => $hex];
            $i = $end + 1;
            continue;
        }

        if ($ch === '>') {
            $i++;
            continue;
        }

        // Array [...]
        if ($ch === '[') {
            $i++;
            $arr = [];
            while ($i < $len) {
                $c = $stream[$i];
                if ($c === ' ' || $c === "\t" || $c === "\r" || $c === "\n" || $c === "\f") {
                    $i++;
                    continue;
                }
                if ($c === ']') {
                    $i++;
                    break;
                }
                if ($c === '(') {
                    $arr[] = ['type' => 'str', 'val' => pdfReadLiteralString($stream, $i)];
                    continue;
                }
                if ($c === '<') {
                    $end = strpos($stream, '>', $i + 1);
                    if ($end === false) {
                        $i = $len;
                        break;
                    }
                    $hex = (string) preg_replace('/\s+/', '', substr($stream, $i + 1, $end - $i - 1));
                    $arr[] = ['type' => 'hex', 'val' => $hex];
                    $i = $end + 1;
                    continue;
                }
                // Number inside TJ array
                $start = $i;
                while ($i < $len && strpos(" \t\r\n\f[]<>()/", $stream[$i]) === false) {
                    $i++;
                }
                $tok = substr($stream, $start, $i - $start);
                if (is_numeric($tok)) {
                    $arr[] = ['type' => 'num', 'val' => (float) $tok];
                }
            }
            $operands[] = ['type' => 'arr', 'val' => $arr];
            continue;
        }

        // Name /Foo
        if ($ch === '/') {
            $i++;
            $start = $i;
            while ($i < $len && strpos(" \t\r\n\f[]<>()/{}%", $stream[$i]) === false) {
                $i++;
            }
            $operands[] = ['type' => 'name', 'val' => substr($stream, $start, $i - $start)];
            continue;
        }

        // Number or operator
        $start = $i;
        while ($i < $len && strpos(" \t\r\n\f[]<>()/{}%", $stream[$i]) === false) {
            $i++;
        }
        $tok = substr($stream, $start, $i - $start);
        if ($tok === '') {
            $i++;
            continue;
        }

        if (is_numeric($tok)) {
            $operands[] = ['type' => 'num', 'val' => (float) $tok];
            continue;
        }

        // Handle operators
        switch ($tok) {
            case 'q':
                $ctmStack[] = $ctm;
                break;
            case 'Q':
                if (!empty($ctmStack)) {
                    $ctm = array_pop($ctmStack);
                }
                break;
            case 'cm':
                if (count($operands) >= 6) {
                    $n = array_slice($operands, -6);
                    $m = [
                        (float) $n[0]['val'],
                        (float) $n[1]['val'],
                        (float) $n[2]['val'],
                        (float) $n[3]['val'],
                        (float) $n[4]['val'],
                        (float) $n[5]['val'],
                    ];
                    $ctm = pdfMatMul($m, $ctm);
                }
                break;
            case 'BT':
                $inText = true;
                $tm = [1.0, 0.0, 0.0, 1.0, 0.0, 0.0];
                $tlm = [1.0, 0.0, 0.0, 1.0, 0.0, 0.0];
                break;
            case 'ET':
                $inText = false;
                break;
            case 'Tf':
                if (count($operands) >= 2) {
                    $fOp = $operands[count($operands) - 2];
                    $sOp = $operands[count($operands) - 1];
                    if ($fOp['type'] === 'name') {
                        $currentFont = (string) $fOp['val'];
                    }
                    if ($sOp['type'] === 'num') {
                        $fontSize = abs((float) $sOp['val']);
                    }
                }
                break;
            case 'TL':
                if (!empty($operands) && $operands[count($operands) - 1]['type'] === 'num') {
                    $leading = (float) $operands[count($operands) - 1]['val'];
                }
                break;
            case 'Tm':
                if (count($operands) >= 6) {
                    $n = array_slice($operands, -6);
                    $tm = [
                        (float) $n[0]['val'],
                        (float) $n[1]['val'],
                        (float) $n[2]['val'],
                        (float) $n[3]['val'],
                        (float) $n[4]['val'],
                        (float) $n[5]['val'],
                    ];
                    $tlm = $tm;
                }
                break;
            case 'Td':
            case 'TD':
                if (count($operands) >= 2) {
                    $tx = (float) $operands[count($operands) - 2]['val'];
                    $ty = (float) $operands[count($operands) - 1]['val'];
                    if ($tok === 'TD') {
                        $leading = -$ty;
                    }
                    $tlm = pdfMatMul([1.0, 0.0, 0.0, 1.0, $tx, $ty], $tlm);
                    $tm = $tlm;
                }
                break;
            case 'T*':
                $tlm = pdfMatMul([1.0, 0.0, 0.0, 1.0, 0.0, -$leading], $tlm);
                $tm = $tlm;
                break;
            case 'Tj':
            case "'":
            case '"':
                if ($inText && !empty($operands)) {
                    if ($tok === "'" || $tok === '"') {
                        $tlm = pdfMatMul([1.0, 0.0, 0.0, 1.0, 0.0, -$leading], $tlm);
                        $tm = $tlm;
                    }
                    $op = $operands[count($operands) - 1];
                    $fontInfo = $fontCmaps[$currentFont] ?? null;
                    $decoded = pdfDecodeOperandWithWidth($op, $fontInfo, $fontSize);
                    if ($decoded['text'] !== '') {
                        $pos = pdfMatMul($tm, $ctm);
                        $scale = hypot($pos[0], $pos[1]);
                        $estWidth = $decoded['width'] * ($scale > 0 ? $scale : 1.0);
                        $items[] = [
                            'str' => $decoded['text'],
                            'x' => $pos[4],
                            'y' => $pos[5],
                            'width' => $estWidth,
                        ];
                    }
                }
                break;
            case 'TJ':
                if ($inText && !empty($operands)) {
                    $op = $operands[count($operands) - 1];
                    if ($op['type'] === 'arr') {
                        $text = '';
                        foreach ($op['val'] as $part) {
                            if ($part['type'] === 'num') {
                                if ($part['val'] < -180) {
                                    $text .= ' ';
                                }
                            } else {
                                $text .= pdfDecodeOperandText($part, $fontCmaps[$currentFont] ?? null);
                            }
                        }
                        if ($text !== '') {
                            $pos = pdfMatMul($tm, $ctm);
                            $scale = hypot($pos[0], $pos[1]);
                            $estWidth = strlen($text) * ($fontSize > 0 ? $fontSize : 10.0) * 0.45 * ($scale > 0 ? $scale : 1.0);
                            $items[] = [
                                'str' => $text,
                                'x' => $pos[4],
                                'y' => $pos[5],
                                'width' => $estWidth,
                            ];
                        }
                    }
                }
                break;
        }

        $operands = [];
    }

    return $items;
}

function pdfReadLiteralString(string $stream, int &$i): string
{
    $len = strlen($stream);
    $i++; // skip '('
    $depth = 1;
    $out = '';

    while ($i < $len && $depth > 0) {
        $c = $stream[$i++];
        if ($c === '\\' && $i < $len) {
            $next = $stream[$i++];
            switch ($next) {
                case 'n': $out .= "\n"; break;
                case 'r': $out .= "\r"; break;
                case 't': $out .= "\t"; break;
                case 'b': $out .= "\x08"; break;
                case 'f': $out .= "\f"; break;
                case '(': $out .= '('; break;
                case ')': $out .= ')'; break;
                case '\\': $out .= '\\'; break;
                case "\r":
                    if ($i < $len && $stream[$i] === "\n") {
                        $i++;
                    }
                    break;
                case "\n":
                    break;
                default:
                    if ($next >= '0' && $next <= '7') {
                        $oct = $next;
                        for ($k = 0; $k < 2 && $i < $len && $stream[$i] >= '0' && $stream[$i] <= '7'; $k++) {
                            $oct .= $stream[$i++];
                        }
                        $out .= chr(octdec($oct));
                    } else {
                        $out .= $next;
                    }
                    break;
            }
            continue;
        }
        if ($c === '(') {
            $depth++;
            $out .= $c;
        } elseif ($c === ')') {
            $depth--;
            if ($depth > 0) {
                $out .= $c;
            }
        } else {
            $out .= $c;
        }
    }

    return $out;
}

/**
 * Decodes operand text AND computes exact text width using CID /W metrics when available.
 *
 * @param array{type:string, val:mixed} $op
 * @param array{map:array<int,string>, twoByte:bool, widths?:array<int,float>, defaultWidth?:float}|null $fontInfo
 * @return array{text:string, width:float}
 */
function pdfDecodeOperandWithWidth(array $op, ?array $fontInfo, float $fontSize): array
{
    $fs = $fontSize > 0 ? $fontSize : 10.0;
    $widths = $fontInfo['widths'] ?? [];
    $defaultWidth = $fontInfo['defaultWidth'] ?? 500.0;
    $twoByte = $fontInfo['twoByte'] ?? false;
    $text = pdfDecodeOperandText($op, $fontInfo);

    if (!empty($widths) && $op['type'] === 'hex') {
        $hex = (string) $op['val'];
        if (strlen($hex) % 2 !== 0) {
            $hex .= '0';
        }
        $step = $twoByte ? 4 : 2;
        $totalUnits = 0.0;
        $hLen = strlen($hex);
        for ($i = 0; $i + $step <= $hLen; $i += $step) {
            $cid = (int) hexdec(substr($hex, $i, $step));
            $totalUnits += $widths[$cid] ?? $defaultWidth;
        }
        return ['text' => $text, 'width' => ($totalUnits / 1000.0) * $fs];
    }

    return ['text' => $text, 'width' => strlen($text) * $fs * 0.45];
}

/**
 * @param array{type:string, val:mixed} $op
 * @param array{map:array<int,string>, twoByte:bool}|null $fontInfo
 */
function pdfDecodeOperandText(array $op, ?array $fontInfo): string
{
    $map = $fontInfo['map'] ?? [];
    $twoByte = $fontInfo['twoByte'] ?? false;

    if ($op['type'] === 'hex') {
        $hex = (string) $op['val'];
        if (strlen($hex) % 2 !== 0) {
            $hex .= '0';
        }
        if (!empty($map) && $twoByte) {
            $out = '';
            $hLen = strlen($hex);
            for ($i = 0; $i < $hLen; $i += 4) {
                $chunk = substr($hex, $i, 4);
                if (strlen($chunk) < 4) {
                    break;
                }
                $code = (int) hexdec($chunk);
                $out .= $map[$code] ?? '';
            }
            return $out;
        }
        $raw = @hex2bin($hex);
        if ($raw === false) {
            return '';
        }
        if (!empty($map)) {
            $out = '';
            $rLen = strlen($raw);
            for ($i = 0; $i < $rLen; $i++) {
                $code = ord($raw[$i]);
                $out .= $map[$code] ?? $raw[$i];
            }
            return $out;
        }
        return $raw;
    }

    if ($op['type'] === 'str') {
        $raw = (string) $op['val'];
        if (!empty($map)) {
            $out = '';
            $rLen = strlen($raw);
            if ($twoByte && $rLen >= 2) {
                for ($i = 0; $i < $rLen; $i += 2) {
                    $code = (ord($raw[$i]) << 8) | ord($raw[$i + 1]);
                    $out .= $map[$code] ?? '';
                }
                return $out;
            }
            for ($i = 0; $i < $rLen; $i++) {
                $code = ord($raw[$i]);
                $out .= $map[$code] ?? $raw[$i];
            }
            return $out;
        }
        return $raw;
    }

    return '';
}

/**
 * Groups positioned PDF text items into clean horizontal lines.
 * Handles both normal word runs and per-character split pages.
 *
 * @param array<int, array{str:string, x:float, y:float, width:float}> $items
 * @return array<int, string>
 */
function pdfItemsToLines(array $items): array
{
    if (count($items) === 0) {
        return [];
    }

    // Sort top-to-bottom (higher y first in PDF coordinates), then left-to-right
    usort($items, static function (array $a, array $b): int {
        if (abs($b['y'] - $a['y']) > 3.0) {
            return $b['y'] <=> $a['y'];
        }
        return $a['x'] <=> $b['x'];
    });

    $rows = [];
    foreach ($items as $item) {
        $lastIdx = count($rows) - 1;
        if ($lastIdx < 0 || abs($rows[$lastIdx][0]['y'] - $item['y']) > 3.5) {
            $rows[] = [$item];
        } else {
            $rows[$lastIdx][] = $item;
        }
    }

    $lines = [];
    foreach ($rows as $row) {
        usort($row, static fn (array $a, array $b): int => $a['x'] <=> $b['x']);
        $line = '';
        $prevEnd = null;
        foreach ($row as $idx => $cur) {
            if ($idx > 0 && $prevEnd !== null) {
                $gap = $cur['x'] - $prevEnd;
                if ($gap > 2.2) {
                    $line .= $gap > 14 ? '  ' : ' ';
                }
            }
            $line .= $cur['str'];
            $prevEnd = $cur['x'] + $cur['width'];
        }
        $clean = trim((string) preg_replace('/\s+/', ' ', $line));
        if ($clean !== '') {
            $lines[] = $clean;
        }
    }

    return $lines;
}

function pdfNormalizeDate(string $raw): string
{
    if (!preg_match('/(\d{1,2})[\-\/.](\d{1,2})[\-\/.](\d{4})/', $raw, $m)) {
        return trim($raw);
    }
    $months = [
        1 => 'January', 2 => 'February', 3 => 'March', 4 => 'April',
        5 => 'May', 6 => 'June', 7 => 'July', 8 => 'August',
        9 => 'September', 10 => 'October', 11 => 'November', 12 => 'December',
    ];
    $day = (int) $m[1];
    $monNum = (int) $m[2];
    $mon = $months[$monNum] ?? $m[2];
    return $day . ' ' . $mon . ' ' . $m[3];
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
