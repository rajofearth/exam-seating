<?php
declare(strict_types=1);

const SCIENCE_FACULTY_LINES = [
    'B.Sc./B.Sc. Bioinf./B.Sc. Biotech./B.Sc. Forensic Sci./B.Sc. MLT',
    'B.Sc. Comp. Sci./B.Sc. Data Sci./B.Sc. IT/B.Voc. M & A./B.Voc. J & D',
];

const ARTS_COMMERCE_FACULTY_LINES = [
    'B.A. / B.Voc. Music / B.Voc. Theatre & Stage Craft',
    'B.Com. / B.Com. Banking, Financial Services & Insurance / BCA Management',
];

const HALL_WINGS = ['Main', 'First Floor', 'BT Building', 'New Wing', 'Junior'];

/**
 * Master room list and per-side seating capacities directly from
 * Daily Report 26 OCT 2026.xlsx -> "HALL CAPACITY" sheet (Total: 1,470 per side).
 *
 * @return array<int, array{name:string, capacity:int, wing:string}>
 */
function defaultDeogiriHalls(): array
{
    return [
        ['name' => '32', 'capacity' => 25, 'wing' => 'Main'],
        ['name' => '41', 'capacity' => 40, 'wing' => 'Main'],
        ['name' => '42', 'capacity' => 47, 'wing' => 'Main'],
        ['name' => '43', 'capacity' => 32, 'wing' => 'Main'],
        ['name' => '45', 'capacity' => 26, 'wing' => 'Main'],
        ['name' => '46', 'capacity' => 29, 'wing' => 'Main'],
        ['name' => '47', 'capacity' => 28, 'wing' => 'Main'],
        ['name' => '48', 'capacity' => 28, 'wing' => 'Main'],
        ['name' => '50', 'capacity' => 25, 'wing' => 'Main'],
        ['name' => '51', 'capacity' => 30, 'wing' => 'Main'],
        ['name' => '52', 'capacity' => 45, 'wing' => 'Main'],
        ['name' => '53', 'capacity' => 45, 'wing' => 'Main'],
        ['name' => '54', 'capacity' => 29, 'wing' => 'Main'],
        ['name' => '55', 'capacity' => 31, 'wing' => 'Main'],
        ['name' => '56', 'capacity' => 28, 'wing' => 'Main'],

        ['name' => '105', 'capacity' => 34, 'wing' => 'First Floor'],
        ['name' => '106', 'capacity' => 38, 'wing' => 'First Floor'],
        ['name' => '107', 'capacity' => 42, 'wing' => 'First Floor'],
        ['name' => '108', 'capacity' => 30, 'wing' => 'First Floor'],
        ['name' => '110', 'capacity' => 37, 'wing' => 'First Floor'],
        ['name' => '111', 'capacity' => 45, 'wing' => 'First Floor'],
        ['name' => '112', 'capacity' => 39, 'wing' => 'First Floor'],
        ['name' => '113', 'capacity' => 32, 'wing' => 'First Floor'],

        ['name' => 'BT SEM 1', 'capacity' => 47, 'wing' => 'BT Building'],
        ['name' => 'BT SEM 2', 'capacity' => 40, 'wing' => 'BT Building'],
        ['name' => 'BT LEC 1', 'capacity' => 66, 'wing' => 'BT Building'],
        ['name' => 'BT LEC 2', 'capacity' => 47, 'wing' => 'BT Building'],
        ['name' => 'BT LEC 3', 'capacity' => 37, 'wing' => 'BT Building'],
        ['name' => 'BT LEC 4', 'capacity' => 36, 'wing' => 'BT Building'],
        ['name' => 'BT LEC 5', 'capacity' => 44, 'wing' => 'BT Building'],
        ['name' => 'BT LEC 6', 'capacity' => 43, 'wing' => 'BT Building'],

        ['name' => '127', 'capacity' => 25, 'wing' => 'New Wing'],
        ['name' => '128', 'capacity' => 40, 'wing' => 'New Wing'],
        ['name' => '131', 'capacity' => 56, 'wing' => 'New Wing'],
        ['name' => '132', 'capacity' => 42, 'wing' => 'New Wing'],
        ['name' => '84', 'capacity' => 30, 'wing' => 'New Wing'],

        ['name' => 'JR 63', 'capacity' => 39, 'wing' => 'Junior'],
        ['name' => 'JR 64', 'capacity' => 45, 'wing' => 'Junior'],
        ['name' => 'JR 65', 'capacity' => 48, 'wing' => 'Junior'],
    ];
}

function getHallsStoragePath(): string
{
    $dir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'storage';
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    return $dir . DIRECTORY_SEPARATOR . 'halls.json';
}

/**
 * @return array<int, array{name:string, capacity:int, wing:string}>
 */
function loadSavedHalls(): array
{
    $path = getHallsStoragePath();
    if (is_file($path)) {
        $raw = @file_get_contents($path);
        if ($raw !== false) {
            $parsed = json_decode($raw, true);
            if (is_array($parsed) && count($parsed) > 0) {
                $valid = [];
                foreach ($parsed as $row) {
                    if (is_array($row) && isset($row['name'], $row['capacity'])) {
                        $valid[] = [
                            'name' => trim((string) $row['name']),
                            'capacity' => max(1, (int) $row['capacity']),
                            'wing' => in_array($row['wing'] ?? '', HALL_WINGS, true)
                                ? (string) $row['wing']
                                : 'Main',
                        ];
                    }
                }
                if (count($valid) > 0) {
                    return $valid;
                }
            }
        }
    }
    return defaultDeogiriHalls();
}

/**
 * @param array<int, array{name:string, capacity:int, wing:string}> $halls
 */
function saveHalls(array $halls): void
{
    $path = getHallsStoragePath();
    @file_put_contents($path, json_encode(array_values($halls), JSON_PRETTY_PRINT), LOCK_EX);
}

/**
 * @return array<int, array{fileName:string, path:string}>
 */
function getSamplePdfFiles(): array
{
    $root = dirname(__DIR__);
    $names = [
        '07_BCS_Computer_Science_211.pdf',
        '06_BSC_IT_67.pdf',
        '05_BSC_Data_Science_125.pdf',
    ];
    $candidates = [
        $root . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR . 'sample' . DIRECTORY_SEPARATOR . 'test-pdfs',
        $root . DIRECTORY_SEPARATOR . 'sample-data' . DIRECTORY_SEPARATOR . 'test-pdfs',
    ];

    $found = [];
    foreach ($names as $name) {
        foreach ($candidates as $dir) {
            $full = $dir . DIRECTORY_SEPARATOR . $name;
            if (is_file($full)) {
                $found[] = ['fileName' => $name, 'path' => $full];
                break;
            }
        }
    }
    return $found;
}

/**
 * Returns default faculty lines array from key ('science' | 'arts-comm').
 *
 * @return array{0:string, 1:string}
 */
function getFacultyLines(string $facultyKey): array
{
    return $facultyKey === 'arts-comm' ? ARTS_COMMERCE_FACULTY_LINES : SCIENCE_FACULTY_LINES;
}
