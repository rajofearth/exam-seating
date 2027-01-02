<?php
declare(strict_types=1);
require_once __DIR__ . '/data.php';
const PAPER_FIELDS = ['className', 'courseCode', 'courseName', 'semesterLine', 'date', 'time'];

function pdfCourseFields(string $header): array {
    // Restrict inference to the heading. A PRN or a date is never a course code.
    $header = preg_split('/^\h*(?:SR\b|PRN\b|\d+\h+\d{7,14}\b)/im',$header,2)[0];
    $separator = '(?:\h*[:=\x{FF1A}–-]\h*|\h+)';
    $codeLabel = '\b(?:(?:Course|Subject|Paper)\h*)?Code\b';
    $subjectLabel = '\b(?:Course\h*Name|Subject(?!\h+Code\b)(?:\h+Name)?|Paper\h+Name)\b';
    $token = '[A-Z0-9]+(?:\h*[-.\/_]\h*[A-Z0-9]+)*';
    preg_match_all("~$codeLabel$separator($token)~iu",$header,$fields);
    $codes = [];
    foreach ($fields[1] as $value) {
        $value = strtoupper(preg_replace('/\h+/u','',$value));
        if (preg_match('/[A-Z]/',$value) && preg_match('/\d/',$value)) $codes[$value] = true;
    }
    // A college code without a label still has a distinctive slash-separated form.
    if (!$fields[1]) {
        preg_match_all('~(?<!\S)([A-Z][A-Z0-9-]*(?:/[A-Z0-9-]+)+/\d{3,4})(?=\s|$)~i',$header,$bare);
        foreach ($bare[1] as $value) $codes[strtoupper($value)] = true;
    }
    preg_match_all("~$subjectLabel$separator(.+?)(?=\h+(?:$codeLabel|Date|Time)$separator|$)~imu",$header,$fields);
    $names = array_unique(array_map('trim',$fields[1]));
    return [count($codes)===1 ? (string)array_key_first($codes) : '', count($names)===1 ? $names[0] : ''];
}

function parseAttendancePdf(string $binary, string $fileName): array {
    $id = 'pdf-' . bin2hex(random_bytes(12));
    $objects = pdfExtractObjects($binary);
    $allLines = $fonts = [];
    foreach (pdfCollectPageIds($objects) as $pageId) {
        $page = $objects[$pageId]['dict'];
        $streams = array_map(fn($id)=>$objects[$id]['stream']??'',pdfRefs($page,'Contents'));
        array_push($allLines,...pdfItemsToLines(pdfExtractTextItems(implode("\n",$streams),pdfFonts($page,$objects,$fonts))));
    }
    if (!$allLines) {
        $streams = array_filter(array_column($objects,'stream'),fn($s)=>str_contains($s??'','BT'));
        $allLines = pdfItemsToLines(array_merge(...array_map(fn($s)=>pdfExtractTextItems($s,[]),$streams)));
    }
    $headerBlob = implode("\n", array_slice($allLines, 0, 15));
    $field = static fn(string $pattern, string $default) =>
        preg_match($pattern, $headerBlob, $m) ? trim($m[1]) : $default;
    $rawDate = $field('~\bDate\h*:?\h*([0-9A-Za-z/ .-]+?)(?=\h+Time\b|\n|$)~i', '');
    $time = $field('/\bTime\h*:?\h*(\d{1,2}[.:]\d{2}\h*(?:AM|PM)\h+To\h+\d{1,2}[.:]\d{2}\h*(?:AM|PM))/i', '');
    $time = preg_replace('/\bTo\b/i', 'to', $time);
    [$courseCode,$courseName] = pdfCourseFields($headerBlob);
    $semesterLine = pdfInferSemesterLine($headerBlob);
    $isAfternoon = preg_match('/^[\d.:]+\s*PM/i', $time);
    $students = [];
    foreach ($allLines as $line) {
        if (!preg_match('/^(\d{1,4})\s+(\d{7,14})\s+(.+?)\s+([A-Z]{2,}[A-Z0-9]{4,})$/', $line, $m)) continue;
        $students[$m[4]] ??= ['sr' => (int)$m[1], 'prn' => $m[2], 'name' => trim($m[3]), 'seatNo' => $m[4]];
    }
    $students = array_values($students);
    $className = pdfInferClassName($headerBlob, $fileName, $students);
    $isArtsOrComm = (bool) preg_match('/\b(B\. ?A|B\.Com|BBA|BCA\s*M|BFSI|Music|Theatre)\b/i', $className);
    $date = pdfNormalizeDate($rawDate);
    $original = compact('className','courseCode','courseName','semesterLine','date','time');
    return compact('id','fileName','students') + $original + ['_original'=>$original,
        'sessionName'=>$isAfternoon ? 'Afternoon Session' : 'Morning Session',
        'facultyLines'=>$isArtsOrComm ? ARTS_COMMERCE_FACULTY_LINES : SCIENCE_FACULTY_LINES] + PAPER_DEFAULTS;
}
function pdfExtractObjects(string $binary): array {
    $objects = [];
    foreach (pdfMatches('/(\d+)\s+\d+\s+obj\b(.*?)endobj/s',$binary) as [,$id,$body]) {
        $dict = $body;
        $stream = null;
        if (preg_match('/^(.*?)stream\r?\n?(.*)endstream/s',$body,$parts)) {
            [,$dict,$raw] = $parts;
            $len = preg_match('~/Length\s+(\d+)\b~',$dict,$m) ? (int)$m[1] : 0;
            $stream = $len && $len<=strlen($raw) ? substr($raw,0,$len) : preg_replace('/\r?\n$/','',$raw);
            if (stripos($dict,'/Fl')!==false) $stream = @zlib_decode($stream) ?: @zlib_decode($raw) ?: $stream;
        }
        $objects[(int)$id] = compact('dict','stream');
    }
    return $objects;
}
function pdfMatches($pattern,$text) {
    preg_match_all($pattern,$text,$rows,PREG_SET_ORDER);
    return $rows;
}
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
    foreach (pdfMatches('~/([\w.+-]+)\s+(\d+)\s+\d+\s+R~', $dict) as [, $name, $id]) {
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
    $widths = [];
    foreach (pdfMatches('/(\d+)\s*(?:\[([^]]*)]|(\d+)\s+(-?[\d.]+))/',$m[1]) as $entry) {
        $first = (int)$entry[1];
        $values = isset($entry[3]) ? array_fill(0,max(0,min(2048,$entry[3]-$first+1)),$entry[4]) : preg_split('/\s+/',trim($entry[2]),-1,PREG_SPLIT_NO_EMPTY);
        foreach ($values as $w) $widths[$first++] = (float)$w;
    }
    return $widths;
}
function pdfUnicodeMap(string $cmap): array {
    $map = [];
    $twoByte = false;
    foreach (pdfMatches('/beginbf(char|range)(.*?)endbf\1/s', $cmap) as [, $type, $body]) {
        $range = $type === 'range' ? '<([\da-f]+)>\s*' : '()';
        foreach (pdfMatches('/<([\da-f]+)>\s*' . $range . '(<[\da-f]+>|\[[^]]*])/i', $body) as [, $start, $end, $target]) {
            $twoByte = $twoByte || strlen($start) >= 4;
            $first = hexdec($start);
            preg_match_all('/<([\da-f]+)>/i', $target, $dest);
            if ($end!=='' && $target[0]==='<') {
                $base = hexdec($dest[1][0]);
                for ($i=0,$n=min(4095,hexdec($end)-$first); $i<=$n; $i++)
                    $map[$first+$i] = $base+$i<128 ? chr($base+$i) : @iconv('UTF-32BE','UTF-8',pack('N',$base+$i));
            } else foreach ($dest[1] as $hex) $map[$first++] = strlen($hex)<3 ? pack('H*',$hex) : @iconv('UTF-16BE','UTF-8',pack('H*',$hex));
        }
    }
    return [$map, $twoByte];
}
// Compose the text matrix with the page transform.
function pdfMatMul($text, $page) {
    [$a,$b,$c,$d,$x,$y] = $text;
    [$e,$f,$g,$h,$u,$v] = $page;
    return [$a*$e+$b*$g, $a*$f+$b*$h, $c*$e+$d*$g, $c*$f+$d*$h, $x*$e+$y*$g+$u, $x*$f+$y*$h+$v];
}
function pdfExtractTextItems(string $stream, array $fontCmaps): array {
    $items = $ctmStack = [];
    $ctm = [1.,0.,0.,1.,0.,0.];
    $leading = 0.;
    $fontSize = 10.;
    $font = [];
    $matrix = str_repeat('([-+]?(?:\d+\.?\d*|\.\d+))\s+', 6);
    preg_match_all('/\bBT\b(.*?)\bET\b|'.$matrix.'cm\b|\b([qQ])\b/s', $stream, $matches, PREG_SET_ORDER);
    $btTokenPattern = '/\((?:\\\\.|[^\\\\()])*\)|<[0-9A-Fa-f\s]*>|\/[A-Za-z0-9_.\-+]+|\[|\]|[-+]?(?:\d+\.?\d*|\.\d+)|[A-Za-z\'*"]+/s';
    // Common browser-generated glyphs use a flipped identity matrix with a horizontal offset.
    $glyph = '~^\s*/([\w.+-]+)\s+([\d.]+)\s+Tf\s+1 0 0 -1 0 0 Tm\s+(?:([-\d.]+) 0 Td\s+)?<([\da-f]{4})>\s+Tj\s*$~i';
    foreach ($matches as $m) {
        if (isset($m[8])) {
            if ($m[8]==='q') $ctmStack[] = $ctm;
            else $ctm = array_pop($ctmStack) ?? $ctm;
        } elseif (isset($m[2])) $ctm = pdfMatMul(array_map('floatval',array_slice($m,2)), $ctm);
        if (isset($m[2])) continue;
        $btBody = $m[1];
        if (preg_match($glyph, $btBody, $g) && !empty($fontCmaps[$g[1]]['twoByte']) && !empty($fontCmaps[$g[1]]['map'])) {
            $fontSize = (float)$g[2];
            $font = $fontCmaps[$g[1]];
            if (($str = $font['map'][$cid=hexdec($g[4])]??'')==='') continue;
            [$a,$b,,,$x,$y] = $ctm;
            $width = ($font['widths'][$cid]??$font['defaultWidth']) / 1000 * ($fontSize?:10) * (hypot($a,$b)?:1);
            $items[] = ['str'=>$str,'x'=>$x+(float)$g[3]*$a,'y'=>$y+(float)$g[3]*$b,'width'=>$width];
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
            if ($tok==='Tf' && $n>=2) [$font,$fontSize] = [$fontCmaps[ltrim($args[$n-2],'/')]??[],abs((float)$last)];
            elseif ($tok==='TL') $leading = (float)$last;
            elseif ($tok==='Tm' && $n>=6) $tm = array_map('floatval',array_slice($args,-6));
            elseif (($tok==='Td' || $tok==='TD') && $n>=2) {
                if ($tok==='TD') $leading = -(float)$last;
                $tm = pdfMatMul([1,0,0,1,(float)$args[$n-2],(float)$last],$tm);
            } elseif (in_array($tok,['T*',"'",'"'],true)) $tm = pdfMatMul([1,0,0,1,0,-$leading],$tm);
            if ($n && in_array($tok, ['Tj', 'TJ', "'", '"'], true)) {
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
                    $metrics = $tok!=='TJ' && $hex && !empty($font['widths']);
                    if (!$metrics && empty($font['map'])) $text .= $raw;
                    else {
                        $codes = unpack($font['twoByte']?'n*':'C*',$raw);
                        if ($metrics) $units = array_sum(array_map(fn($c)=>$font['widths'][$c]??$font['defaultWidth'],$codes));
                        $text .= empty($font['map']) ? $raw : implode(array_map(fn($c)=>$font['map'][$c]??($font['twoByte']?'':chr($c)),$codes));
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
function pdfUnescapeLiteral($raw) {
    if (!str_contains($raw, '\\')) return $raw;
    return preg_replace_callback('/\\\\([nrtbf()\\\\]|\r\n|\r|\n|[0-7]{1,3})/', static fn($m) => match ($m[1]) {
        'n'=>"\n",'r'=>"\r",'t'=>"\t",'b'=>"\x08",'f'=>"\f",'(',')','\\'=>$m[1],
        "\r\n","\r","\n"=>'', default=>chr(octdec($m[1])),
    }, $raw);
}
function pdfItemsToLines(array $items): array {
    $ordered = true;
    foreach ($items as $i=>$item) {
        $prev = $items[$i-1]??$item;
        $dy = $prev['y']-$item['y'];
        if ($dy>=0 && ($dy>3.5 || $item['x']>=$prev['x'])) continue;
        $ordered = false;
        usort($items,fn($a,$b)=>abs($a['y']-$b['y'])>3 ? $b['y']<=>$a['y'] : $a['x']<=>$b['x']);
        break;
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
            $line .= ($item['x']-$right>2.2 ? ' ' : '').$item['str'];
            $right = $item['x'] + $item['width'];
        }
        $line = trim(preg_replace('/\s+/', ' ', $line));
        if ($line !== '') $lines[] = $line;
    }
    return $lines;
}
function pdfNormalizeDate(string $raw): string {
    if (!preg_match('/(\d{1,2})[\-\/.](\d{1,2})[\-\/.](\d{4})/', $raw, $m)) return trim($raw);
    $month = (int)$m[2];
    $label = $month >= 1 && $month <= 12 ? gmdate('F', gmmktime(0, 0, 0, $month, 1, 2000)) : $m[2];
    return (int)$m[1] . " $label $m[3]";
}
function pdfInferSemesterLine(string $headerText): string {
    preg_match('/Sem\.?\s*(III|II|IV|VI|I|V|[1-6])/i', $headerText, $m);
    $roman = [1=>'I','II','III','IV','V','VI'];
    $token = strtoupper($m[1] ?? 'I');
    $sem = is_numeric($token) ? (int)$token : array_search($token, $roman, true);
    $year = ['First','Second','Third'][intdiv($sem-1, 2)];
    $type = preg_match('/\b(?:Repeater|Backlog)\b/i', $headerText) ? 'Repeater' : 'Regular';
    return "$year Year Semester {$roman[$sem]} ($type)";
}
function pdfInferClassName(string $headerText, string $fileName, array $students = []): string {
    // Shared papers can have a generic heading for several programmes. Only
    // use the programme in the seat numbers when the whole roster agrees.
    if (preg_match('/Attendance Sheet\h+(.+?)\h+Sem\b(.*)/i',$headerText,$m)) {
        if (!preg_match('~/\h*B~i',$m[0])) {
            return rtrim(preg_replace(['/B\.Sc\.Computer Science/i','/\s+/'],['B.Sc. Computer Sci.',' '],$m[1])," :");
        }
        $programmes = [
            'ART'=>'B.A.', 'BCA'=>'BCA Science', 'SCI'=>'B.Sc.', 'BBI'=>'B.Sc. Bioinf.',
            'BBT'=>'B.Sc. Biotech', 'BCS'=>'B.Sc. CS', 'BDS'=>'B.Sc. Data Sci.',
            'BFS'=>'B.Sc. Forensic Sci.', 'BIT'=>'B.Sc. IT',
        ];
        $prefixes = array_unique(array_map(static fn($s) =>
            preg_match('/^U[BR]W([A-Z]+)\d+$/',$s['seatNo'],$match) ? $match[1] : '', $students));
        if (count($prefixes) === 1 && isset($programmes[$prefixes[0]])) return $programmes[$prefixes[0]];
    }
    $fallback = preg_replace(['/\.pdf$/i','/[_\-]+/'],['',' '],$fileName);
    return trim($fallback);
}
