<?php
declare(strict_types=1);

// ============================================================================
// CONFIGURATION
// ============================================================================
$reposDir  = '<git-repositories>'; // Path to folder containing Git bare repos
$gitBinary = '/usr/bin/git';                     // Path to git binary (`which git`)
$sshUser   = '<user@server>';             // Optional SSH username for clone URL (or '' to omit)
$pageTitle = 'PromptGit';
$faviconFile = 'icons/git-logo.png';             // Browser tab icon (.png, .ico or .svg), or '' for none
$logoFile  = 'icons/git-logo.png';               // Logo next to the title (official logomark from git-scm.com/community/logos), or '' for none
$commitName  = '<user full name>';                 // Author of commits made here (adding README/LICENCE), or '' for the logged-in user name. Also put in licence templates
$commitEmail = '<user e-mail address>';              // E-mail for those commits, or '' for <user>@<this web server>. Also put in licence templates
$recentPushCount = 15;                           // Number of entries under "Recent Pushes" on the front page
// ============================================================================

if (session_status() !== PHP_SESSION_ACTIVE) {
    @session_start();
}
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

// Handle HTTP Basic Auth logout trigger (?logout=1)
if (isset($_GET['logout']) && $_GET['logout'] === '1') {
    if (!isset($_GET['logged_out'])) {
        header('HTTP/1.1 401 Unauthorized');
        header('WWW-Authenticate: Basic realm="Logged out"');
        echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>Logged out</title></head><body>';
        echo '<p>Logged out.</p><p><a href="?logout=1&amp;logged_out=1">Continue</a></p>';
        echo '</body></html>';
        exit;
    }
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>Logged out</title></head><body>';
    echo '<p>You have been logged out.</p><p><a href="?">Log back in</a></p>';
    echo '</body></html>';
    exit;
}

// Helper: HTML escape
function h(string $s): string {
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

// Helper: Run a git command safely inside a bare repo
function gitCmd(string $repoPath, string $args): string {
    global $gitBinary;
    return sprintf('%s -c core.quotePath=false --git-dir=%s %s 2>/dev/null', escapeshellcmd($gitBinary), escapeshellarg($repoPath), $args);
}

function git(string $repoPath, string $args): string {
    return (string) shell_exec(gitCmd($repoPath, $args));
}

// Helper: Default branch of a repo (HEAD if it points at an existing branch, else first branch), '' if empty
function getDefaultRef(string $repoPath): string {
    $head = trim(git($repoPath, 'symbolic-ref --short HEAD'));
    if ($head !== '' && trim(git($repoPath, 'rev-parse --verify -q ' . escapeshellarg('refs/heads/' . $head))) !== '') {
        return $head;
    }
    return trim(git($repoPath, 'for-each-ref --count=1 --format="%(refname:short)" refs/heads/'));
}

// Helper: Prepare PHP for a long binary download (no buffering, no session lock, no time limit)
function prepareDownload(): void {
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    @ini_set('zlib.output_compression', '0');
    @set_time_limit(0);
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
}

// Helper: Run a command and stream its stdout as a file download. Returns false if it produced no output.
function streamCommandDownload(string $cmd, string $downloadName, string $mime): bool {
    $fh = popen($cmd, 'r');
    if ($fh === false) {
        return false;
    }
    $first = (string) fread($fh, 65536);
    if ($first === '') {
        pclose($fh);
        return false;
    }
    prepareDownload();
    header('Content-Type: ' . $mime);
    header('Content-Disposition: attachment; filename="' . $downloadName . '"');
    header('X-Content-Type-Options: nosniff');
    echo $first;
    while (!feof($fh)) {
        $chunk = fread($fh, 65536);
        if ($chunk === false || $chunk === '') {
            if (feof($fh)) { break; }
            continue;
        }
        echo $chunk;
        flush();
    }
    pclose($fh);
    return true;
}

// Streaming ZIP writer (deflate, UTF-8 names, data descriptors). No ZipArchive needed.
// Limits: classic ZIP format, so max 4 GB total and 65535 entries.
final class ZipStreamWriter {
    private array $central = [];
    private int $offset = 0;
    private $deflate = null;
    private $crcCtx = null;
    private int $usize = 0;
    private int $csize = 0;
    private array $cur = [];

    private function out(string $bytes): void {
        echo $bytes;
        $this->offset += strlen($bytes);
    }

    private static function dosTime(int $ts): array {
        $d = getdate($ts > 315532800 ? $ts : 315532800);
        return [
            ($d['hours'] << 11) | ($d['minutes'] << 5) | intdiv($d['seconds'], 2),
            (($d['year'] - 1980) << 9) | ($d['mon'] << 5) | $d['mday'],
        ];
    }

    public function addDir(string $name, int $mtime): void {
        $name = rtrim($name, '/') . '/';
        [$t, $d] = self::dosTime($mtime);
        $off = $this->offset;
        $this->out(pack('VvvvvvVVVvv', 0x04034b50, 20, 0x0800, 0, $t, $d, 0, 0, 0, strlen($name), 0) . $name);
        $this->central[] = ['name' => $name, 'flags' => 0x0800, 'method' => 0, 't' => $t, 'd' => $d, 'crc' => 0,
            'csize' => 0, 'usize' => 0, 'attr' => ((0040755 << 16) | 0x10), 'off' => $off];
    }

    public function beginFile(string $name, int $mtime, int $unixMode): void {
        [$t, $d] = self::dosTime($mtime);
        $this->cur = ['name' => $name, 'flags' => 0x0808, 'method' => 8, 't' => $t, 'd' => $d,
            'attr' => ($unixMode << 16), 'off' => $this->offset];
        $this->out(pack('VvvvvvVVVvv', 0x04034b50, 20, 0x0808, 8, $t, $d, 0, 0, 0, strlen($name), 0) . $name);
        $this->deflate = deflate_init(ZLIB_ENCODING_RAW, ['level' => 6]);
        $this->crcCtx = hash_init('crc32b');
        $this->usize = 0;
        $this->csize = 0;
    }

    public function writeChunk(string $data): void {
        if ($data === '') { return; }
        hash_update($this->crcCtx, $data);
        $this->usize += strlen($data);
        $c = deflate_add($this->deflate, $data, ZLIB_NO_FLUSH);
        $this->csize += strlen($c);
        $this->out($c);
    }

    public function endFile(): void {
        $c = deflate_add($this->deflate, '', ZLIB_FINISH);
        $this->csize += strlen($c);
        $this->out($c);
        $crc = (int) hexdec(hash_final($this->crcCtx));
        $this->out(pack('VVVV', 0x08074b50, $crc, $this->csize, $this->usize));
        $this->central[] = $this->cur + ['crc' => $crc, 'csize' => $this->csize, 'usize' => $this->usize];
        flush();
    }

    public function finish(): void {
        $cdStart = $this->offset;
        foreach ($this->central as $e) {
            $this->out(pack('VvvvvvvVVVvvvvvVV', 0x02014b50, (3 << 8) | 20, 20, $e['flags'], $e['method'], $e['t'], $e['d'],
                $e['crc'], $e['csize'], $e['usize'], strlen($e['name']), 0, 0, 0, 0, $e['attr'], $e['off']) . $e['name']);
        }
        $n = count($this->central);
        $this->out(pack('VvvvvVVv', 0x06054b50, 0, 0, $n, $n, $this->offset - $cdStart, $cdStart, 0));
        flush();
    }
}

// Helper: read exactly $len bytes from a stream (less only at EOF)
function readExact($fh, int $len): string {
    $buf = '';
    while ($len > 0 && !feof($fh)) {
        $chunk = fread($fh, min($len, 65536));
        if ($chunk === false) { break; }
        $buf .= $chunk;
        $len -= strlen($chunk);
    }
    return $buf;
}

// Helper: copy every entry of a tar stream (as produced by `git archive --format=tar`) into a ZipStreamWriter
function tarStreamToZip($fh, ZipStreamWriter $zip): int {
    $count = 0;
    $pax = [];
    while (true) {
        $hdr = readExact($fh, 512);
        if (strlen($hdr) < 512 || trim($hdr, "\0") === '') {
            break;
        }
        $name  = rtrim(substr($hdr, 0, 100), "\0");
        $mode  = octdec(trim(substr($hdr, 100, 8), " \0")) & 07777;
        $size  = (int) octdec(trim(substr($hdr, 124, 12), " \0"));
        $mtime = (int) octdec(trim(substr($hdr, 136, 12), " \0"));
        $type  = $hdr[156];
        $link  = rtrim(substr($hdr, 157, 100), "\0");
        if (substr($hdr, 257, 5) === 'ustar') {
            $pfx = rtrim(substr($hdr, 345, 155), "\0");
            if ($pfx !== '') { $name = $pfx . '/' . $name; }
        }
        $pad = (512 - ($size % 512)) % 512;

        if ($type === 'x' || $type === 'g') {
            $data = readExact($fh, $size);
            readExact($fh, $pad);
            if ($type === 'x') {
                while ($data !== '' && preg_match('/^(\d+) /', $data, $m)) {
                    $rec = substr($data, strlen($m[0]), (int) $m[1] - strlen($m[0]) - 1);
                    $data = substr($data, (int) $m[1]);
                    [$k, $v] = array_pad(explode('=', $rec, 2), 2, '');
                    $pax[$k] = $v;
                }
            }
            continue;
        }
        if (isset($pax['path'])) { $name = $pax['path']; }
        if (isset($pax['linkpath'])) { $link = $pax['linkpath']; }
        $pax = [];

        if ($type === '5') {
            $zip->addDir($name, $mtime);
        } elseif ($type === '0' || $type === "\0") {
            $zip->beginFile($name, $mtime, 0100000 | $mode);
            $left = $size;
            while ($left > 0) {
                $chunk = readExact($fh, min($left, 65536));
                if ($chunk === '') { break; }
                $zip->writeChunk($chunk);
                $left -= strlen($chunk);
            }
            $zip->endFile();
            $count++;
            readExact($fh, $pad);
            continue;
        } elseif ($type === '2') {
            $zip->beginFile($name, $mtime, 0120777);
            $zip->writeChunk($link);
            $zip->endFile();
            $count++;
        }
        readExact($fh, $size + $pad);
    }
    return $count;
}

// Helper: Format an ISO-8601 / Git timestamp string into actual date & clock (YYYY-MM-DD HH:MM:SS)
function formatTimestamp(string $rawDate): string {
    $rawDate = trim($rawDate);
    if ($rawDate === '') {
        return '—';
    }
    try {
        $dt = new DateTimeImmutable($rawDate);
        return $dt->setTimezone(new DateTimeZone(date_default_timezone_get()))->format('Y-m-d H:i:s');
    } catch (Throwable) {
        return $rawDate;
    }
}

// Helper: Get last commit actual date & clock timestamp for a path within a ref
function getEntryTimestamp(string $repoPath, string $ref, string $entryPath): string {
    static $cache = [];
    $key = $repoPath . "\0" . $ref . "\0" . $entryPath;
    if (isset($cache[$key])) {
        return $cache[$key];
    }
    $raw = trim(git($repoPath, 'log -1 --format=%cI ' . escapeshellarg($ref) . ' -- ' . escapeshellarg($entryPath)));
    $cache[$key] = $raw !== '' ? formatTimestamp($raw) : '—';
    return $cache[$key];
}

// Helper: Human-readable size (1024-based)
function formatSize(int $bytes): string {
    if ($bytes < 1024) {
        return $bytes . ' B';
    }
    $units = ['KB', 'MB', 'GB', 'TB'];
    $val = $bytes / 1024;
    $u = 0;
    while ($val >= 1024 && $u < count($units) - 1) {
        $val /= 1024;
        $u++;
    }
    return number_format($val, $val < 10 ? 1 : 0, '.', '') . ' ' . $units[$u];
}

// Helper: Sum file sizes under a tree (recursively), grouped by top-level entry name.
// Only files tracked in the commit are counted, so .git storage is never included.
// Returns ['entries' => [name => ['bytes' => int, 'files' => int]], 'bytes' => int, 'files' => int]
function getTreeSizes(string $repoPath, string $target): array {
    $result = ['entries' => [], 'bytes' => 0, 'files' => 0];
    $raw = git($repoPath, 'ls-tree -r -l -z ' . escapeshellarg($target));
    foreach (explode("\0", $raw) as $rec) {
        // "<mode> <type> <sha> <size>\t<path>"
        if (!preg_match('/^\d+ (blob|commit) [a-f0-9]+\s+(\d+|-)\t(.+)$/s', $rec, $m) || $m[1] !== 'blob') {
            continue;
        }
        $segments = explode('/', $m[3]);
        if (in_array('.git', $segments, true)) {
            continue;
        }
        $bytes = (int) $m[2];
        $top = $segments[0];
        $result['entries'][$top]['bytes'] = ($result['entries'][$top]['bytes'] ?? 0) + $bytes;
        $result['entries'][$top]['files'] = ($result['entries'][$top]['files'] ?? 0) + 1;
        $result['bytes'] += $bytes;
        $result['files']++;
    }
    return $result;
}

// Helper: Check if file path is a PDF
function isPdfFile(string $filePath): bool {
    return strtolower(pathinfo($filePath, PATHINFO_EXTENSION)) === 'pdf';
}

// Helper: Detect image MIME type from file extension
function detectImageMime(string $filePath): ?string {
    $ext = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
    return match ($ext) {
        'jpg', 'jpeg' => 'image/jpeg',
        'png' => 'image/png',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
        'bmp' => 'image/bmp',
        'ico' => 'image/x-icon',
        'svg' => 'image/svg+xml',
        default => null,
    };
}

const TABLE_CP1252 = [
        "\x80" => "\u{20AC}", "\x81" => "\u{0081}", "\x82" => "\u{201A}", "\x83" => "\u{0192}", "\x84" => "\u{201E}", "\x85" => "\u{2026}", "\x86" => "\u{2020}", "\x87" => "\u{2021}",
        "\x88" => "\u{02C6}", "\x89" => "\u{2030}", "\x8A" => "\u{0160}", "\x8B" => "\u{2039}", "\x8C" => "\u{0152}", "\x8D" => "\u{008D}", "\x8E" => "\u{017D}", "\x8F" => "\u{008F}",
        "\x90" => "\u{0090}", "\x91" => "\u{2018}", "\x92" => "\u{2019}", "\x93" => "\u{201C}", "\x94" => "\u{201D}", "\x95" => "\u{2022}", "\x96" => "\u{2013}", "\x97" => "\u{2014}",
        "\x98" => "\u{02DC}", "\x99" => "\u{2122}", "\x9A" => "\u{0161}", "\x9B" => "\u{203A}", "\x9C" => "\u{0153}", "\x9D" => "\u{009D}", "\x9E" => "\u{017E}", "\x9F" => "\u{0178}",
        "\xA0" => "\u{00A0}", "\xA1" => "\u{00A1}", "\xA2" => "\u{00A2}", "\xA3" => "\u{00A3}", "\xA4" => "\u{00A4}", "\xA5" => "\u{00A5}", "\xA6" => "\u{00A6}", "\xA7" => "\u{00A7}",
        "\xA8" => "\u{00A8}", "\xA9" => "\u{00A9}", "\xAA" => "\u{00AA}", "\xAB" => "\u{00AB}", "\xAC" => "\u{00AC}", "\xAD" => "\u{00AD}", "\xAE" => "\u{00AE}", "\xAF" => "\u{00AF}",
        "\xB0" => "\u{00B0}", "\xB1" => "\u{00B1}", "\xB2" => "\u{00B2}", "\xB3" => "\u{00B3}", "\xB4" => "\u{00B4}", "\xB5" => "\u{00B5}", "\xB6" => "\u{00B6}", "\xB7" => "\u{00B7}",
        "\xB8" => "\u{00B8}", "\xB9" => "\u{00B9}", "\xBA" => "\u{00BA}", "\xBB" => "\u{00BB}", "\xBC" => "\u{00BC}", "\xBD" => "\u{00BD}", "\xBE" => "\u{00BE}", "\xBF" => "\u{00BF}",
        "\xC0" => "\u{00C0}", "\xC1" => "\u{00C1}", "\xC2" => "\u{00C2}", "\xC3" => "\u{00C3}", "\xC4" => "\u{00C4}", "\xC5" => "\u{00C5}", "\xC6" => "\u{00C6}", "\xC7" => "\u{00C7}",
        "\xC8" => "\u{00C8}", "\xC9" => "\u{00C9}", "\xCA" => "\u{00CA}", "\xCB" => "\u{00CB}", "\xCC" => "\u{00CC}", "\xCD" => "\u{00CD}", "\xCE" => "\u{00CE}", "\xCF" => "\u{00CF}",
        "\xD0" => "\u{00D0}", "\xD1" => "\u{00D1}", "\xD2" => "\u{00D2}", "\xD3" => "\u{00D3}", "\xD4" => "\u{00D4}", "\xD5" => "\u{00D5}", "\xD6" => "\u{00D6}", "\xD7" => "\u{00D7}",
        "\xD8" => "\u{00D8}", "\xD9" => "\u{00D9}", "\xDA" => "\u{00DA}", "\xDB" => "\u{00DB}", "\xDC" => "\u{00DC}", "\xDD" => "\u{00DD}", "\xDE" => "\u{00DE}", "\xDF" => "\u{00DF}",
        "\xE0" => "\u{00E0}", "\xE1" => "\u{00E1}", "\xE2" => "\u{00E2}", "\xE3" => "\u{00E3}", "\xE4" => "\u{00E4}", "\xE5" => "\u{00E5}", "\xE6" => "\u{00E6}", "\xE7" => "\u{00E7}",
        "\xE8" => "\u{00E8}", "\xE9" => "\u{00E9}", "\xEA" => "\u{00EA}", "\xEB" => "\u{00EB}", "\xEC" => "\u{00EC}", "\xED" => "\u{00ED}", "\xEE" => "\u{00EE}", "\xEF" => "\u{00EF}",
        "\xF0" => "\u{00F0}", "\xF1" => "\u{00F1}", "\xF2" => "\u{00F2}", "\xF3" => "\u{00F3}", "\xF4" => "\u{00F4}", "\xF5" => "\u{00F5}", "\xF6" => "\u{00F6}", "\xF7" => "\u{00F7}",
        "\xF8" => "\u{00F8}", "\xF9" => "\u{00F9}", "\xFA" => "\u{00FA}", "\xFB" => "\u{00FB}", "\xFC" => "\u{00FC}", "\xFD" => "\u{00FD}", "\xFE" => "\u{00FE}", "\xFF" => "\u{00FF}",
    ];

const TABLE_CP865 = [
        "\x80" => "\u{00C7}", "\x81" => "\u{00FC}", "\x82" => "\u{00E9}", "\x83" => "\u{00E2}", "\x84" => "\u{00E4}", "\x85" => "\u{00E0}", "\x86" => "\u{00E5}", "\x87" => "\u{00E7}",
        "\x88" => "\u{00EA}", "\x89" => "\u{00EB}", "\x8A" => "\u{00E8}", "\x8B" => "\u{00EF}", "\x8C" => "\u{00EE}", "\x8D" => "\u{00EC}", "\x8E" => "\u{00C4}", "\x8F" => "\u{00C5}",
        "\x90" => "\u{00C9}", "\x91" => "\u{00E6}", "\x92" => "\u{00C6}", "\x93" => "\u{00F4}", "\x94" => "\u{00F6}", "\x95" => "\u{00F2}", "\x96" => "\u{00FB}", "\x97" => "\u{00F9}",
        "\x98" => "\u{00FF}", "\x99" => "\u{00D6}", "\x9A" => "\u{00DC}", "\x9B" => "\u{00F8}", "\x9C" => "\u{00A3}", "\x9D" => "\u{00D8}", "\x9E" => "\u{20A7}", "\x9F" => "\u{0192}",
        "\xA0" => "\u{00E1}", "\xA1" => "\u{00ED}", "\xA2" => "\u{00F3}", "\xA3" => "\u{00FA}", "\xA4" => "\u{00F1}", "\xA5" => "\u{00D1}", "\xA6" => "\u{00AA}", "\xA7" => "\u{00BA}",
        "\xA8" => "\u{00BF}", "\xA9" => "\u{2310}", "\xAA" => "\u{00AC}", "\xAB" => "\u{00BD}", "\xAC" => "\u{00BC}", "\xAD" => "\u{00A1}", "\xAE" => "\u{00AB}", "\xAF" => "\u{00A4}",
        "\xB0" => "\u{2591}", "\xB1" => "\u{2592}", "\xB2" => "\u{2593}", "\xB3" => "\u{2502}", "\xB4" => "\u{2524}", "\xB5" => "\u{2561}", "\xB6" => "\u{2562}", "\xB7" => "\u{2556}",
        "\xB8" => "\u{2555}", "\xB9" => "\u{2563}", "\xBA" => "\u{2551}", "\xBB" => "\u{2557}", "\xBC" => "\u{255D}", "\xBD" => "\u{255C}", "\xBE" => "\u{255B}", "\xBF" => "\u{2510}",
        "\xC0" => "\u{2514}", "\xC1" => "\u{2534}", "\xC2" => "\u{252C}", "\xC3" => "\u{251C}", "\xC4" => "\u{2500}", "\xC5" => "\u{253C}", "\xC6" => "\u{255E}", "\xC7" => "\u{255F}",
        "\xC8" => "\u{255A}", "\xC9" => "\u{2554}", "\xCA" => "\u{2569}", "\xCB" => "\u{2566}", "\xCC" => "\u{2560}", "\xCD" => "\u{2550}", "\xCE" => "\u{256C}", "\xCF" => "\u{2567}",
        "\xD0" => "\u{2568}", "\xD1" => "\u{2564}", "\xD2" => "\u{2565}", "\xD3" => "\u{2559}", "\xD4" => "\u{2558}", "\xD5" => "\u{2552}", "\xD6" => "\u{2553}", "\xD7" => "\u{256B}",
        "\xD8" => "\u{256A}", "\xD9" => "\u{2518}", "\xDA" => "\u{250C}", "\xDB" => "\u{2588}", "\xDC" => "\u{2584}", "\xDD" => "\u{258C}", "\xDE" => "\u{2590}", "\xDF" => "\u{2580}",
        "\xE0" => "\u{03B1}", "\xE1" => "\u{00DF}", "\xE2" => "\u{0393}", "\xE3" => "\u{03C0}", "\xE4" => "\u{03A3}", "\xE5" => "\u{03C3}", "\xE6" => "\u{00B5}", "\xE7" => "\u{03C4}",
        "\xE8" => "\u{03A6}", "\xE9" => "\u{0398}", "\xEA" => "\u{03A9}", "\xEB" => "\u{03B4}", "\xEC" => "\u{221E}", "\xED" => "\u{03C6}", "\xEE" => "\u{03B5}", "\xEF" => "\u{2229}",
        "\xF0" => "\u{2261}", "\xF1" => "\u{00B1}", "\xF2" => "\u{2265}", "\xF3" => "\u{2264}", "\xF4" => "\u{2320}", "\xF5" => "\u{2321}", "\xF6" => "\u{00F7}", "\xF7" => "\u{2248}",
        "\xF8" => "\u{00B0}", "\xF9" => "\u{2219}", "\xFA" => "\u{00B7}", "\xFB" => "\u{221A}", "\xFC" => "\u{207F}", "\xFD" => "\u{00B2}", "\xFE" => "\u{25A0}", "\xFF" => "\u{00A0}",
    ];

// Helper: Upper-half (0x80-0xFF) byte -> UTF-8 tables for legacy single-byte encodings
function legacyTable(string $enc): array {
    static $tables = [];
    if (!isset($tables[$enc])) {
        $tables[$enc] = $enc === 'CP865' ? TABLE_CP865 : TABLE_CP1252;
    }
    return $tables[$enc];
}

// Helper: Sniff file content. Returns ['binary' => bool, 'encoding' => label].
// Binary if: NUL bytes (unless UTF-16 BOM), or more than 2% control characters
// (TAB, LF, CR, FF, ESC and Ctrl-Z are allowed in text). Text that is not valid UTF-8
// is assumed to be a legacy 8-bit charset: DOS Nordic CP865 if bytes 0x80-0x9F dominate,
// otherwise Windows-1252 / Latin-1.
function analyzeContent(string $bytes): array {
    if ($bytes === '') {
        return ['binary' => false, 'encoding' => ''];
    }
    if (str_starts_with($bytes, "\xFF\xFE")) {
        return ['binary' => false, 'encoding' => 'UTF-16LE'];
    }
    if (str_starts_with($bytes, "\xFE\xFF")) {
        return ['binary' => false, 'encoding' => 'UTF-16BE'];
    }
    $sample = substr($bytes, 0, 65536);
    if (str_contains($sample, "\0")) {
        return ['binary' => true, 'encoding' => ''];
    }
    $controls = preg_match_all('/[\x01-\x08\x0B\x0E-\x19\x1C-\x1F\x7F]/', $sample);
    if ($controls * 50 > strlen($sample)) {
        return ['binary' => true, 'encoding' => ''];
    }
    if (preg_match('//u', $bytes)) {
        if (str_starts_with($bytes, "\xEF\xBB\xBF")) {
            return ['binary' => false, 'encoding' => 'UTF-8 BOM'];
        }
        return ['binary' => false, 'encoding' => preg_match('/[\x80-\xFF]/', $sample) ? 'UTF-8' : 'ASCII'];
    }
    $low  = preg_match_all('/[\x80-\x9F]/', $sample);
    $high = preg_match_all('/[\xA0-\xFF]/', $sample);
    return ['binary' => false, 'encoding' => $low > $high ? 'CP865' : 'Windows-1252'];
}

// Helper: Convert text content to UTF-8 for display according to analyzeContent()'s encoding label
function toUtf8(string $bytes, string $encoding): string {
    switch ($encoding) {
        case 'UTF-8 BOM':
            return substr($bytes, 3);
        case 'UTF-16LE':
        case 'UTF-16BE':
            $body = substr($bytes, 2);
            if (function_exists('mb_convert_encoding')) {
                return (string) mb_convert_encoding($body, 'UTF-8', $encoding);
            }
            if (function_exists('iconv')) {
                return (string) @iconv($encoding, 'UTF-8//IGNORE', $body);
            }
            return $body;
        case 'CP865':
        case 'Windows-1252':
            return strtr($bytes, legacyTable($encoding));
        default:
            return $bytes;
    }
}

// Helper: Friendly label for an encoding
function encodingLabel(string $encoding): string {
    return $encoding === 'CP865' ? 'DOS CP865' : $encoding;
}

// Helper: Check if file path is a known binary format
function isBinaryFile(string $filePath): bool {
    $ext = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
    $binaryExts = [
        'com', 'exe', 'bin', 'dll', 'sys', 'drv', 'ocx',
        'so', 'dylib', 'o', 'obj', 'a', 'lib',
        'dat', 'raw', 'img', 'iso', 'rom', 'fw', 'wasm',
        'class', 'pyc', 'pyo', 'pdb', 'elf',
    ];
    return in_array($ext, $binaryExts, true);
}

// Helper: Guess human-readable file type and icon from entry type & filename
function classifyEntry(string $type, string $name): array {
    if ($type === 'tree') {
        return ['label' => 'Folder', 'icon' => 'icons/folder.svg'];
    }
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    $baseLower = strtolower($name);

    if (in_array($baseLower, ['makefile', 'dockerfile', 'cmakelists.txt'], true)) {
        return ['label' => 'Build Script', 'icon' => 'icons/code.svg'];
    }
    if ($ext === 'pdf') {
        return ['label' => 'PDF Document', 'icon' => 'icons/pdf.svg'];
    }
    if (in_array($ext, ['png', 'jpg', 'jpeg', 'gif', 'webp', 'svg', 'ico', 'bmp'], true)) {
        return ['label' => strtoupper($ext) . ' Image', 'icon' => 'icons/image.svg'];
    }
    if (in_array($ext, ['md', 'markdown'], true)) {
        return ['label' => 'Markdown', 'icon' => 'icons/markdown.svg'];
    }
    if (in_array($ext, ['sh', 'bash', 'zsh', 'ksh', 'bat', 'cmd', 'ps1'], true)) {
        return ['label' => 'Shell Script', 'icon' => 'icons/shell.svg'];
    }
    if (in_array($ext, ['zip', 'tar', 'gz', 'tgz', 'bz2', 'xz', '7z', 'rar'], true)) {
        return ['label' => 'Archive', 'icon' => 'icons/archive.svg'];
    }
    if (isBinaryFile($name)) {
        return ['label' => 'Binary / Executable', 'icon' => 'icons/binary.svg'];
    }

    return match ($ext) {
        'php', 'phtml' => ['label' => 'PHP Source', 'icon' => 'icons/code.svg'],
        'c', 'h' => ['label' => 'C Source', 'icon' => 'icons/code.svg'],
        'cpp', 'cc', 'cxx', 'c++', 'hpp', 'hh', 'hxx', 'h++' => ['label' => 'C++ Source', 'icon' => 'icons/code.svg'],
        'java' => ['label' => 'Java Source', 'icon' => 'icons/code.svg'],
        'kt', 'kts' => ['label' => 'Kotlin Source', 'icon' => 'icons/code.svg'],
        'asm', 's' => ['label' => 'Assembly', 'icon' => 'icons/code.svg'],
        'bas', 'bi', 'bm' => ['label' => 'BASIC Source', 'icon' => 'icons/code.svg'],
        'f', 'for', 'f77', 'ftn', 'fpp', 'f90', 'f95', 'f03', 'f08', 'f18' => ['label' => 'Fortran Source', 'icon' => 'icons/code.svg'],
        'py' => ['label' => 'Python Script', 'icon' => 'icons/code.svg'],
        'js', 'mjs', 'cjs' => ['label' => 'JavaScript', 'icon' => 'icons/code.svg'],
        'ts', 'tsx' => ['label' => 'TypeScript', 'icon' => 'icons/code.svg'],
        'html', 'htm' => ['label' => 'HTML Document', 'icon' => 'icons/code.svg'],
        'css', 'scss', 'sass' => ['label' => 'Stylesheet', 'icon' => 'icons/code.svg'],
        'json' => ['label' => 'JSON Data', 'icon' => 'icons/code.svg'],
        'xml', 'yaml', 'yml', 'toml', 'ini', 'cfg', 'conf' => ['label' => 'Config / Markup', 'icon' => 'icons/code.svg'],
        'sql' => ['label' => 'SQL Script', 'icon' => 'icons/code.svg'],
        'txt', 'log', 'rst' => ['label' => 'Plain Text', 'icon' => 'icons/file.svg'],
        default => $ext !== ''
            ? ['label' => strtoupper($ext) . ' File', 'icon' => 'icons/file.svg']
            : ['label' => 'File', 'icon' => 'icons/file.svg'],
    };
}

// Helper: Format binary bytes into lines of: 8-hex-addr + space + up to 20 hex bytes + printable ASCII (. for non-printable)
function renderBinaryDump(string $bytes): string {
    $len = strlen($bytes);
    if ($len === 0) {
        return '';
    }

    $width = 20;
    $lines = [];

    for ($offset = 0; $offset < $len; $offset += $width) {
        $chunk = substr($bytes, $offset, $width);
        $chunkLen = strlen($chunk);

        $hexParts = [];
        $ascii = '';

        for ($j = 0; $j < $chunkLen; $j++) {
            $ord = ord($chunk[$j]);
            $hexParts[] = sprintf('%02x', $ord);
            $ascii .= ($ord >= 0x20 && $ord <= 0x7E) ? $chunk[$j] : '.';
        }

        $addr = sprintf('%08x', $offset);
        $hexCol = implode(' ', $hexParts);
        $lines[] = h($addr . ' ' . $hexCol . '  ' . $ascii);
    }

    return implode("\n", $lines) . "\n";
}

// Helper: Detect supported syntax language from filename
function detectLanguage(string $filePath): ?string {
    $ext = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
    return match ($ext) {
        'php', 'phtml' => 'php',
        'c', 'h' => 'c',
        'cpp', 'cc', 'cxx', 'c++', 'hpp', 'hh', 'hxx', 'h++' => 'cpp',
        'java' => 'java',
        'kt', 'kts' => 'kotlin',
        'asm', 's' => 'asm',
        'bas', 'bi', 'bm' => 'basic',
        'sh', 'bash', 'zsh', 'ksh' => 'shell',
        'f', 'for', 'f77', 'ftn', 'fpp' => 'fortran-fixed', // FORTRAN 77 style fixed form (.F = preprocessed)
        'f90', 'f95', 'f03', 'f08', 'f18' => 'fortran',     // free form (.F90 etc. = preprocessed)
        default => null,
    };
}

// Helper: Highlight a single line of supported code into safe HTML
function highlightLine(string $line, string $lang, bool &$inBlockComment): string {
    if ($lang === 'fortran' || $lang === 'fortran-fixed') {
        return highlightFortranLine($line, $lang === 'fortran-fixed');
    }
    $len = strlen($line);
    $i = 0;
    $out = '';

    $cKeywords = [
        'auto', 'break', 'case', 'const', 'continue', 'default', 'do', 'else',
        'enum', 'extern', 'for', 'goto', 'if', 'inline', 'register', 'restrict',
        'return', 'sizeof', 'static', 'struct', 'switch', 'typedef', 'union',
        'volatile', 'while', '_Alignas', '_Alignof', '_Atomic', '_Bool',
        '_Complex', '_Generic', '_Imaginary', '_Noreturn', '_Static_assert', '_Thread_local',
    ];
    $cTypes = [
        'void', 'char', 'short', 'int', 'long', 'float', 'double', 'signed',
        'unsigned', 'size_t', 'ssize_t', 'ptrdiff_t', 'intptr_t', 'uintptr_t',
        'int8_t', 'int16_t', 'int32_t', 'int64_t', 'uint8_t', 'uint16_t',
        'uint32_t', 'uint64_t', 'bool', 'true', 'false', 'NULL', 'FILE',
    ];
    $cppExtraKeywords = [
        'alignas', 'alignof', 'and', 'and_eq', 'asm', 'bitand', 'bitor', 'catch',
        'class', 'compl', 'concept', 'consteval', 'constexpr', 'constinit',
        'const_cast', 'co_await', 'co_return', 'co_yield', 'decltype', 'delete',
        'dynamic_cast', 'explicit', 'export', 'friend', 'mutable', 'namespace',
        'new', 'noexcept', 'not', 'not_eq', 'nullptr', 'operator', 'or', 'or_eq',
        'private', 'protected', 'public', 'reinterpret_cast', 'requires',
        'static_assert', 'static_cast', 'template', 'this', 'thread_local',
        'throw', 'try', 'typeid', 'typename', 'using', 'virtual', 'wchar_t',
        'char8_t', 'char16_t', 'char32_t', 'xor', 'xor_eq',
    ];
    $cppExtraTypes = [
        'string', 'wstring', 'string_view', 'vector', 'array', 'map', 'unordered_map',
        'set', 'unordered_set', 'optional', 'variant', 'pair', 'tuple',
        'unique_ptr', 'shared_ptr', 'weak_ptr', 'span', 'std',
    ];
    $phpKeywords = [
        'abstract', 'and', 'array', 'as', 'break', 'callable', 'case', 'catch',
        'class', 'clone', 'const', 'continue', 'declare', 'default', 'do',
        'echo', 'else', 'elseif', 'empty', 'enddeclare', 'endfor', 'endforeach',
        'endif', 'endswitch', 'endwhile', 'enum', 'eval', 'exit', 'extends',
        'final', 'finally', 'fn', 'for', 'foreach', 'function', 'global', 'goto',
        'if', 'implements', 'include', 'include_once', 'instanceof', 'insteadof',
        'interface', 'isset', 'list', 'match', 'namespace', 'new', 'or', 'print',
        'private', 'protected', 'public', 'readonly', 'require', 'require_once',
        'return', 'static', 'switch', 'throw', 'trait', 'try', 'unset', 'use',
        'var', 'while', 'xor', 'yield', 'from',
    ];
    $phpBuiltins = [
        'true', 'false', 'null', 'int', 'float', 'string', 'bool', 'mixed',
        'void', 'never', 'object', 'self', 'parent',
    ];
    $javaKeywords = [
        'abstract', 'assert', 'break', 'case', 'catch', 'class', 'const',
        'continue', 'default', 'do', 'else', 'enum', 'exports', 'extends',
        'final', 'finally', 'for', 'goto', 'if', 'implements', 'import',
        'instanceof', 'interface', 'module', 'native', 'new', 'non-sealed',
        'package', 'permits', 'private', 'protected', 'public', 'record',
        'requires', 'return', 'sealed', 'static', 'strictfp', 'super', 'switch',
        'synchronized', 'this', 'throw', 'throws', 'transient', 'try', 'var',
        'void', 'volatile', 'while', 'yield',
    ];
    $javaTypes = [
        'boolean', 'byte', 'char', 'double', 'float', 'int', 'long', 'short',
        'String', 'Object', 'Integer', 'Long', 'Double', 'Float', 'Boolean',
        'Character', 'Byte', 'Short', 'List', 'Map', 'Set', 'Optional', 'true',
        'false', 'null',
    ];
    $kotlinKeywords = [
        'abstract', 'actual', 'annotation', 'as', 'break', 'by', 'catch',
        'class', 'companion', 'const', 'constructor', 'continue', 'crossinline',
        'data', 'delegate', 'do', 'dynamic', 'else', 'enum', 'expect',
        'external', 'false', 'field', 'file', 'final', 'finally', 'for', 'fun',
        'get', 'if', 'import', 'in', 'infix', 'init', 'inline', 'inner',
        'interface', 'internal', 'is', 'lateinit', 'noinline', 'null', 'object',
        'open', 'operator', 'out', 'override', 'package', 'param', 'private',
        'property', 'protected', 'public', 'receiver', 'reified', 'return',
        'sealed', 'set', 'setparam', 'super', 'suspend', 'tailrec', 'this',
        'throw', 'true', 'try', 'typealias', 'typeof', 'val', 'var', 'vararg',
        'when', 'where', 'while',
    ];
    $kotlinTypes = [
        'Any', 'Boolean', 'Byte', 'Char', 'Double', 'Float', 'Int', 'Long',
        'Nothing', 'Short', 'String', 'Unit', 'Array', 'IntArray', 'LongArray',
        'DoubleArray', 'FloatArray', 'BooleanArray', 'ByteArray', 'ShortArray',
        'CharArray', 'List', 'MutableList', 'Map', 'MutableMap', 'Set',
        'MutableSet', 'Pair', 'Triple',
    ];
    $asmKeywords = [
        'mov', 'movzx', 'movsx', 'lea', 'push', 'pop', 'call', 'ret', 'jmp',
        'je', 'jne', 'jz', 'jnz', 'jg', 'jge', 'jl', 'jle', 'ja', 'jae', 'jb',
        'jbe', 'loop', 'add', 'sub', 'adc', 'sbb', 'imul', 'mul', 'idiv', 'div',
        'inc', 'dec', 'neg', 'cmp', 'test', 'and', 'or', 'xor', 'not', 'shl',
        'shr', 'sar', 'rol', 'ror', 'nop', 'syscall', 'int', 'hlt',
        'ldr', 'str', 'ldrb', 'strb', 'ldp', 'stp', 'b', 'bl', 'bx', 'blx',
        'beq', 'bne', 'bgt', 'bge', 'blt', 'ble', 'svc', 'adr', 'adrp',
    ];
    $asmTypes = [
        'rax', 'rbx', 'rcx', 'rdx', 'rsi', 'rdi', 'rbp', 'rsp', 'r8', 'r9',
        'r10', 'r11', 'r12', 'r13', 'r14', 'r15', 'eax', 'ebx', 'ecx', 'edx',
        'esi', 'edi', 'ebp', 'esp', 'ax', 'bx', 'cx', 'dx', 'al', 'ah', 'bl',
        'bh', 'cl', 'ch', 'dl', 'dh', 'x0', 'x1', 'x2', 'x3', 'x4', 'x5', 'x6',
        'x7', 'x8', 'x29', 'x30', 'sp', 'w0', 'w1', 'w2', 'w3', 'r0', 'r1',
        'r2', 'r3', 'r4', 'r5', 'r6', 'r7', 'lr', 'pc', 'byte', 'word', 'dword',
        'qword', 'ptr',
    ];
    $basicKeywords = [
        'print', 'input', 'let', 'dim', 'redim', 'if', 'then', 'else', 'elseif',
        'endif', 'end', 'for', 'to', 'step', 'next', 'while', 'wend', 'do',
        'loop', 'until', 'select', 'case', 'goto', 'gosub', 'return', 'sub',
        'end sub', 'function', 'end function', 'call', 'const', 'data', 'read',
        'restore', 'open', 'close', 'as', 'and', 'or', 'xor', 'not', 'mod',
    ];
    $basicTypes = [
        'integer', 'long', 'single', 'double', 'string', 'byte', 'ubyte',
        'uinteger', 'ulong', 'boolean', 'any', 'true', 'false',
    ];
    $shellKeywords = [
        'if', 'then', 'else', 'elif', 'fi', 'for', 'in', 'do', 'done', 'while',
        'until', 'case', 'esac', 'function', 'select', 'time', 'return', 'exit',
        'break', 'continue', 'local', 'export', 'readonly', 'declare', 'typeset',
        'unset', 'shift', 'source', 'eval', 'exec',
    ];
    $shellBuiltins = [
        'echo', 'printf', 'read', 'cd', 'pwd', 'test', 'true', 'false',
        'mkdir', 'rm', 'cp', 'mv', 'ls', 'cat', 'grep', 'sed', 'awk', 'find',
        'chmod', 'chown', 'git',
    ];

    while ($i < $len) {
        $ch = $line[$i];

        if ($inBlockComment) {
            $endPos = strpos($line, '*/', $i);
            if ($endPos === false) {
                $out .= '<span class="tok-cmt">' . h(substr($line, $i)) . '</span>';
                return $out;
            }
            $out .= '<span class="tok-cmt">' . h(substr($line, $i, $endPos + 2 - $i)) . '</span>';
            $i = $endPos + 2;
            $inBlockComment = false;
            continue;
        }

        if (
            ($ch === '/' && ($line[$i + 1] ?? '') === '/' && in_array($lang, ['c', 'cpp', 'php', 'java', 'kotlin'], true)) ||
            ($ch === '#' && in_array($lang, ['php', 'shell'], true)) ||
            ($ch === ';' && $lang === 'asm') ||
            ($ch === "'" && $lang === 'basic')
        ) {
            $out .= '<span class="tok-cmt">' . h(substr($line, $i)) . '</span>';
            break;
        }

        if ($lang === 'basic' && preg_match('/^rem(?=\s|$)/i', substr($line, $i), $m)) {
            $prevChar = $i > 0 ? $line[$i - 1] : '';
            if ($prevChar === '' || (!ctype_alnum($prevChar) && $prevChar !== '_')) {
                $out .= '<span class="tok-cmt">' . h(substr($line, $i)) . '</span>';
                break;
            }
        }

        if ($ch === '/' && ($line[$i + 1] ?? '') === '*' && in_array($lang, ['c', 'cpp', 'java', 'kotlin'], true)) {
            $endPos = strpos($line, '*/', $i + 2);
            if ($endPos === false) {
                $out .= '<span class="tok-cmt">' . h(substr($line, $i)) . '</span>';
                $inBlockComment = true;
                break;
            }
            $out .= '<span class="tok-cmt">' . h(substr($line, $i, $endPos + 2 - $i)) . '</span>';
            $i = $endPos + 2;
            continue;
        }

        if (in_array($lang, ['c', 'cpp'], true) && $ch === '#' && trim(substr($line, 0, $i)) === '') {
            $out .= '<span class="tok-prep">' . h(substr($line, $i)) . '</span>';
            break;
        }
        if ($lang === 'asm' && $ch === '.' && preg_match('/^\.[a-zA-Z_][a-zA-Z0-9_]*/', substr($line, $i), $m)) {
            $out .= '<span class="tok-prep">' . h($m[0]) . '</span>';
            $i += strlen($m[0]);
            continue;
        }

        if (in_array($lang, ['php', 'shell'], true) && $ch === '$') {
            if ($lang === 'shell' && preg_match('/^\$\{[a-zA-Z_][a-zA-Z0-9_]*\}/', substr($line, $i), $m)) {
                $out .= '<span class="tok-var">' . h($m[0]) . '</span>';
                $i += strlen($m[0]);
                continue;
            }
            if (preg_match('/^\$[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*/', substr($line, $i), $m)) {
                $out .= '<span class="tok-var">' . h($m[0]) . '</span>';
                $i += strlen($m[0]);
                continue;
            }
        }

        if ($ch === '"' || ($ch === "'" && $lang !== 'basic')) {
            $quote = $ch;
            $j = $i + 1;
            while ($j < $len) {
                if ($line[$j] === '\\' && $lang !== 'shell' || ($lang === 'shell' && $quote === '"' && $line[$j] === '\\')) {
                    $j += 2;
                    continue;
                }
                if ($line[$j] === $quote) {
                    $j++;
                    break;
                }
                $j++;
            }
            $out .= '<span class="tok-str">' . h(substr($line, $i, $j - $i)) . '</span>';
            $i = $j;
            continue;
        }

        if (preg_match('/^(?:0[xX][0-9a-fA-F_]+|0[bB][01_]+|\d+(?:_\d+)*(?:\.\d+(?:_\d+)*)?(?:[eE][+-]?\d+)?)[uUlLfFdD]*/', substr($line, $i), $m)) {
            $prevChar = $i > 0 ? $line[$i - 1] : '';
            if ($prevChar === '' || (!ctype_alnum($prevChar) && $prevChar !== '_')) {
                $out .= '<span class="tok-num">' . h($m[0]) . '</span>';
                $i += strlen($m[0]);
                continue;
            }
        }

        $identRe = $lang === 'shell' ? '/^[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff-]*/' : '/^[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*/';
        if (preg_match($identRe, substr($line, $i), $m)) {
            $word = $m[0];
            $i += strlen($word);

            $isKeyword = false;
            $isType = false;
            switch ($lang) {
                case 'php':
                    $isKeyword = in_array(strtolower($word), $phpKeywords, true);
                    $isType = in_array(strtolower($word), $phpBuiltins, true);
                    break;
                case 'java':
                    $isKeyword = in_array($word, $javaKeywords, true);
                    $isType = in_array($word, $javaTypes, true);
                    break;
                case 'kotlin':
                    $isKeyword = in_array($word, $kotlinKeywords, true);
                    $isType = in_array($word, $kotlinTypes, true);
                    break;
                case 'asm':
                    $isKeyword = in_array(strtolower($word), $asmKeywords, true);
                    $isType = in_array(strtolower($word), $asmTypes, true);
                    break;
                case 'basic':
                    $isKeyword = in_array(strtolower($word), $basicKeywords, true);
                    $isType = in_array(strtolower($word), $basicTypes, true);
                    break;
                case 'shell':
                    $isKeyword = in_array($word, $shellKeywords, true);
                    $isType = in_array($word, $shellBuiltins, true);
                    break;
                default:
                    $isKeyword = in_array($word, $cKeywords, true) || ($lang === 'cpp' && in_array($word, $cppExtraKeywords, true));
                    $isType = in_array($word, $cTypes, true) || ($lang === 'cpp' && in_array($word, $cppExtraTypes, true));
                    break;
            }

            if ($isKeyword) {
                $out .= '<span class="tok-kw">' . h($word) . '</span>';
            } elseif ($isType) {
                $out .= '<span class="tok-type">' . h($word) . '</span>';
            } else {
                $out .= h($word);
            }
            continue;
        }

        $out .= h($ch);
        $i++;
    }

    return $out;
}

// Helper: Highlight one line of Fortran.
// Fixed form: C, c, *, ! or D in column 1 = comment line; columns 1-5 = statement label;
// column 6 = continuation mark; columns 73+ = sequence numbers (ignored by compilers).
// Tab format (DEC): label, TAB, then an optional digit 1-9 marking a continuation line.
// Free form: ! starts a comment anywhere outside a string, & marks continuation.
function highlightFortranLine(string $line, bool $fixedForm): string {
    if ($line === '') {
        return '';
    }
    if (str_starts_with(ltrim($line), '#')) {
        return '<span class="tok-prep">' . h($line) . '</span>'; // C preprocessor (.F, .F90, .fpp)
    }
    if (!$fixedForm) {
        return highlightFortranCode($line);
    }
    if (strpbrk($line[0], 'cC*!dD') !== false) {
        return '<span class="tok-cmt">' . h($line) . '</span>';
    }
    $seq = '';
    if (preg_match('/^([ 0-9]{0,5})\t([1-9]?)/', $line, $m)) {
        [$label, $cont, $body] = [$m[1] . "\t", $m[2], substr($line, strlen($m[0]))];
    } else {
        [$label, $cont, $body] = [substr($line, 0, 5), substr($line, 5, 1), substr($line, 6, 66)];
        $seq = (string) substr($line, 72);
    }
    $out = preg_replace_callback('/\d+/', static fn($d) => '<span class="tok-num">' . $d[0] . '</span>', h($label));
    $out .= ($cont !== '' && $cont !== ' ' && $cont !== '0') ? '<span class="tok-prep">' . h($cont) . '</span>' : h($cont);
    $out .= highlightFortranCode($body);
    return $out . ($seq !== '' ? '<span class="tok-cmt">' . h($seq) . '</span>' : '');
}

// Helper: Highlight Fortran statements (case-insensitive keywords, '' / "" escapes in strings)
function highlightFortranCode(string $code): string {
    static $keywords = null, $types;
    if ($keywords === null) {
        $keywords = array_flip([
            'program', 'end', 'endprogram', 'subroutine', 'endsubroutine', 'function', 'endfunction',
            'module', 'endmodule', 'submodule', 'endsubmodule', 'use', 'only', 'implicit', 'none',
            'contains', 'call', 'return', 'if', 'then', 'else', 'elseif', 'endif', 'do', 'enddo',
            'while', 'select', 'selectcase', 'endselect', 'case', 'default', 'where', 'elsewhere',
            'endwhere', 'forall', 'endforall', 'interface', 'endinterface', 'type', 'endtype',
            'class', 'allocate', 'deallocate', 'allocatable', 'dimension', 'parameter', 'intent',
            'in', 'out', 'inout', 'optional', 'pointer', 'target', 'save', 'data', 'common',
            'equivalence', 'external', 'intrinsic', 'goto', 'go', 'to', 'continue', 'stop',
            'pause', 'print', 'write', 'read', 'open', 'close', 'inquire', 'format', 'rewind',
            'backspace', 'endfile', 'result', 'recursive', 'pure', 'impure', 'elemental',
            'private', 'public', 'protected', 'procedure', 'abstract', 'extends', 'associate',
            'endassociate', 'block', 'endblock', 'blockdata', 'exit', 'cycle', 'entry', 'include',
            'nullify', 'sequence', 'namelist', 'value', 'bind', 'import', 'concurrent',
            'critical', 'endcritical', 'sync', 'all', 'images', 'memory', 'lock', 'unlock',
            'error', 'volatile', 'asynchronous', 'contiguous', 'codimension', 'non_overridable',
            'deferred', 'final', 'generic', 'operator', 'assignment', 'enum', 'endenum',
            'enumerator', 'kind', 'len', 'assign', 'endmodule', 'is', 'rank',
        ]);
        $types = array_flip([
            'integer', 'real', 'double', 'precision', 'doubleprecision', 'complex',
            'doublecomplex', 'character', 'logical', 'byte',
        ]);
    }
    $len = strlen($code);
    $i = 0;
    $out = '';
    while ($i < $len) {
        $ch = $code[$i];
        $rest = substr($code, $i);
        if ($ch === '!') {
            return $out . '<span class="tok-cmt">' . h($rest) . '</span>';
        }
        if ($ch === '"' || $ch === "'") {
            $j = $i + 1;
            while ($j < $len) {
                if ($code[$j] === $ch) {
                    if (($code[$j + 1] ?? '') === $ch) { // doubled quote = literal quote
                        $j += 2;
                        continue;
                    }
                    $j++;
                    break;
                }
                $j++;
            }
            $out .= '<span class="tok-str">' . h(substr($code, $i, $j - $i)) . '</span>';
            $i = $j;
            continue;
        }
        if ($ch === '&') {
            $out .= '<span class="tok-prep">&amp;</span>';
            $i++;
            continue;
        }
        // Dot operators and logical constants: .eq. .and. .true. ...
        if ($ch === '.' && preg_match('/^\.(true|false|eq|ne|lt|le|gt|ge|and|or|not|eqv|neqv)\./i', $rest, $m)) {
            $cls = in_array(strtolower($m[1]), ['true', 'false'], true) ? 'tok-type' : 'tok-kw';
            $out .= '<span class="' . $cls . '">' . h($m[0]) . '</span>';
            $i += strlen($m[0]);
            continue;
        }
        // Numbers: 42, 3.14, 1.0d0, 6.02e23, 1.5_dp, .5 (a dot followed by a dot operator is not part of the number)
        if (preg_match('/^(?:\d+(?:\.(?![a-z]+\.)\d*)?|\.\d+)(?:[eEdDqQ][+-]?\d+)?(?:_[a-zA-Z0-9_]+)?/i', $rest, $m)) {
            $prevChar = $i > 0 ? $code[$i - 1] : '';
            if ($prevChar === '' || (!ctype_alnum($prevChar) && $prevChar !== '_')) {
                $out .= '<span class="tok-num">' . h($m[0]) . '</span>';
                $i += strlen($m[0]);
                continue;
            }
        }
        if (preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*/', $rest, $m)) {
            $word = strtolower($m[0]);
            if (isset($keywords[$word])) {
                $out .= '<span class="tok-kw">' . h($m[0]) . '</span>';
            } elseif (isset($types[$word])) {
                $out .= '<span class="tok-type">' . h($m[0]) . '</span>';
            } else {
                $out .= h($m[0]);
            }
            $i += strlen($m[0]);
            continue;
        }
        $out .= h($ch);
        $i++;
    }
    return $out;
}

// Helper: Render full source with line numbers and optional syntax highlighting
// Helper: Describe line endings of text content: 'LF', 'CRLF', 'CR', 'Mixed' or '' (single line)
function detectLineEndings(string $content): string {
    $crlf = substr_count($content, "\r\n");
    $lf   = substr_count($content, "\n") - $crlf;
    $cr   = substr_count($content, "\r") - $crlf;
    $kinds = array_keys(array_filter(['CRLF' => $crlf, 'LF' => $lf, 'CR' => $cr]));
    return count($kinds) > 1 ? 'Mixed' : ($kinds[0] ?? '');
}

// Helper: Normalize CRLF / CR line endings to LF (a stray \r renders as an extra line break inside <pre>)
function normalizeNewlines(string $content): string {
    return str_replace(["\r\n", "\r"], "\n", $content);
}

function renderCodeLines(string $content, ?string $lang): string {
    $lines = explode("\n", normalizeNewlines($content));
    $inBlockComment = false;
    $out = '';
    foreach ($lines as $idx => $line) {
        $lineHtml = $lang !== null ? highlightLine($line, $lang, $inBlockComment) : h($line);
        $out .= '<span class="line-num" id="L' . ($idx + 1) . '">' . ($idx + 1) . '</span>' . $lineHtml . "\n";
    }
    return $out;
}

// Helper: Base to diff a commit against: its first parent, or the empty tree for a root commit
function commitDiffBase(string $repoPath, string $hash): string {
    $parents = preg_split('/\s+/', trim(git($repoPath, 'rev-list --parents -n 1 ' . escapeshellarg($hash))));
    if (isset($parents[1]) && $parents[1] !== '') {
        return $parents[1];
    }
    return trim(git($repoPath, 'hash-object -t tree /dev/null'));
}

// Helper: Files changed between $base and $hash (renames detected):
// list of ['status' => A|M|D|R|T|..., 'path' => new path, 'old' => old path, 'add' => int|null, 'del' => int|null]
function getCommitFiles(string $repoPath, string $base, string $hash): array {
    $range = escapeshellarg($base) . ' ' . escapeshellarg($hash);
    $files = [];
    $tokens = explode("\0", git($repoPath, 'diff -M --name-status -z ' . $range));
    for ($i = 0; $i + 1 < count($tokens); ) {
        $status = $tokens[$i++];
        if ($status === '') {
            break;
        }
        $old = $tokens[$i++];
        $new = $old;
        if ($status[0] === 'R' || $status[0] === 'C') {
            $new = $tokens[$i++] ?? $old;
        }
        $files[] = ['status' => $status[0], 'path' => $new, 'old' => $old, 'add' => null, 'del' => null];
    }
    // numstat comes in the same order; renames are "a\td\t\0old\0new\0"
    $tokens = explode("\0", git($repoPath, 'diff -M --numstat -z ' . $range));
    $idx = 0;
    for ($i = 0; $i < count($tokens) && $idx < count($files); ) {
        $rec = $tokens[$i++];
        if (!preg_match('/^(\d+|-)\t(\d+|-)\t(.*)$/s', $rec, $m)) {
            continue;
        }
        if ($m[3] === '') {
            $i += 2; // rename: old and new path follow
        }
        $files[$idx]['add'] = $m[1] === '-' ? null : (int) $m[1];
        $files[$idx]['del'] = $m[2] === '-' ? null : (int) $m[2];
        $idx++;
    }
    return $files;
}

// Helper: Wrap characters [$start, $end) of the text in highlighted HTML with <span class="dw">,
// closing and reopening the span around any tags so the markup stays well nested.
function markHtmlRange(string $html, int $start, int $end): string {
    if ($start >= $end) {
        return $html;
    }
    $out = '';
    $pos = 0;      // position in the original (unescaped) text
    $open = false;
    $len = strlen($html);
    for ($i = 0; $i < $len; ) {
        if (!$open && $pos === $start) { $out .= '<span class="dw">'; $open = true; }
        if ($open && $pos === $end)    { $out .= '</span>'; $open = false; }
        $c = $html[$i];
        if ($c === '<') {
            $close = strpos($html, '>', $i);
            $close = $close === false ? $len - 1 : $close;
            $tag = substr($html, $i, $close - $i + 1);
            $out .= $open ? '</span>' . $tag . '<span class="dw">' : $tag;
            $i = $close + 1;
            continue;
        }
        if ($c === '&') {
            $semi = strpos($html, ';', $i);
            $semi = ($semi === false || $semi - $i > 10) ? $i : $semi;
            $out .= substr($html, $i, $semi - $i + 1);
            $i = $semi + 1;
        } else {
            $out .= $c;
            $i++;
        }
        $pos++;
    }
    if ($open) {
        $out .= '</span>';
    }
    return $out;
}

// Helper: Byte range [start, end) of $a that differs from $b (common prefix/suffix removed),
// aligned to UTF-8 character boundaries; null if the lines share nothing
function changedRange(string $a, string $b): ?array {
    $la = strlen($a);
    $lb = strlen($b);
    $p = 0;
    while ($p < $la && $p < $lb && $a[$p] === $b[$p]) { $p++; }
    $s = 0;
    while ($s < $la - $p && $s < $lb - $p && $a[$la - 1 - $s] === $b[$lb - 1 - $s]) { $s++; }
    while ($p > 0 && (ord($a[$p]) & 0xC0) === 0x80) { $p--; }
    $end = $la - $s;
    while ($end < $la && (ord($a[$end]) & 0xC0) === 0x80) { $end++; }
    if ($p === 0 && $end === $la) {
        return null;
    }
    return [$p, $end];
}

// Helper: Render a unified diff of one file as a side-by-side table (GitHub style)
function renderSplitDiff(string $diff, ?string $lang, int $maxLines = 20000): string {
    $lines = explode("\n", normalizeNewlines(asUtf8($diff)));
    $rows = [];   // each: ['hunk' => text] or ['l' => [num, kind, text]|null, 'r' => ...]
    $dels = [];
    $adds = [];
    $flush = static function () use (&$rows, &$dels, &$adds): void {
        $n = max(count($dels), count($adds));
        for ($k = 0; $k < $n; $k++) {
            $rows[] = ['l' => $dels[$k] ?? null, 'r' => $adds[$k] ?? null];
        }
        $dels = [];
        $adds = [];
    };
    $oldNo = 0;
    $newNo = 0;
    $inHunk = false;
    $notes = [];
    $truncated = false;
    foreach ($lines as $line) {
        if (count($rows) >= $maxLines) {
            $truncated = true;
            break;
        }
        if (preg_match('/^@@ -(\d+)(?:,\d+)? \+(\d+)(?:,\d+)? @@(.*)$/', $line, $m)) {
            $flush();
            $oldNo = (int) $m[1];
            $newNo = (int) $m[2];
            $inHunk = true;
            $rows[] = ['hunk' => $line];
            continue;
        }
        if (!$inHunk) {
            if (str_starts_with($line, 'Binary files ')) {
                $notes[] = 'Binary file not shown.';
            }
            continue;
        }
        if ($line === '') {
            continue; // trailing newline of the diff output (empty context lines are " ")
        }
        $c = $line[0];
        $text = substr($line, 1);
        if ($c === '-') {
            $dels[] = [$oldNo++, 'del', $text];
        } elseif ($c === '+') {
            $adds[] = [$newNo++, 'add', $text];
        } elseif ($c === ' ') {
            $flush();
            $rows[] = ['l' => [$oldNo++, 'ctx', $text], 'r' => [$newNo++, 'ctx', $text]];
        } elseif ($c === '\\') {
            continue; // "\ No newline at end of file"
        } else {
            $inHunk = false; // next file header (should not happen with a path filter)
        }
    }
    $flush();

    if (!array_filter($rows, static fn($r) => !isset($r['hunk']))) {
        $msg = $notes[0] ?? 'No content changes (empty file, rename or mode change only).';
        return '<div class="muted diff-empty">' . h($msg) . '</div>';
    }

    // Highlight each side with its own comment state, then mark changed words in paired lines
    $commentL = false;
    $commentR = false;
    $cell = static function (?array $side, ?string $other, bool &$inComment) use ($lang): string {
        if ($side === null) {
            return '<td class="sd-num sd-empty"></td><td class="sd-code sd-empty"></td>';
        }
        [$no, $kind, $text] = $side;
        $html = $lang !== null ? highlightLine($text, $lang, $inComment) : h($text);
        if ($other !== null && $kind !== 'ctx' && ($range = changedRange($text, $other)) !== null) {
            $html = markHtmlRange($html, $range[0], $range[1]);
        }
        $sign = $kind === 'add' ? '+' : ($kind === 'del' ? '-' : ' ');
        return '<td class="sd-num sd-' . $kind . '">' . $no . '</td>'
             . '<td class="sd-code sd-' . $kind . '" data-sign="' . $sign . '">' . $html . '</td>';
    };

    $out = '<table class="split-diff"><colgroup><col class="sd-numcol"><col><col class="sd-numcol"><col></colgroup><tbody>';
    foreach ($rows as $row) {
        if (isset($row['hunk'])) {
            $commentL = $commentR = false;
            $out .= '<tr class="sd-hunk"><td colspan="4">' . h($row['hunk']) . '</td></tr>';
            continue;
        }
        $l = $row['l'];
        $r = $row['r'];
        $paired = $l !== null && $r !== null && $l[1] === 'del' && $r[1] === 'add';
        $out .= '<tr>'
              . $cell($l, $paired ? $r[2] : null, $commentL)
              . $cell($r, $paired ? $l[2] : null, $commentR)
              . '</tr>';
    }
    if ($truncated) {
        $out .= '<tr class="sd-hunk"><td colspan="4">Diff truncated after ' . $maxLines . ' rows.</td></tr>';
    }
    return $out . '</tbody></table>';
}

// Helper: Lightweight, XSS-safe Markdown renderer
function renderMarkdown(string $md): string {
    $md = str_replace(["\r\n", "\r"], "\n", $md);

    $codeBlocks = [];
    $md = preg_replace_callback('/^```([a-zA-Z0-9_-]*)\n(.*?)\n```[ \t]*$/ms', static function ($m) use (&$codeBlocks) {
        $key = '%%CODEBLOCK_' . count($codeBlocks) . '%%';
        $lang = $m[1] !== '' ? ' class="language-' . h($m[1]) . '"' : '';
        $codeBlocks[$key] = '<pre><code' . $lang . '>' . h($m[2]) . '</code></pre>';
        return $key;
    }, $md);

    $inline = static function (string $text): string {
        $inlineCodes = [];
        $text = preg_replace_callback('/`([^`\n]+)`/', static function ($m) use (&$inlineCodes) {
            $key = '%%INLINECODE' . count($inlineCodes) . '%%'; // no underscore: it would be read as emphasis
            $inlineCodes[$key] = '<code>' . h($m[1]) . '</code>';
            return $key;
        }, $text);

        $text = h($text);

        $text = preg_replace_callback('/!\[([^\]]*)\]\(([^)\s]+)\)/', static function ($m) {
            $url = html_entity_decode($m[2], ENT_QUOTES, 'UTF-8');
            if (!preg_match('/^(https?:\/\/|\.{0,2}\/|[^:]+$)/i', $url)) {
                return h($m[0]);
            }
            return '<img src="' . h($url) . '" alt="' . $m[1] . '" style="max-width:100%;">';
        }, $text);

        $text = preg_replace_callback('/\[([^\]]+)\]\(([^)\s]+)\)/', static function ($m) {
            $url = html_entity_decode($m[2], ENT_QUOTES, 'UTF-8');
            if (!preg_match('/^(https?:\/\/|mailto:|#|\.{0,2}\/|[^:]+$)/i', $url)) {
                return h($m[0]);
            }
            return '<a href="' . h($url) . '">' . $m[1] . '</a>';
        }, $text);

        $text = preg_replace('/\*\*(.+?)\*\*|__(.+?)__/', '<strong>$1$2</strong>', $text);
        $text = preg_replace('/(?<!\*)\*(?!\*)(.+?)(?<!\*)\*(?!\*)|(?<!_)_(?!_)(.+?)(?<!_)_(?!_)/', '<em>$1$2</em>', $text);
        $text = preg_replace('/~~(.+?)~~/', '<del>$1</del>', $text);

        return strtr($text, $inlineCodes);
    };

    $lines = explode("\n", $md);
    $html = [];
    $count = count($lines);
    $i = 0;
    $indentRe = '/^(?: {4}| {0,3}\t)/'; // one level of code indentation
    $inList = false; // after a list, indented lines belong to its last item and are not code

    while ($i < $count) {
        $line = $lines[$i];
        $trimmed = trim($line);

        if ($trimmed === '') {
            $i++;
            continue;
        }

        if (!preg_match('/^[ \t]/', $line)) {
            $inList = false;
        }

        // Indented code block; blank lines inside it are kept
        if (!$inList && preg_match($indentRe, $line)) {
            $codeLines = [];
            while ($i < $count && (trim($lines[$i]) === '' || preg_match($indentRe, $lines[$i]))) {
                $codeLines[] = preg_replace($indentRe, '', $lines[$i]);
                $i++;
            }
            while (trim(end($codeLines)) === '') {
                array_pop($codeLines);
            }
            $html[] = '<pre><code>' . h(implode("\n", $codeLines)) . '</code></pre>';
            continue;
        }

        if (isset($codeBlocks[$trimmed])) {
            $html[] = $codeBlocks[$trimmed];
            $i++;
            continue;
        }

        if (preg_match('/^(\*{3,}|-{3,}|_{3,})$/', $trimmed)) {
            $html[] = '<hr>';
            $i++;
            continue;
        }

        if (preg_match('/^(#{1,6})\s+(.+)$/', $line, $m)) {
            $level = strlen($m[1]);
            $html[] = "<h{$level}>" . $inline(trim($m[2])) . "</h{$level}>";
            $i++;
            continue;
        }

        if (str_starts_with($trimmed, '>')) {
            $quoteLines = [];
            while ($i < $count && str_starts_with(trim($lines[$i]), '>')) {
                $quoteLines[] = preg_replace('/^\s*>\s?/', '', $lines[$i]);
                $i++;
            }
            $html[] = '<blockquote>' . renderMarkdown(implode("\n", $quoteLines)) . '</blockquote>';
            continue;
        }

        if (str_contains($line, '|') && ($i + 1 < $count) && preg_match('/^\s*\|?[\s:-]+\|[\s|:-]*$/', $lines[$i + 1])) {
            $parseRow = static function (string $row): array {
                $row = trim($row);
                $row = trim($row, '|');
                return array_map('trim', explode('|', $row));
            };
            $headers = $parseRow($line);
            $i += 2;
            $table = '<table><thead><tr>';
            foreach ($headers as $th) {
                $table .= '<th>' . $inline($th) . '</th>';
            }
            $table .= '</tr></thead><tbody>';
            while ($i < $count && str_contains($lines[$i], '|') && trim($lines[$i]) !== '') {
                $cells = $parseRow($lines[$i]);
                $table .= '<tr>';
                foreach ($headers as $idx => $_) {
                    $table .= '<td>' . $inline($cells[$idx] ?? '') . '</td>';
                }
                $table .= '</tr>';
                $i++;
            }
            $table .= '</tbody></table>';
            $html[] = $table;
            continue;
        }

        if (preg_match('/^\s*[-*+]\s+(.+)$/', $line)) {
            $items = [];
            while ($i < $count && preg_match('/^\s*[-*+]\s+(.+)$/', $lines[$i], $m)) {
                $items[] = '<li>' . $inline($m[1]) . '</li>';
                $i++;
            }
            $html[] = '<ul>' . implode('', $items) . '</ul>';
            $inList = true;
            continue;
        }

        if (preg_match('/^\s*\d+\.\s+(.+)$/', $line)) {
            $items = [];
            while ($i < $count && preg_match('/^\s*\d+\.\s+(.+)$/', $lines[$i], $m)) {
                $items[] = '<li>' . $inline($m[1]) . '</li>';
                $i++;
            }
            $html[] = '<ol>' . implode('', $items) . '</ol>';
            $inList = true;
            continue;
        }

        $paraLines = [];
        while ($i < $count) {
            $cur = $lines[$i];
            $curTrim = trim($cur);
            // Always take the first line: no rule above wanted it (e.g. an indented "# comment"), so stopping here would loop forever
            if ($paraLines !== [] && (
                $curTrim === '' ||
                isset($codeBlocks[$curTrim]) ||
                (($inList || !preg_match($indentRe, $cur)) && preg_match('/^(#{1,6}\s|[-*+]\s|\d+\.\s|>\s?|(\*{3,}|-{3,}|_{3,})$)/', $curTrim))
            )) {
                break;
            }
            $paraLines[] = $cur;
            $i++;
        }
        $html[] = '<p>' . $inline(implode(' ', $paraLines)) . '</p>';
    }

    return implode("\n", $html);
}

// Helper: Normalize and validate a relative repo key inside $reposDir
function normalizeRepoKey(string $raw): string {
    $clean = str_replace('\\', '/', trim($raw));
    $parts = [];
    foreach (explode('/', $clean) as $part) {
        if ($part === '' || $part === '.') {
            continue;
        }
        if ($part === '..') {
            return '';
        }
        $parts[] = $part;
    }
    return implode('/', $parts);
}

// Helper: Validate a safe single directory/file segment name
function isSafeSegment(string $seg): bool {
    return $seg !== '' && $seg !== '.' && $seg !== '..' && !str_contains($seg, '/') && !str_contains($seg, '\\') && (bool) preg_match('/^[a-zA-Z0-9._-]+$/', $seg);
}

// Files that can be added from the web: name => pattern for root files that count as "already there"
const ADDABLE_FILES = [
    'README.md'  => '/^readme(\.(md|markdown|txt|rst))?$/i',
    'LICENCE.md' => '/^(licen[cs]e|copying)(\.(md|markdown|txt|rst))?$/i',
];

// Licence templates for LICENCE.md: label => file in licences/ (standard texts; the GNU ones must stay unmodified)
const LICENCE_TEMPLATES = [
    'MIT'                       => 'mit.txt',
    'BSD 2-Clause (simplified)' => 'bsd-2-clause.txt',
    'BSD 3-Clause (new)'        => 'bsd-3-clause.txt',
    'BSD 4-Clause (original)'   => 'bsd-4-clause.txt',
    'Apache 2.0'                => 'apache-2.0.txt',
    'GPL 3.0'                   => 'gpl-3.0.md',
    'LGPL 3.0'                  => 'lgpl-3.0.md',
];

// Helper: Licence templates as label => text, with the year and $commitName / $commitEmail (if set) filled in
function getLicenceTexts(): array {
    global $commitName, $commitEmail;
    $holder = $commitName !== '' && $commitEmail !== '' ? $commitName . ' <' . $commitEmail . '>' : $commitName . $commitEmail;
    $year   = date('Y');
    $texts  = [];
    foreach (LICENCE_TEMPLATES as $label => $file) {
        $text = @file_get_contents(__DIR__ . '/licences/' . $file);
        if ($text === false) {
            continue;
        }
        if (str_contains($text, '[year]')) { // MIT and BSD
            $text = strtr($text, ['[year]' => $year] + ($holder !== '' ? ['[name]' => $holder, '[organization]' => $commitName !== '' ? $commitName : $holder] : []));
        } elseif ($holder !== '' && $file === 'apache-2.0.txt') {
            $text = strtr($text, ['[yyyy]' => $year, '[name of copyright owner]' => $holder]);
        } elseif ($holder !== '') {
            // The GNU licence texts may not be changed, so the copyright line goes above them
            $text = 'Copyright (C) ' . $year . ' ' . $holder . "\n\n---\n\n" . $text;
        }
        $texts[$label] = $text;
    }
    return $texts;
}

// Helper: Run git with data on stdin and extra environment variables. Returns [ok, stdout, stderr].
function gitInput(string $repoPath, array $args, string $input = '', array $env = []): array {
    global $gitBinary;
    // stdin and stderr are temp files, so large input or output cannot deadlock on full pipes
    $in  = tmpfile();
    $err = tmpfile();
    if ($in === false || $err === false) {
        return [false, '', 'could not create a temporary file'];
    }
    fwrite($in, $input);
    rewind($in);
    $proc = @proc_open(array_merge([$gitBinary, '--git-dir=' . $repoPath], $args), [0 => $in, 1 => ['pipe', 'w'], 2 => $err], $pipes, null, $env + getenv());
    if (!is_resource($proc)) {
        return [false, '', 'could not run git'];
    }
    $out = (string) stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $ok = proc_close($proc) === 0;
    rewind($err);
    return [$ok, $out, trim((string) stream_get_contents($err))];
}

// Helper: Branch that HEAD names, whether or not it has any commits yet
function getHeadBranch(string $repoPath): string {
    $head = trim(git($repoPath, 'symbolic-ref --short HEAD'));
    return $head !== '' ? $head : 'master';
}

// Helper: ADDABLE_FILES names with no counterpart in the root of a branch (all of them if it has no commits)
function getMissingFiles(string $repoPath, string $branch): array {
    $names = explode("\0", git($repoPath, 'ls-tree -z --name-only ' . escapeshellarg('refs/heads/' . $branch)));
    return array_values(array_filter(array_keys(ADDABLE_FILES), static fn($f) => !preg_grep(ADDABLE_FILES[$f], $names)));
}

// Helper: [name, e-mail] used for commits made from the web
function getCommitIdentity(): array {
    global $commitName, $commitEmail, $pageTitle;
    $user = (string) ($_SERVER['REMOTE_USER'] ?? $_SERVER['REDIRECT_REMOTE_USER'] ?? $_SERVER['PHP_AUTH_USER'] ?? '');
    $user = $user !== '' ? $user : $pageTitle;
    $host = (string) ($_SERVER['SERVER_NAME'] ?? '');
    return [
        $commitName !== '' ? $commitName : $user,
        $commitEmail !== '' ? $commitEmail : $user . '@' . ($host !== '' ? $host : 'localhost'),
    ];
}

// Commit new root files (name => content) to a branch of a bare repo, creating the branch if it has no commits.
// Returns '' on success, else an error message.
function commitNewFiles(string $repoPath, string $branch, array $files, string $message): string {
    $refName = 'refs/heads/' . $branch;
    $parent  = trim(git($repoPath, 'rev-parse --verify -q ' . escapeshellarg($refName . '^{commit}')));

    $tree = '';
    if ($parent !== '') {
        [$ok, $tree, $err] = gitInput($repoPath, ['ls-tree', '-z', $parent]);
        if (!$ok) {
            return $err;
        }
    }
    foreach ($files as $name => $content) {
        [$ok, $blob, $err] = gitInput($repoPath, ['hash-object', '-w', '--stdin'], $content);
        if (!$ok) {
            return $err;
        }
        $tree .= '100644 blob ' . trim($blob) . "\t" . $name . "\0";
    }
    [$ok, $treeHash, $err] = gitInput($repoPath, ['mktree', '-z'], $tree);
    if (!$ok) {
        return $err;
    }

    [$name, $email] = getCommitIdentity();
    $env = ['GIT_AUTHOR_NAME' => $name, 'GIT_AUTHOR_EMAIL' => $email, 'GIT_COMMITTER_NAME' => $name, 'GIT_COMMITTER_EMAIL' => $email];
    $args = ['commit-tree', trim($treeHash)];
    if ($parent !== '') {
        array_push($args, '-p', $parent);
    }
    [$ok, $commit, $err] = gitInput($repoPath, $args, $message . "\n", $env);
    if (!$ok) {
        return $err;
    }
    // Only move the branch if it is still where we read it ('' = must not exist), so a simultaneous push is never lost
    [$ok, , $err] = gitInput($repoPath, ['update-ref', '-m', 'commit (web)', $refName, trim($commit), $parent], '', $env);
    return $ok ? '' : ($err !== '' ? $err : 'could not update the branch');
}

// Discover groups (top-level non-repo directories) under $reposDir
function getGroups(string $dir): array {
    $realBase = realpath($dir);
    if ($realBase === false || !is_dir($realBase)) {
        return [];
    }
    $groups = [];
    $items = @scandir($realBase);
    if ($items === false) {
        return [];
    }
    foreach ($items as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $fullPath = $realBase . '/' . $entry;
        if (!is_dir($fullPath)) {
            continue;
        }
        if (str_ends_with($entry, '.git') || is_file($fullPath . '/HEAD')) {
            continue;
        }
        $groups[] = $entry;
    }
    natcasesort($groups);
    return array_values($groups);
}

// Discover bare repositories across top-level and grouped subdirectories
function getRepos(string $dir): array {
    $realBase = realpath($dir);
    if ($realBase === false || !is_dir($realBase)) {
        return [];
    }

    $repos = [];
    $scan = static function (string $currentDir, string $relPrefix, int $depth) use (&$scan, &$repos, $realBase): void {
        if ($depth > 4) {
            return;
        }
        $items = @scandir($currentDir);
        if ($items === false) {
            return;
        }
        foreach ($items as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $fullPath = $currentDir . '/' . $entry;
            if (!is_dir($fullPath)) {
                continue;
            }
            $realRepo = realpath($fullPath);
            if ($realRepo === false || !str_starts_with($realRepo, $realBase . '/')) {
                continue;
            }

            $relKey = $relPrefix === '' ? $entry : $relPrefix . '/' . $entry;
            if (str_ends_with($entry, '.git') || is_file($fullPath . '/HEAD')) {
                $group = $relPrefix !== '' ? $relPrefix : 'Ungrouped';
                $descFile = $fullPath . '/description';
                $desc = is_file($descFile) ? trim((string) file_get_contents($descFile)) : '';
                if (str_starts_with($desc, 'Unnamed repository;')) {
                    $desc = '';
                }
                $lastCommitRaw = trim(git($fullPath, 'log -1 --format=%cI --all'));
                $repos[$relKey] = [
                    'key'         => $relKey,
                    'name'        => $entry,
                    'group'       => $group,
                    'path'        => $fullPath,
                    'desc_file'   => $descFile,
                    'description' => $desc,
                    'updated'     => $lastCommitRaw !== '' ? formatTimestamp($lastCommitRaw) : 'Empty',
                ];
            } else {
                $scan($fullPath, $relKey, $depth + 1);
            }
        }
    };

    $scan($realBase, '', 0);
    ksort($repos, SORT_NATURAL | SORT_FLAG_CASE);
    return $repos;
}

// Most recently pushed branches across all repositories, newest first (one entry per branch: its latest push).
// Bare repositories keep no push log by default, but a push rewrites the branch's ref file, so its modification
// time is used. Branches without such a file (packed by "git gc") fall back to the date of their latest commit.
function getRecentPushes(array $repos, int $limit): array {
    $pushes = [];
    foreach ($repos as $r) {
        if ($r['updated'] === 'Empty') {
            continue;
        }
        $out = git($r['path'], 'for-each-ref --format=' . escapeshellarg('%(refname:lstrip=2)%00%(objectname)%00%(committerdate:unix)%00%(authorname)%00%(contents:subject)') . ' refs/heads/');
        foreach (explode("\n", trim($out, "\n")) as $line) {
            $f = explode("\0", $line, 5);
            if (count($f) !== 5) {
                continue;
            }
            [$branch, $hash, $commitTime, $author, $subject] = $f;
            $refFile = $r['path'] . '/refs/heads/' . $branch;
            $mtime = is_file($refFile) ? @filemtime($refFile) : false;
            $pushes[] = [
                'repo'    => $r,
                'branch'  => $branch,
                'hash'    => $hash,
                'time'    => $mtime !== false ? $mtime : (int) $commitTime,
                'author'  => $author,
                'subject' => $subject,
            ];
        }
    }
    usort($pushes, static fn($a, $b) => $b['time'] <=> $a['time']);
    return array_slice($pushes, 0, $limit);
}

$repos = getRepos($reposDir);
$topGroups = getGroups($reposDir);
// A message left by a POST that ended in a redirect
$flashMessage = (string) ($_SESSION['flash'] ?? '');
$flashError = false;
unset($_SESSION['flash']);

// Handle POST actions: create_group | rename_group | create_repo | rename_repo | update_description | add_files
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrf = (string) ($_POST['csrf_token'] ?? '');
    $postAction = (string) ($_POST['action'] ?? '');

    if (!hash_equals((string) $_SESSION['csrf_token'], $csrf)) {
        $flashMessage = 'Invalid security token. Please try again.';
        $flashError = true;
    } elseif ($postAction === 'create_group') {
        $groupName = trim((string) ($_POST['group_name'] ?? ''));
        $realBase = realpath($reposDir);
        if ($realBase === false || !is_dir($realBase)) {
            $flashMessage = 'Repositories root directory does not exist: ' . $reposDir;
            $flashError = true;
        } elseif (!isSafeSegment($groupName)) {
            $flashMessage = 'Invalid group name. Use only letters, numbers, dots, underscores, or hyphens.';
            $flashError = true;
        } else {
            $targetGroupDir = $realBase . '/' . $groupName;
            if (file_exists($targetGroupDir)) {
                $flashMessage = 'A group or item named "' . $groupName . '" already exists.';
                $flashError = true;
            } elseif (!@mkdir($targetGroupDir, 0775, true)) {
                $flashMessage = 'Failed to create group directory "' . $groupName . '". Check permissions.';
                $flashError = true;
            } else {
                $repos = getRepos($reposDir);
                $topGroups = getGroups($reposDir);
                $flashMessage = 'Created group "' . $groupName . '".';
            }
        }
    } elseif ($postAction === 'rename_group') {
        $oldName = trim((string) ($_POST['old_group'] ?? ''));
        $newName = trim((string) ($_POST['new_group'] ?? ''));
        $realBase = realpath($reposDir);
        if ($realBase === false || !is_dir($realBase)) {
            $flashMessage = 'Repositories root directory does not exist: ' . $reposDir;
            $flashError = true;
        } elseif (!in_array($oldName, $topGroups, true)) {
            $flashMessage = 'Group "' . $oldName . '" does not exist.';
            $flashError = true;
        } elseif ($newName === $oldName) {
            $flashMessage = 'The new name is the same as the old one.';
            $flashError = true;
        } elseif (!isSafeSegment($newName) || str_ends_with(strtolower($newName), '.git') || $newName === 'Ungrouped') {
            $flashMessage = 'Invalid group name. Use only letters, numbers, dots, underscores, or hyphens (not ending in .git, and not "Ungrouped").';
            $flashError = true;
        } else {
            $oldDir = $realBase . '/' . $oldName;
            $newDir = $realBase . '/' . $newName;
            // file_exists() is case-insensitive on some filesystems; allow a pure case change
            if (file_exists($newDir) && strtolower($newName) !== strtolower($oldName)) {
                $flashMessage = 'A group or item named "' . $newName . '" already exists.';
                $flashError = true;
            } elseif (!is_dir($oldDir) || is_link($oldDir) || !@rename($oldDir, $newDir)) {
                $flashMessage = 'Failed to rename group "' . $oldName . '". Check permissions.';
                $flashError = true;
            } else {
                $repos = getRepos($reposDir);
                $topGroups = getGroups($reposDir);
                $flashMessage = 'Renamed group "' . $oldName . '" to "' . $newName . '". Clone URLs for its repositories have changed.';
            }
        }
    } elseif ($postAction === 'create_repo') {
        $rawRepoName = trim((string) ($_POST['repo_name'] ?? ''));
        $targetGroup = trim((string) ($_POST['target_group'] ?? ''));
        $initialDesc = str_replace(["\r\n", "\r"], ' ', trim((string) ($_POST['description'] ?? '')));
        $realBase = realpath($reposDir);

        $repoFolderName = $rawRepoName;
        if ($repoFolderName !== '' && !str_ends_with(strtolower($repoFolderName), '.git')) {
            $repoFolderName .= '.git';
        }

        if ($realBase === false || !is_dir($realBase)) {
            $flashMessage = 'Repositories root directory does not exist: ' . $reposDir;
            $flashError = true;
        } elseif (!isSafeSegment($repoFolderName) || $repoFolderName === '.git') {
            $flashMessage = 'Invalid repository name. Use only letters, numbers, dots, underscores, or hyphens.';
            $flashError = true;
        } elseif ($targetGroup !== '' && !in_array($targetGroup, $topGroups, true)) {
            $flashMessage = 'Selected group does not exist.';
            $flashError = true;
        } else {
            $parentDir = $targetGroup !== '' ? ($realBase . '/' . $targetGroup) : $realBase;
            $newRepoPath = $parentDir . '/' . $repoFolderName;
            if (file_exists($newRepoPath)) {
                $flashMessage = 'Repository "' . $repoFolderName . '" already exists in that location.';
                $flashError = true;
            } else {
                $initCmd = sprintf('%s init --bare %s 2>&1', escapeshellcmd($gitBinary), escapeshellarg($newRepoPath));
                $initOutput = trim((string) shell_exec($initCmd));
                if (!is_dir($newRepoPath) || !is_file($newRepoPath . '/HEAD')) {
                    $flashMessage = 'Failed to initialize bare repository: ' . ($initOutput !== '' ? $initOutput : 'unknown error');
                    $flashError = true;
                } else {
                    if ($initialDesc !== '') {
                        @file_put_contents($newRepoPath . '/description', $initialDesc . "\n", LOCK_EX);
                    }
                    $createdKey = $targetGroup !== '' ? ($targetGroup . '/' . $repoFolderName) : $repoFolderName;
                    // Go to the new repository, which shows how to get started
                    $_SESSION['flash'] = 'Created bare repository "' . $createdKey . '".';
                    header('Location: ?' . http_build_query(['r' => $createdKey]), true, 303);
                    exit;
                }
            }
        }
    } elseif ($postAction === 'rename_repo') {
        $targetRepoKey = normalizeRepoKey((string) ($_POST['repo'] ?? ''));
        $newName = trim((string) ($_POST['new_name'] ?? ''));
        $oldName = $repos[$targetRepoKey]['name'] ?? '';
        // Keep the .git ending if the repository has one (it may be left out in the form)
        if ($newName !== '' && str_ends_with(strtolower($oldName), '.git') && !str_ends_with(strtolower($newName), '.git')) {
            $newName .= '.git';
        }

        if ($oldName === '') {
            $flashMessage = 'Repository not found.';
            $flashError = true;
        } elseif ($newName === $oldName) {
            $flashMessage = 'The new name is the same as the old one.';
            $flashError = true;
        } elseif (!isSafeSegment($newName) || strtolower($newName) === '.git') {
            $flashMessage = 'Invalid repository name. Use only letters, numbers, dots, underscores, or hyphens.';
            $flashError = true;
        } else {
            $oldPath = $repos[$targetRepoKey]['path'];
            $newPath = dirname($oldPath) . '/' . $newName;
            // On a case-insensitive filesystem a pure case change finds the repository itself; that is allowed
            if (file_exists($newPath) && fileinode($newPath) !== fileinode($oldPath)) {
                $flashMessage = 'A repository or item named "' . $newName . '" already exists in that location.';
                $flashError = true;
            } elseif (!@rename($oldPath, $newPath)) {
                $flashMessage = 'Failed to rename repository "' . $oldName . '". Check permissions.';
                $flashError = true;
            } else {
                $repos = getRepos($reposDir);
                $flashMessage = 'Renamed repository "' . $oldName . '" to "' . $newName . '". Its clone URL has changed.';
            }
        }
    } elseif ($postAction === 'update_description') {
        $targetRepoKey = normalizeRepoKey((string) ($_POST['repo'] ?? ''));
        $newDesc = str_replace(["\r\n", "\r"], ' ', trim((string) ($_POST['description'] ?? '')));

        if ($targetRepoKey === '' || !isset($repos[$targetRepoKey])) {
            $flashMessage = 'Repository not found.';
            $flashError = true;
        } else {
            $descPath = $repos[$targetRepoKey]['desc_file'];
            $written = @file_put_contents($descPath, ($newDesc !== '' ? $newDesc : 'Unnamed repository; edit this file \'description\' to name the repository.') . "\n", LOCK_EX);
            if ($written === false) {
                $flashMessage = 'Could not write to description file for ' . $targetRepoKey . '. Check file permissions.';
                $flashError = true;
            } else {
                $repos = getRepos($reposDir);
                $flashMessage = 'Updated description for ' . $targetRepoKey . '.';
            }
        }
    } elseif ($postAction === 'add_files') {
        $targetRepoKey = normalizeRepoKey((string) ($_POST['repo'] ?? ''));
        $branch        = (string) ($_POST['branch'] ?? '');
        $chosen        = array_values(array_intersect(array_keys(ADDABLE_FILES), array_map('strval', (array) ($_POST['add'] ?? []))));
        $contents      = (array) ($_POST['content'] ?? []);
        $message       = trim(str_replace(["\r\n", "\r"], "\n", (string) ($_POST['message'] ?? '')));
        $flashError    = true;

        if ($targetRepoKey === '' || !isset($repos[$targetRepoKey])) {
            $flashMessage = 'Repository not found.';
        } elseif (empty($chosen)) {
            $flashMessage = 'Select at least one file to add.';
        } else {
            $targetPath = $repos[$targetRepoKey]['path'];
            $heads = array_filter(explode("\n", trim(git($targetPath, 'for-each-ref --format="%(refname:lstrip=2)" refs/heads/'))));
            $existing = array_diff($chosen, getMissingFiles($targetPath, $branch));
            if (!in_array($branch, $heads, true) && !(empty($heads) && $branch === getHeadBranch($targetPath))) {
                $flashMessage = 'Branch "' . $branch . '" does not exist.';
            } elseif (!empty($existing)) {
                $flashMessage = 'Nothing was committed: the branch already has a ' . implode(' and a ', array_map(static fn($f) => pathinfo($f, PATHINFO_FILENAME), $existing)) . ' file.';
            } else {
                $files = [];
                foreach ($chosen as $f) {
                    $text = rtrim(str_replace(["\r\n", "\r"], "\n", (string) ($contents[$f] ?? '')));
                    $files[$f] = $text === '' ? '' : $text . "\n";
                }
                $error = commitNewFiles($targetPath, $branch, $files, $message !== '' ? $message : 'Add ' . implode(' and ', $chosen));
                if ($error === '') {
                    $_SESSION['flash'] = 'Committed ' . implode(' and ', $chosen) . ' to ' . $branch . '.';
                    header('Location: ?' . http_build_query(['r' => $targetRepoKey, 'ref' => $branch]), true, 303);
                    exit;
                }
                $flashMessage = 'Could not commit: ' . $error;
            }
        }
    }
}

// Parse request parameters
$repoKey     = isset($_GET['r']) ? normalizeRepoKey((string) $_GET['r']) : '';
$groupFilter = isset($_GET['g']) ? trim((string) $_GET['g']) : '';
$action      = $_GET['a'] ?? 'tree'; // tree | blob | commits | file_commits | commit | zip | addfiles
$ref         = preg_replace('/[^a-zA-Z0-9._\/\-]/', '', (string) ($_GET['ref'] ?? ''));
$path        = trim(str_replace('..', '', (string) ($_GET['p'] ?? '')), '/');
$hash        = preg_replace('/[^a-f0-9]/', '', (string) ($_GET['h'] ?? ''));
$rawMode     = isset($_GET['raw']) && $_GET['raw'] === '1';

$repo = ($repoKey !== '' && isset($repos[$repoKey])) ? $repos[$repoKey] : null;

$groupBuckets = ['Ungrouped' => []];
foreach ($topGroups as $g) {
    $groupBuckets[$g] = [];
}
foreach ($repos as $r) {
    $gKey = $r['group'];
    if (!isset($groupBuckets[$gKey])) {
        $groupBuckets[$gKey] = [];
    }
    $groupBuckets[$gKey][] = $r;
}
$activeGroup = ($groupFilter !== '' && isset($groupBuckets[$groupFilter])) ? $groupFilter : null;

$branches = [];
$tags     = [];
if ($repo !== null) {
    $rawBranches = trim(git($repo['path'], 'for-each-ref --format="%(refname:short)" refs/heads/'));
    $branches = $rawBranches !== '' ? explode("\n", $rawBranches) : [];

    $rawTags = trim(git($repo['path'], 'for-each-ref --sort=-creatordate --format="%(refname:short)" refs/tags/'));
    $tags = $rawTags !== '' ? explode("\n", $rawTags) : [];

    if ($ref === '') {
        $headRef = trim(git($repo['path'], 'symbolic-ref --short HEAD'));
        if ($headRef !== '' && in_array($headRef, $branches, true)) {
            $ref = $headRef;
        } elseif (!empty($branches)) {
            $ref = $branches[0];
        } else {
            $ref = 'HEAD';
        }
    }
}
$isEmptyRepo = $repo !== null && empty($branches) && empty($tags);
// Branch that new files can be committed to: the selected one, or the future default branch of an empty repository
$addBranch    = $repo === null ? '' : (empty($branches) ? getHeadBranch($repo['path']) : (in_array($ref, $branches, true) ? $ref : ''));
$missingFiles = $addBranch !== '' && ($action === 'tree' || $action === 'addfiles') ? getMissingFiles($repo['path'], $addBranch) : [];

function url(array $params): string {
    return '?' . http_build_query(array_filter($params, static fn($v) => $v !== '' && $v !== null));
}

// Helper: filesystem/zip-safe slug
function slugify(string $s, string $fallback): string {
    $slug = trim((string) preg_replace('/[^a-zA-Z0-9._-]/', '-', $s), '-');
    return $slug !== '' ? $slug : $fallback;
}

function notFoundText(string $msg): void {
    header('HTTP/1.1 404 Not Found');
    header('Content-Type: text/plain; charset=utf-8');
    echo $msg;
    exit;
}

// ============================================================================
// SEARCH (a=search): file names or file contents, across all repositories, one group,
// one repository, or a sub-directory of one repository. Searches the files of a branch
// (each repository's default branch, or the chosen ref in single-repository scope).
// ============================================================================
const SEARCH_MAX_RESULTS  = 500;  // matching names, or matching lines, in total
const SEARCH_MAX_PER_FILE = 20;   // matching lines shown per file (content search)
const SEARCH_TIME_BUDGET  = 25.0; // seconds; stop starting new repositories after this

// Helper: Bytes of one line/name as valid UTF-8 (legacy 8-bit text is read as Windows-1252)
function asUtf8(string $s): string {
    return preg_match('//u', $s) ? $s : toUtf8($s, 'Windows-1252');
}

// Helper: Build the PCRE used to match names and highlight hits, or null if the regex is invalid.
// Plain queries are literal substrings, unless they contain * or ? (glob, matched against the whole name).
function searchPattern(string $q, bool $regex, bool $caseSensitive, bool $forNames): ?string {
    $flags = 'u' . ($caseSensitive ? '' : 'i');
    if ($regex) {
        $pattern = '~' . str_replace('~', '\~', $q) . '~' . $flags;
    } elseif ($forNames && strpbrk($q, '*?') !== false) {
        $pattern = '~^' . strtr(preg_quote($q, '~'), ['\*' => '.*', '\?' => '.']) . '$~' . $flags;
    } else {
        $pattern = '~' . preg_quote($q, '~') . '~' . $flags;
    }
    return @preg_match($pattern, '') === false ? null : $pattern;
}

// Helper: HTML-escape $text with every match of $pattern wrapped in <mark>
function highlightMatches(string $text, ?string $pattern): string {
    if ($pattern === null || !preg_match_all($pattern, $text, $m, PREG_OFFSET_CAPTURE)) {
        return h($text);
    }
    $out = '';
    $pos = 0;
    foreach ($m[0] as [$hit, $offset]) {
        if ($hit === '' || $offset < $pos) {
            continue;
        }
        $out .= h(substr($text, $pos, $offset - $pos)) . '<mark>' . h($hit) . '</mark>';
        $pos = $offset + strlen($hit);
    }
    return $out . h(substr($text, $pos));
}

// Helper: Shorten a long line to a window around its first match
function clipLine(string $line, ?string $pattern, int $max = 240): string {
    if (strlen($line) <= $max) {
        return $line;
    }
    $start = 0;
    if ($pattern !== null && preg_match($pattern, $line, $m, PREG_OFFSET_CAPTURE)) {
        $start = max(0, $m[0][1] - 60);
    }
    $clip = mb_strcut($line, $start, $max, 'UTF-8');
    return ($start > 0 ? '…' : '') . $clip . ($start + strlen($clip) < strlen($line) ? '…' : '');
}

// Search one repository. Returns ['hits' => [...], 'truncated' => bool, 'count' => matches stored].
// Name hits: ['path', 'type']. Content hits: ['path', 'lines' => [[lineNo, text]], 'more' => int].
function searchRepo(string $repoPath, string $ref, string $subPath, string $mode, string $q, ?string $pattern, bool $regex, bool $caseSensitive, int $budget): array {
    $hits = [];
    $count = 0;
    $truncated = false;

    if ($mode === 'name') {
        $treeish = $subPath === '' ? $ref : $ref . ':' . $subPath;
        $fh = popen(gitCmd($repoPath, 'ls-tree -r -t -z ' . escapeshellarg($treeish)), 'r');
        if ($fh === false) {
            return ['hits' => [], 'truncated' => false, 'count' => 0];
        }
        // Each record: "<mode> <type> <hash>\t<path>\0". Match on the name, or on the
        // whole path (relative to the searched folder) when the query contains a slash.
        $buffer = '';
        while (!feof($fh)) {
            $buffer .= (string) fread($fh, 65536);
            while (($nul = strpos($buffer, "\0")) !== false) {
                $record = substr($buffer, 0, $nul);
                $buffer = substr($buffer, $nul + 1);
                if (!preg_match('/^\d+ (blob|tree|commit) [0-9a-f]+\t(.+)$/s', $record, $m)) {
                    continue;
                }
                $rel = $m[2]; // raw bytes: used in links, converted only for matching and display
                $subject = asUtf8(str_contains($q, '/') ? $rel : basename($rel));
                if (preg_match($pattern, $subject)) {
                    if ($count >= $budget) {
                        $truncated = true;
                        break 2;
                    }
                    $hits[] = ['path' => ($subPath === '' ? '' : $subPath . '/') . $rel, 'type' => $m[1]];
                    $count++;
                }
            }
        }
        pclose($fh);
        return ['hits' => $hits, 'truncated' => $truncated, 'count' => $count];
    }

    // Content: git grep over the tree of $ref (text files only)
    $args = '--literal-pathspecs grep --no-color -I -n -z'
        . ($caseSensitive ? '' : ' -i')
        . ($regex ? ' -E' : ' -F')
        . ' -e ' . escapeshellarg($q) . ' ' . escapeshellarg($ref)
        . ($subPath !== '' ? ' -- ' . escapeshellarg($subPath) : '');
    $fh = popen(gitCmd($repoPath, $args), 'r');
    if ($fh === false) {
        return ['hits' => [], 'truncated' => false, 'count' => 0];
    }
    $prefixLen = strlen($ref) + 1; // output lines are "<ref>:<path>\0<lineNo>\0<text>"
    $byPath = [];
    while (($line = fgets($fh)) !== false) {
        $parts = explode("\0", rtrim($line, "\r\n"), 3);
        if (count($parts) < 3) {
            continue;
        }
        $filePath = substr($parts[0], $prefixLen);
        if (!isset($byPath[$filePath])) {
            if ($count >= $budget) {
                $truncated = true;
                break;
            }
            $byPath[$filePath] = count($hits);
            $hits[] = ['path' => $filePath, 'lines' => [], 'more' => 0];
        }
        $i = $byPath[$filePath];
        if (count($hits[$i]['lines']) >= SEARCH_MAX_PER_FILE) {
            $hits[$i]['more']++;
            continue;
        }
        if ($count >= $budget) {
            $truncated = true;
            break;
        }
        $hits[$i]['lines'][] = [(int) $parts[1], clipLine(asUtf8(rtrim($parts[2], "\r")), $pattern)];
        $count++;
    }
    pclose($fh);
    return ['hits' => $hits, 'truncated' => $truncated, 'count' => $count];
}

// Stream a whole ref (a=zip) or selected files/folders (a=zipsel, POST sel[]) as a ZIP download
if ($repo !== null && ($action === 'zip' || $action === 'zipsel')) {
    $repoSlug = slugify(preg_replace('/\.git$/i', '', $repo['name']), 'repo');
    $refSlug  = slugify($ref !== '' ? $ref : 'HEAD', 'HEAD');
    $prefix   = $repoSlug . '-' . $refSlug . '/';
    $args     = 'archive --format=zip --prefix=' . escapeshellarg($prefix) . ' ' . escapeshellarg($ref);
    $downloadName = $repoSlug . '-' . $refSlug . '.zip';

    if ($action === 'zipsel') {
        $sel = $_POST['sel'] ?? [];
        $paths = [];
        foreach (is_array($sel) ? $sel : [] as $p) {
            $p = trim(str_replace('..', '', (string) $p), '/');
            if ($p !== '') { $paths[$p] = true; }
        }
        if (empty($paths)) {
            notFoundText('No files selected.');
        }
        $args = '--literal-pathspecs ' . $args . ' -- ' . implode(' ', array_map('escapeshellarg', array_keys($paths)));
        $downloadName = $repoSlug . '-' . $refSlug . '-selection.zip';
    }

    if (!streamCommandDownload(gitCmd($repo['path'], $args), $downloadName, 'application/zip')) {
        notFoundText('Unable to create ZIP archive for ref "' . $ref . '" (repository may be empty, or the selection no longer exists).');
    }
    exit;
}

// Several repositories in one ZIP: POST repos[] (selected) or GET g=<group> (all repos in a group).
// Each repo's default branch goes into its own folder.
if ($action === 'zipmulti') {
    $keys = [];
    if (isset($_POST['repos']) && is_array($_POST['repos'])) {
        foreach ($_POST['repos'] as $k) {
            $k = normalizeRepoKey((string) $k);
            if ($k !== '' && isset($repos[$k])) { $keys[$k] = true; }
        }
        $zipBase = $groupFilter !== '' ? slugify($groupFilter, 'repos') . '-selected' : 'repositories';
    } elseif ($groupFilter !== '' && isset($groupBuckets[$groupFilter])) {
        foreach ($groupBuckets[$groupFilter] as $r) { $keys[$r['key']] = true; }
        $zipBase = slugify($groupFilter, 'repos');
    }
    if (!function_exists('deflate_init')) {
        notFoundText('The PHP zlib extension is required to build multi-repository ZIP files.');
    }

    $jobs = [];
    $usedFolders = [];
    foreach (array_keys($keys) as $k) {
        $rp = $repos[$k]['path'];
        $defRef = getDefaultRef($rp);
        if ($defRef === '') { continue; } // empty repository
        $folder = slugify(preg_replace('/\.git$/i', '', $repos[$k]['name']), 'repo');
        $base = $folder;
        for ($n = 2; isset($usedFolders[strtolower($folder)]); $n++) { $folder = $base . '-' . $n; }
        $usedFolders[strtolower($folder)] = true;
        $jobs[] = ['path' => $rp, 'ref' => $defRef, 'folder' => $folder];
    }
    if (empty($jobs)) {
        notFoundText('No non-empty repositories selected.');
    }

    prepareDownload();
    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="' . ($zipBase ?? 'repositories') . '.zip"');
    header('X-Content-Type-Options: nosniff');
    $zip = new ZipStreamWriter();
    foreach ($jobs as $job) {
        $cmd = gitCmd($job['path'], 'archive --format=tar --prefix=' . escapeshellarg($job['folder'] . '/') . ' ' . escapeshellarg($job['ref']));
        $fh = popen($cmd, 'r');
        if ($fh !== false) {
            tarStreamToZip($fh, $zip);
            pclose($fh);
        }
    }
    $zip->finish();
    exit;
}

// Serve PDF or image bytes inline when viewing those file types in non-raw mode
if ($repo !== null && $action === 'blob' && $path !== '' && !$rawMode) {
    if (isPdfFile($path)) {
        $pdfBytes = git($repo['path'], 'show ' . escapeshellarg($ref . ':' . $path));
        $safeName = preg_replace('/[^a-zA-Z0-9._-]/', '_', basename($path));
        header('Content-Type: application/pdf');
        header('Content-Disposition: inline; filename="' . $safeName . '"');
        header('Content-Length: ' . strlen($pdfBytes));
        header('X-Content-Type-Options: nosniff');
        echo $pdfBytes;
        exit;
    }

}

// Serve a file as plain text (a=plain) or as a download (a=download)
if ($repo !== null && ($action === 'plain' || $action === 'download') && $path !== '') {
    $objType = trim(git($repo['path'], 'cat-file -t ' . escapeshellarg($ref . ':' . $path)));
    if ($objType !== 'blob') {
        header('HTTP/1.1 404 Not Found');
        header('Content-Type: text/plain; charset=utf-8');
        echo 'File not found.';
        exit;
    }
    $fileBytes = git($repo['path'], 'show ' . escapeshellarg($ref . ':' . $path));
    if ($action === 'plain') {
        $sniff = analyzeContent($fileBytes);
        if (!$sniff['binary']) {
            $fileBytes = toUtf8($fileBytes, $sniff['encoding']);
        }
    }
    $baseName  = basename($path);
    $asciiName = preg_replace('/[^a-zA-Z0-9._-]/', '_', $baseName);
    $disposition = $action === 'download' ? 'attachment' : 'inline';
    header($action === 'download' ? 'Content-Type: application/octet-stream' : 'Content-Type: text/plain; charset=utf-8');
    header('Content-Disposition: ' . $disposition . '; filename="' . $asciiName . '"; filename*=UTF-8\'\'' . rawurlencode($baseName));
    header('Content-Length: ' . strlen($fileBytes));
    header('X-Content-Type-Options: nosniff');
    header("Content-Security-Policy: default-src 'none'; sandbox");
    echo $fileBytes;
    exit;
}

// Serve raw image bytes (used by the inline preview and the "Open fullscreen" link)
if ($repo !== null && $action === 'img' && $path !== '') {
    $imgMime = detectImageMime($path);
    if ($imgMime === null) {
        header('HTTP/1.1 415 Unsupported Media Type');
        exit;
    }
    $imgBytes = git($repo['path'], 'show ' . escapeshellarg($ref . ':' . $path));
    if ($imgBytes === '') {
        header('HTTP/1.1 404 Not Found');
        exit;
    }
    $safeName = preg_replace('/[^a-zA-Z0-9._-]/', '_', basename($path));
    header('Content-Type: ' . $imgMime);
    header('Content-Disposition: inline; filename="' . $safeName . '"');
    header('Content-Length: ' . strlen($imgBytes));
    header('X-Content-Type-Options: nosniff');
    // SVG can carry scripts: block them when the file is opened directly in a tab
    header("Content-Security-Policy: default-src 'none'; img-src 'self' data:; style-src 'unsafe-inline'; sandbox");
    header('Cache-Control: private, max-age=300');
    echo $imgBytes;
    exit;
}

// Search parameters: q (query), m (name|content), sc (scope: '' = all, 'g:<group>', 'r:<repo key>'),
// p (folder, repository scope only), ref (repository scope only), cs=1 (case-sensitive), re=1 (regex)
$searchQuery = trim((string) ($_GET['q'] ?? ''));
$searchMode  = ($_GET['m'] ?? '') === 'content' ? 'content' : 'name';
$searchScope = (string) ($_GET['sc'] ?? '');
$searchCase  = ($_GET['cs'] ?? '') === '1';
$searchRegex = ($_GET['re'] ?? '') === '1';

// Defaults for the header search box: search where the user currently is
if ($repo !== null) {
    $searchBoxScope = 'r:' . $repo['key'];
    $searchBoxPath  = $action === 'tree' ? $path : (($action === 'blob' || $action === 'file_commits') && dirname($path) !== '.' ? dirname($path) : '');
    $searchBoxRef   = $ref;
} else {
    $searchBoxScope = $activeGroup !== null ? 'g:' . $activeGroup : '';
    $searchBoxPath  = '';
    $searchBoxRef   = '';
}

$searchResults   = [];   // [['repo' => array, 'ref' => string, 'hits' => array], ...]
$searchError     = '';
$searchTruncated = false; // stopped at SEARCH_MAX_RESULTS
$searchTimedOut  = false; // stopped at SEARCH_TIME_BUDGET
$searchSkipped   = 0;     // repositories not searched because of a limit
$searchTotal     = 0;
$searchPath      = '';
$searchRef       = '';
if ($action === 'search') {
    // Resolve the scope into [repo, ref] targets
    $targets = [];
    if (str_starts_with($searchScope, 'r:') && isset($repos[normalizeRepoKey(substr($searchScope, 2))])) {
        $sRepo = $repos[normalizeRepoKey(substr($searchScope, 2))];
        $searchScope = 'r:' . $sRepo['key'];
        $searchRef = ($ref !== '' && trim(git($sRepo['path'], 'rev-parse --verify -q ' . escapeshellarg($ref . '^{commit}'))) !== '')
            ? $ref : getDefaultRef($sRepo['path']);
        $searchPath = $path;
        if ($searchRef === '') {
            $searchError = 'Repository ' . $sRepo['key'] . ' is empty.';
        } elseif ($searchPath !== '' && trim(git($sRepo['path'], 'cat-file -t ' . escapeshellarg($searchRef . ':' . $searchPath))) !== 'tree') {
            $searchError = 'Folder "' . $searchPath . '" does not exist on ' . $searchRef . ' in ' . $sRepo['key'] . '.';
        } else {
            $targets[] = [$sRepo, $searchRef];
        }
    } else {
        if (str_starts_with($searchScope, 'g:') && isset($groupBuckets[substr($searchScope, 2)])) {
            $scopeRepos = $groupBuckets[substr($searchScope, 2)];
        } else {
            $searchScope = '';
            $scopeRepos = $repos;
        }
        foreach ($scopeRepos as $sRepo) {
            $defRef = getDefaultRef($sRepo['path']);
            if ($defRef !== '') {
                $targets[] = [$sRepo, $defRef];
            }
        }
    }

    $searchPattern = $searchQuery !== '' ? searchPattern($searchQuery, $searchRegex, $searchCase, $searchMode === 'name') : null;
    if ($searchQuery !== '' && $searchPattern === null) {
        $searchError = 'Invalid regular expression.';
    }
    if ($searchQuery !== '' && $searchError === '') {
        @set_time_limit(120);
        $started = microtime(true);
        foreach ($targets as $idx => [$sRepo, $sRef]) {
            if ($searchTruncated || microtime(true) - $started > SEARCH_TIME_BUDGET) {
                $searchTimedOut = !$searchTruncated;
                $searchSkipped = count($targets) - $idx;
                break;
            }
            $res = searchRepo($sRepo['path'], $sRef, $searchPath, $searchMode, $searchQuery, $searchPattern, $searchRegex, $searchCase, SEARCH_MAX_RESULTS - $searchTotal);
            $searchTotal += $res['count'];
            $searchTruncated = $res['truncated'];
            if (!empty($res['hits'])) {
                $searchResults[] = ['repo' => $sRepo, 'ref' => $sRef, 'hits' => $res['hits']];
            }
        }
    }
}

$cloneUrl = '';
if ($repo) {
    $userPrefix = $sshUser;
    $cloneUrl = 'ssh://' . $userPrefix . ':' . $repo['path'];
}
// Shown on screen with $sshUser and $reposDir replaced by "...", e.g. "ssh://.../group/repo.git".
// The copy button still copies the full $cloneUrl.
$cloneUrlDisplay = $cloneUrl;
if ($repo) {
    $base = rtrim($reposDir, '/');
    if (str_starts_with($repo['path'], $base . '/')) {
        $cloneUrlDisplay = 'ssh://...' . substr($repo['path'], strlen($base));
    }
}

// Helper: Titled block of shell commands with a copy button
function renderCommands(string $title, string $commands): string {
    return '<div class="cmd-block"><div class="cmd-head"><h3>' . h($title) . '</h3>'
        . '<button type="button" class="copy-btn" data-copy="' . h($commands . "\n") . '">Copy</button></div>'
        . '<pre class="code">' . h($commands) . '</pre></div>';
}

// Helper: Quote a word for the shell only when it needs it
function shellWord(string $s): string {
    return preg_match('~^[a-zA-Z0-9@%+=:,./_-]+$~', $s) ? $s : "'" . str_replace("'", "'\\''", $s) . "'";
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<?php if ($faviconFile !== '' && is_file(__DIR__ . '/' . $faviconFile)): ?>
<?php
  $favType = match (strtolower(pathinfo($faviconFile, PATHINFO_EXTENSION))) {
      'svg' => 'image/svg+xml',
      'ico' => 'image/x-icon',
      'gif' => 'image/gif',
      'jpg', 'jpeg' => 'image/jpeg',
      default => 'image/png',
  };
  $favVersion = (string) @filemtime(__DIR__ . '/' . $faviconFile);
?>
<link rel="icon" type="<?= h($favType) ?>" href="<?= h($faviconFile . '?v=' . $favVersion) ?>">
<?php endif; ?>
<title><?= h($action === 'search' ? ($searchQuery !== '' ? $searchQuery . ' – ' : '') . 'Search – ' . $pageTitle : ($repo ? $repo['key'] . ' – ' . $pageTitle : ($activeGroup !== null ? $activeGroup . ' – ' . $pageTitle : $pageTitle))) ?></title>
<style>
  :root {
    --bg: #f8fafc; --fg: #0f172a; --muted: #475569; --border: #cbd5e1;
    --subtle: #eef2ff; --card: #ffffff; --link: #4f46e5; --accent: #0d9488;
    --add-bg: #dcfce7; --add-fg: #15803d;
    --del-bg: #ffe4e6; --del-fg: #be123c; --hunk-bg: #e0f2fe; --hunk-fg: #0369a1;
    --add-num: #bbf7d0; --del-num: #fecdd3; --add-word: #86efac; --del-word: #fda4af; --empty-bg: #f1f5f9;
    --tok-kw: #db2777; --tok-type: #0284c7; --tok-str: #059669;
    --tok-num: #d97706; --tok-cmt: #64748b; --tok-var: #ea580c; --tok-prep: #7c3aed;
  }
  @media (prefers-color-scheme: dark) {
    :root {
      --bg: #090d16; --fg: #f1f5f9; --muted: #94a3b8; --border: #283548;
      --subtle: #131c2e; --card: #0f172a; --link: #818cf8; --accent: #2dd4bf;
      --add-bg: #052e16; --add-fg: #4ade80;
      --del-bg: #4c0519; --del-fg: #fb7185; --hunk-bg: #082f49; --hunk-fg: #38bdf8;
      --add-num: #14532d; --del-num: #881337; --add-word: #166534; --del-word: #9f1239; --empty-bg: #0b1120;
      --tok-kw: #f472b6; --tok-type: #38bdf8; --tok-str: #34d399;
      --tok-num: #fbbf24; --tok-cmt: #94a3b8; --tok-var: #fb923c; --tok-prep: #a78bfa;
    }
  }
  * { box-sizing: border-box; }
  body { font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; background: var(--bg); color: var(--fg); margin: 0; padding: 0; line-height: 1.5; }
  a { color: var(--link); text-decoration: none; }
  a:hover { text-decoration: underline; }
  :root { --header-h: 104px; }
  html { scroll-padding-top: var(--header-h); }
  header.site-header { position: sticky; top: 0; z-index: 100; background: linear-gradient(90deg, var(--subtle), var(--card)); border-bottom: 2px solid var(--link); padding: 10px 24px 8px 24px; display: flex; flex-direction: column; gap: 6px; }
  .header-row { display: flex; align-items: center; justify-content: space-between; gap: 12px; min-width: 0; }
  .header-row-ref { min-height: 30px; }
  header h1 { margin: 0; font-size: 1.15rem; font-weight: 700; display: flex; align-items: center; gap: 6px; min-width: 0; white-space: nowrap; overflow: hidden; }
  header h1 .h1-path { overflow: hidden; text-overflow: ellipsis; min-width: 0; }
  .header-row-ref .clone-box { max-width: 100%; min-width: 0; }
  .header-row-ref #clone-url { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; min-width: 0; }
  .header-ref-empty { font-size: 0.83rem; color: var(--muted); font-style: italic; }
  .site-logo { display: inline-flex; margin-right: 4px; }
  .site-logo img { height: 32px !important; min-height: 32px; max-height: 32px; width: auto; display: block; flex-shrink: 0; }
  .site-footer { max-width: 1120px; margin: 0 auto 24px auto; padding: 0 20px; font-size: 0.75rem; color: var(--muted); }
  .site-footer a { color: var(--muted); text-decoration: underline; }
  .header-actions { display: flex; align-items: center; gap: 10px; flex-shrink: 0; }
  .logout-link { font-size: 0.85rem; color: var(--muted); padding: 5px 10px; border: 1px solid var(--border); border-radius: 6px; background: var(--card); }
  .logout-link:hover { color: var(--fg); text-decoration: none; background: var(--subtle); }
  .container { max-width: 1120px; margin: 24px auto; padding: 0 20px; }
  .notice { padding: 10px 14px; border-radius: 6px; margin-bottom: 16px; font-size: 0.9rem; border: 1px solid var(--add-fg); background: var(--add-bg); color: var(--add-fg); }
  .notice.error { border-color: var(--del-fg); background: var(--del-bg); color: var(--del-fg); }
  .create-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(300px, 1fr)); gap: 16px; margin-bottom: 20px; }
  .create-card { background: var(--card); border: 1px solid var(--border); border-top: 3px solid var(--accent); border-radius: 8px; padding: 14px; }
  .create-card h2 { margin: 0 0 10px 0; font-size: 0.95rem; font-weight: 600; color: var(--link); }
  .create-row { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
  .input-field { flex: 1; min-width: 150px; background: var(--bg); color: var(--fg); border: 1px solid var(--border); border-radius: 6px; padding: 6px 9px; font-size: 0.88rem; font-family: inherit; }
  .btn-primary { background: var(--link); color: #ffffff; border: 1px solid var(--link); border-radius: 6px; padding: 6px 12px; font-size: 0.85rem; font-weight: 500; font-family: inherit; cursor: pointer; white-space: nowrap; }
  .btn-primary:hover { opacity: 0.92; }
  .btn-zip { display: inline-flex; align-items: center; gap: 5px; background: var(--accent); color: #ffffff; border: 1px solid var(--accent); border-radius: 6px; padding: 5px 11px; font-size: 0.84rem; font-weight: 600; }
  .btn-zip:hover { opacity: 0.92; text-decoration: none; }
  .nav-tabs { display: flex; gap: 16px; margin-bottom: 16px; border-bottom: 1px solid var(--border); padding-bottom: 8px; align-items: center; flex-wrap: wrap; }
  .nav-tabs a.active { font-weight: 600; border-bottom: 2px solid var(--link); padding-bottom: 6px; }
  .nav-spacer { margin-left: auto; }
  select { background: var(--card); color: var(--fg); border: 1px solid var(--border); border-radius: 6px; padding: 6px 9px; font-size: 0.88rem; }
  table { width: 100%; border-collapse: collapse; background: var(--card); border: 1px solid var(--border); border-radius: 8px; overflow: hidden; margin-bottom: 18px; }
  th, td { text-align: left; padding: 9px 14px; border-bottom: 1px solid var(--border); font-size: 0.92rem; }
  th { background: var(--subtle); font-weight: 600; color: var(--muted); }
  tr:last-child td { border-bottom: none; }
  tr:hover td { background: var(--subtle); }
  .entry-cell { display: inline-flex; align-items: center; gap: 8px; }
  .file-icon { width: 16px; height: 16px; flex-shrink: 0; vertical-align: middle; }
  .muted { color: var(--muted); font-size: 0.85rem; }
  .mono { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: 0.86rem; }
  .desc-input { width: 100%; min-width: 220px; background: var(--bg); color: var(--fg); border: 1px solid var(--border); border-radius: 6px; padding: 5px 8px; font-size: 0.88rem; font-family: inherit; }
  .btn-save { background: var(--subtle); color: var(--fg); border: 1px solid var(--border); border-radius: 6px; padding: 5px 10px; font-size: 0.82rem; font-family: inherit; cursor: pointer; white-space: nowrap; }
  .btn-save:hover { background: var(--border); }
  .desc-form { display: flex; gap: 6px; align-items: center; }
  .box { background: var(--card); border: 1px solid var(--border); border-radius: 8px; margin-bottom: 20px; overflow: hidden; }
  .box-header { background: var(--subtle); padding: 10px 14px; border-bottom: 1px solid var(--border); font-weight: 600; font-size: 0.9rem; display: flex; justify-content: space-between; align-items: center; gap: 12px; }
  .image-preview { padding: 20px; text-align: center; background: var(--bg); }
  .image-preview img { max-width: 100%; max-height: 75vh; height: auto; border: 1px solid var(--border); border-radius: 4px; cursor: zoom-in;
    background: repeating-conic-gradient(rgba(128,128,128,.18) 0% 25%, transparent 0% 50%) 50% / 16px 16px; }
  pre.code { margin: 0; padding: 14px; overflow-x: auto; font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: 0.85rem; line-height: 1.45; }
  .line-num { display: inline-block; width: 3.2em; color: var(--muted); user-select: none; text-align: right; padding-right: 1em; }
  .tok-kw { color: var(--tok-kw); font-weight: 500; }
  .tok-type { color: var(--tok-type); }
  .tok-str { color: var(--tok-str); }
  .tok-num { color: var(--tok-num); }
  .tok-cmt { color: var(--tok-cmt); font-style: italic; }
  .tok-var { color: var(--tok-var); }
  .tok-prep { color: var(--tok-prep); }
  .diff-line { display: block; padding: 0 8px; white-space: pre; }
  .diff-add { background: var(--add-bg); color: var(--add-fg); }
  .diff-del { background: var(--del-bg); color: var(--del-fg); }
  .diff-hunk { background: var(--hunk-bg); color: var(--hunk-fg); }
  .breadcrumb { margin-bottom: 12px; font-size: 0.92rem; display: flex; align-items: center; gap: 6px; flex-wrap: wrap; }
  .clone-box { background: var(--card); border: 1px solid var(--border); padding: 4px 6px 4px 10px; border-radius: 6px; font-size: 0.83rem; display: inline-flex; align-items: center; gap: 8px; }
  .copy-btn { background: var(--subtle); color: var(--fg); border: 1px solid var(--border); border-radius: 4px; padding: 3px 8px; font-size: 0.78rem; font-family: inherit; cursor: pointer; display: inline-flex; align-items: center; gap: 4px; transition: background 0.15s; }
  .copy-btn:hover { background: var(--border); }
  .copy-btn.copied { color: var(--add-fg); border-color: var(--add-fg); background: var(--add-bg); }
  .markdown-body { padding: 20px 24px; line-height: 1.6; }
  .markdown-body > *:first-child { margin-top: 0; }
  .markdown-body > *:last-child { margin-bottom: 0; }
  .markdown-body h1, .markdown-body h2 { border-bottom: 1px solid var(--border); padding-bottom: 0.3em; }
  .markdown-body h1, .markdown-body h2, .markdown-body h3, .markdown-body h4 { margin-top: 1.3em; margin-bottom: 0.6em; font-weight: 600; }
  .markdown-body code { background: var(--subtle); padding: 0.18em 0.4em; border-radius: 4px; font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: 0.88em; }
  .markdown-body pre { background: var(--subtle); border: 1px solid var(--border); border-radius: 6px; padding: 12px 14px; overflow-x: auto; }
  .markdown-body pre code { background: none; padding: 0; font-size: 0.85rem; }
  .markdown-body blockquote { margin: 0 0 1em 0; padding: 0 1em; color: var(--muted); border-left: 3px solid var(--border); }
  .markdown-body hr { border: 0; border-top: 1px solid var(--border); margin: 1.5em 0; }
  .markdown-body ul, .markdown-body ol { padding-left: 1.6em; }
  .sel-bar { display: flex; flex-wrap: wrap; align-items: center; justify-content: flex-end; gap: 10px; margin: 0 0 10px 0; }
  .sel-bar span { margin-right: auto; }
  .sel-col { width: 34px; text-align: center; padding-left: 10px; padding-right: 4px; }
  .sel-col input { cursor: pointer; }
  .btn-primary:disabled { opacity: 0.45; cursor: default; }
  th[data-sort-type] { padding: 0; }
  .th-sort { all: unset; box-sizing: border-box; display: flex; align-items: center; gap: 4px; width: 100%; padding: 9px 14px; cursor: pointer; font-weight: 600; color: var(--muted); }
  th[style*="text-align:right"] .th-sort { justify-content: flex-end; }
  .th-sort:hover, th[aria-sort] .th-sort { color: var(--fg); }
  .th-sort:focus-visible { outline: 2px solid var(--link); outline-offset: -2px; }
  .th-sort .sort-arrow { font-size: 0.7rem; opacity: 0.35; }
  th[aria-sort] .sort-arrow { opacity: 1; color: var(--link); }
  .line-num:target { color: var(--link); font-weight: 700; background: var(--hunk-bg); }
  .line-num { scroll-margin-top: calc(var(--header-h) + 30vh); }
  .search-btn { display: inline-flex; align-items: center; gap: 6px; }
  .search-btn:hover { text-decoration: none; }
  .search-card { background: var(--card); border: 1px solid var(--border); border-top: 3px solid var(--link); border-radius: 8px; padding: 14px; margin-bottom: 20px; }
  .search-card .create-row + .create-row { margin-top: 10px; }
  .search-card label { font-size: 0.88rem; display: inline-flex; align-items: center; gap: 5px; white-space: nowrap; }
  .search-card .opt-group { display: inline-flex; gap: 14px; align-items: center; margin-right: 18px; }
  .search-card .input-field:disabled { opacity: 0.45; }
  .search-help { margin: 10px 0 0 0; }
  mark { background: #fde047; color: #0f172a; border-radius: 2px; padding: 0 1px; }
  .hit-file { padding: 7px 14px; border-top: 1px solid var(--border); font-size: 0.88rem; }
  .hit-file:first-of-type { border-top: none; }
  .hit-lines { margin: 4px 0 2px 0; font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: 0.82rem; }
  .hit-lines a { display: block; color: var(--fg); white-space: pre-wrap; word-break: break-all; padding: 1px 4px; border-radius: 3px; }
  .hit-lines a:hover { background: var(--subtle); text-decoration: none; }
  .hit-lines .line-num { width: 4.2em; }
  .container.wide { max-width: 1680px; }
  .commit-layout { display: grid; grid-template-columns: minmax(220px, 300px) minmax(0, 1fr); gap: 16px; align-items: start; }
  .commit-files { position: sticky; top: calc(var(--header-h) + 12px); max-height: calc(100vh - var(--header-h) - 24px); display: flex; flex-direction: column; margin-bottom: 0; }
  .commit-files ul { list-style: none; margin: 0; padding: 4px 0; overflow-y: auto; }
  .commit-files li a { display: flex; align-items: center; gap: 8px; padding: 5px 10px; color: var(--fg); border-left: 3px solid transparent; font-size: 0.86rem; }
  .commit-files li a:hover { background: var(--subtle); text-decoration: none; }
  .commit-files li a.active { background: var(--subtle); border-left-color: var(--link); font-weight: 600; }
  .fname { display: flex; flex-direction: column; min-width: 0; flex: 1; }
  .fname > span { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
  .fdir { color: var(--muted); font-size: 0.74rem; font-weight: normal; direction: rtl; text-align: left; }
  .fstat { font-size: 0.76rem; white-space: nowrap; display: flex; gap: 4px; }
  .stat-add { color: var(--add-fg); }
  .stat-del { color: var(--del-fg); }
  .fstatus { flex-shrink: 0; width: 18px; height: 18px; border-radius: 4px; font-size: 0.7rem; font-weight: 700; display: inline-flex; align-items: center; justify-content: center; background: var(--hunk-bg); color: var(--hunk-fg); }
  .fstatus-A { background: var(--add-bg); color: var(--add-fg); }
  .fstatus-D { background: var(--del-bg); color: var(--del-fg); }
  .fstatus-R, .fstatus-C { background: var(--subtle); color: var(--tok-prep); }
  .commit-diff { scroll-margin-top: calc(var(--header-h) + 12px); }
  .diff-empty { padding: 14px; }
  .split-wrap { overflow-x: auto; }
  table.split-diff { table-layout: fixed; border: 0; border-radius: 0; margin: 0; min-width: 640px; font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: 0.8rem; line-height: 1.45; }
  .split-diff col.sd-numcol { width: 4.2em; }
  .split-diff td { padding: 0 8px; border: 0; font-size: inherit; vertical-align: top; }
  .split-diff .sd-num { text-align: right; color: var(--muted); user-select: none; border-right: 1px solid var(--border); }
  .split-diff .sd-code { white-space: pre-wrap; overflow-wrap: anywhere; tab-size: 4; position: relative; padding-left: 18px; }
  .split-diff .sd-code::before { content: attr(data-sign); position: absolute; left: 5px; color: var(--muted); user-select: none; }
  .split-diff td.sd-code:nth-child(2) { border-right: 1px solid var(--border); }
  .split-diff .sd-add.sd-code { background: var(--add-bg); }
  .split-diff .sd-add.sd-num { background: var(--add-num); color: var(--fg); }
  .split-diff .sd-del.sd-code { background: var(--del-bg); }
  .split-diff .sd-del.sd-num { background: var(--del-num); color: var(--fg); }
  .split-diff .sd-add .dw { background: var(--add-word); border-radius: 2px; }
  .split-diff .sd-del .dw { background: var(--del-word); border-radius: 2px; }
  .split-diff .sd-empty { background: var(--empty-bg); }
  .split-diff tr.sd-hunk td { background: var(--hunk-bg); color: var(--hunk-fg); padding: 4px 10px; }
  .box-body { padding: 14px; }
  .box-body > p { margin: 0 0 14px 0; }
  .cmd-block { border: 1px solid var(--border); border-radius: 6px; overflow: hidden; margin-bottom: 14px; }
  .cmd-block:last-child { margin-bottom: 0; }
  .cmd-head { display: flex; justify-content: space-between; align-items: center; gap: 12px; padding: 7px 12px; border-bottom: 1px solid var(--border); }
  .cmd-head h3 { margin: 0; font-size: 0.88rem; font-weight: 600; }
  .cmd-block pre.code { background: var(--bg); padding: 10px 12px; }
  .add-file { margin-bottom: 14px; }
  .add-file label { display: inline-flex; align-items: center; gap: 6px; margin-bottom: 6px; font-weight: 600; cursor: pointer; }
  .add-file select { margin: 0 0 6px 10px; }
  .add-file textarea { display: block; width: 100%; resize: vertical; line-height: 1.45; }
  .home-layout { display: grid; grid-template-columns: minmax(0, 11fr) minmax(0, 9fr); gap: 20px; align-items: start; }
  .home-layout h2 { margin: 0 0 10px 0; font-size: 1rem; font-weight: 600; }
  .push-table td { vertical-align: top; overflow-wrap: anywhere; }
  @media (max-width: 1240px) {
    .home-layout { grid-template-columns: minmax(0, 1fr); }
  }
  @media (max-width: 900px) {
    .commit-layout { grid-template-columns: minmax(0, 1fr); }
    .commit-files { position: static; max-height: 40vh; }
  }
</style>
</head>
<body>

<?php
/*
 * The search and copy icons in the header are from Octicons (https://github.com/primer/octicons):
 *
 * MIT License
 *
 * Copyright (c) 2026 GitHub Inc.
 *
 * Permission is hereby granted, free of charge, to any person obtaining a copy
 * of this software and associated documentation files (the "Software"), to deal
 * in the Software without restriction, including without limitation the rights
 * to use, copy, modify, merge, publish, distribute, sublicense, and/or sell
 * copies of the Software, and to permit persons to whom the Software is
 * furnished to do so, subject to the following conditions:
 *
 * The above copyright notice and this permission notice shall be included in all
 * copies or substantial portions of the Software.
 *
 * THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
 * IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
 * FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE
 * AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
 * LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM,
 * OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN THE
 * SOFTWARE.
 */
?>
<header class="site-header" id="site-header">
  <div class="header-row">
    <h1>
      <?php if ($logoFile !== '' && is_file(__DIR__ . '/' . $logoFile)): ?>
        <a href="?" class="site-logo"><img src="<?= h($logoFile) ?>" height="32" alt="Git" title="Git Logo by Jason Long, CC BY 3.0"></a>
      <?php endif; ?>
      <span class="h1-path">
      <a href="?"><?= h($pageTitle) ?></a>
      <?php if ($repo): ?>
        <?php if ($repo['group'] !== 'Ungrouped'): ?>
          / <a href="<?= h(url(['g' => $repo['group']])) ?>"><?= h($repo['group']) ?></a>
        <?php endif; ?>
        / <a href="<?= h(url(['r' => $repo['key']])) ?>"><?= h($repo['name']) ?></a>
      <?php elseif ($activeGroup !== null): ?>
        / <a href="<?= h(url(['g' => $activeGroup])) ?>"><?= h($activeGroup) ?></a>
      <?php elseif ($action === 'search'): ?>
        / Search
      <?php endif; ?>
      </span>
    </h1>
    <div class="header-actions">
      <?php if ($action !== 'search'): ?>
        <a class="btn-primary search-btn" href="<?= h(url(['a' => 'search', 'sc' => $searchBoxScope, 'p' => $searchBoxPath, 'ref' => $searchBoxRef])) ?>" title="Search file names or contents">
          <svg width="14" height="14" viewBox="0 0 16 16" fill="currentColor" aria-hidden="true"><path d="M10.68 11.74a6 6 0 1 1 1.06-1.06l3.04 3.04a.75.75 0 1 1-1.06 1.06ZM11.5 7a4.5 4.5 0 1 0-9 0 4.5 4.5 0 0 0 9 0Z"></path></svg>
          Search
        </a>
      <?php endif; ?>
      <a class="logout-link" href="?logout=1">Log out</a>
    </div>
  </div>
  <div class="header-row header-row-ref">
    <?php if ($repo): ?>
      <div class="clone-box mono">
        <span id="clone-url" data-url="<?= h($cloneUrl) ?>"><?= h($cloneUrlDisplay) ?></span>
        <button type="button" class="copy-btn" id="copy-btn" onclick="copyCloneUrl()" title="Copy SSH URL">
          <svg width="13" height="13" viewBox="0 0 16 16" fill="currentColor" aria-hidden="true"><path d="M0 6.75C0 5.784.784 5 1.75 5h1.5a.75.75 0 0 1 0 1.5h-1.5a.25.25 0 0 0-.25.25v7.5c0 .138.112.25.25.25h7.5a.25.25 0 0 0 .25-.25v-1.5a.75.75 0 0 1 1.5 0v1.5A1.75 1.75 0 0 1 9.25 16h-7.5A1.75 1.75 0 0 1 0 14.25Z"></path><path d="M5 1.75C5 .784 5.784 0 6.75 0h7.5C15.216 0 16 .784 16 1.75v7.5A1.75 1.75 0 0 1 14.25 11h-7.5A1.75 1.75 0 0 1 5 9.25Zm1.75-.25a.25.25 0 0 0-.25.25v7.5c0 .138.112.25.25.25h7.5a.25.25 0 0 0 .25-.25v-7.5a.25.25 0 0 0-.25-.25Z"></path></svg>
          <span id="copy-label">Copy</span>
        </button>
      </div>
    <?php else: ?>
      <span class="header-ref-empty">No repository selected</span>
    <?php endif; ?>
  </div>
</header>

<?php $isHome = $action !== 'search' && !$repo && $activeGroup === null; ?>
<div class="container<?= $action === 'commit' || $isHome ? ' wide' : '' ?>">

<?php if ($flashMessage !== ''): ?>
  <div class="notice<?= $flashError ? ' error' : '' ?>"><?= h($flashMessage) ?></div>
<?php endif; ?>

<?php if ($action === 'search'): ?>
  <form method="get" class="search-card" role="search">
    <input type="hidden" name="a" value="search">
    <?php if ($searchRef !== '' && str_starts_with($searchScope, 'r:')): ?><input type="hidden" name="ref" value="<?= h($searchRef) ?>" data-ref-for="<?= h($searchScope) ?>"><?php endif; ?>
    <div class="create-row">
      <input type="search" name="q" class="input-field" value="<?= h($searchQuery) ?>" placeholder="Search for…" autofocus required>
      <button type="submit" class="btn-primary">Search</button>
    </div>
    <div class="create-row">
      <select name="sc" id="search-scope" aria-label="Where to search">
        <option value="">All repositories</option>
        <optgroup label="Group">
          <?php foreach ($groupBuckets as $gName => $gRepos): ?>
            <?php if (!empty($gRepos)): ?>
              <option value="<?= h('g:' . $gName) ?>" <?= $searchScope === 'g:' . $gName ? 'selected' : '' ?>><?= h($gName) ?>/ (<?= count($gRepos) ?>)</option>
            <?php endif; ?>
          <?php endforeach; ?>
        </optgroup>
        <optgroup label="Repository">
          <?php foreach ($repos as $r): ?>
            <option value="<?= h('r:' . $r['key']) ?>" <?= $searchScope === 'r:' . $r['key'] ? 'selected' : '' ?>><?= h($r['key']) ?></option>
          <?php endforeach; ?>
        </optgroup>
      </select>
      <input type="text" name="p" id="search-path" class="input-field mono" value="<?= h($searchPath) ?>" placeholder="Folder in repository (optional), e.g. src/lib" title="Only for a single repository: search this folder and everything below it">
    </div>
    <div class="create-row">
      <span class="opt-group">
        <label><input type="radio" name="m" value="name" <?= $searchMode === 'name' ? 'checked' : '' ?>> File names</label>
        <label><input type="radio" name="m" value="content" <?= $searchMode === 'content' ? 'checked' : '' ?>> File contents</label>
      </span>
      <span class="opt-group">
        <label><input type="checkbox" name="cs" value="1" <?= $searchCase ? 'checked' : '' ?>> Case-sensitive</label>
        <label><input type="checkbox" name="re" value="1" <?= $searchRegex ? 'checked' : '' ?>> Regular expression</label>
      </span>
    </div>
    <p class="muted search-help">
      Searches the files on each repository's default branch<?= $searchRef !== '' ? ' (here: <span class="mono">' . h($searchRef) . '</span>)' : '' ?>, not the history.
      File names: a part of the name, or a pattern with <span class="mono">*</span> and <span class="mono">?</span> such as <span class="mono">*.php</span>; include a <span class="mono">/</span> to match the folder path too.
      File contents: text files only.
    </p>
  </form>

  <?php if ($searchError !== ''): ?>
    <div class="notice error"><?= h($searchError) ?></div>
  <?php elseif ($searchQuery !== ''): ?>
    <?php
      $unit = $searchMode === 'name' ? ($searchTotal === 1 ? 'match' : 'matches') : ($searchTotal === 1 ? 'matching line' : 'matching lines');
      $fileCount = 0;
      foreach ($searchResults as $sr) { $fileCount += count($sr['hits']); }
    ?>
    <p class="muted">
      <?= $searchTotal ?> <?= $unit ?><?php if ($searchMode === 'content'): ?> in <?= $fileCount ?> file<?= $fileCount === 1 ? '' : 's' ?><?php endif; ?>
      in <?= count($searchResults) ?> repositor<?= count($searchResults) === 1 ? 'y' : 'ies' ?>.
    </p>
    <?php if ($searchTruncated): ?>
      <div class="notice error">Showing the first <?= SEARCH_MAX_RESULTS ?> results only<?= $searchSkipped > 0 ? '; ' . $searchSkipped . ' more repositor' . ($searchSkipped === 1 ? 'y was' : 'ies were') . ' not searched' : '' ?>. Narrow the search to see the rest.</div>
    <?php elseif ($searchTimedOut): ?>
      <div class="notice error">The search took too long and stopped; <?= $searchSkipped ?> repositor<?= $searchSkipped === 1 ? 'y was' : 'ies were' ?> not searched. Narrow the scope to a group or a repository.</div>
    <?php endif; ?>

    <?php foreach ($searchResults as $sr): ?>
      <?php $rk = $sr['repo']['key']; ?>
      <div class="box">
        <div class="box-header">
          <span class="entry-cell mono">
            <img src="icons/code.svg" class="file-icon" alt="">
            <a href="<?= h(url(['r' => $rk, 'a' => 'tree', 'ref' => $sr['ref'], 'p' => $searchPath])) ?>"><?= h($rk) ?><?= $searchPath !== '' ? ' / ' . h($searchPath) : '' ?></a>
          </span>
          <span class="muted mono" style="font-weight:normal;"><?= h($sr['ref']) ?></span>
        </div>
        <?php if ($searchMode === 'name'): ?>
          <table style="margin:0; border:0; border-radius:0;">
            <tbody>
              <?php foreach ($sr['hits'] as $hit): ?>
                <?php
                  $hitPath = $hit['path'];
                  $hitName = basename($hitPath);
                  $hitDir  = dirname($hitPath) === '.' ? '' : dirname($hitPath);
                  $meta    = classifyEntry($hit['type'], $hitName);
                  $hitPattern = str_contains($searchQuery, '/') ? null : $searchPattern;
                ?>
                <tr>
                  <td class="mono">
                    <?php if ($hit['type'] === 'commit'): ?>
                      <span class="entry-cell"><img src="<?= h($meta['icon']) ?>" class="file-icon" alt=""><span><?= $hitDir !== '' ? '<span class="muted">' . h(asUtf8($hitDir)) . '/</span>' : '' ?><?= highlightMatches(asUtf8($hitName), $hitPattern) ?></span></span>
                    <?php else: ?>
                      <a class="entry-cell" href="<?= h(url(['r' => $rk, 'a' => $hit['type'] === 'tree' ? 'tree' : 'blob', 'ref' => $sr['ref'], 'p' => $hitPath])) ?>"<?= $hit['type'] === 'blob' && isPdfFile($hitName) ? ' target="_blank" rel="noopener noreferrer"' : '' ?>>
                        <img src="<?= h($meta['icon']) ?>" class="file-icon" alt="">
                        <span><?= $hitDir !== '' ? '<span class="muted">' . h(asUtf8($hitDir)) . '/</span>' : '' ?><?= highlightMatches(asUtf8($hitName), $hitPattern) ?><?= $hit['type'] === 'tree' ? '/' : '' ?></span>
                      </a>
                    <?php endif; ?>
                  </td>
                  <td class="muted" style="width:170px;"><?= h($meta['label']) ?></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        <?php else: ?>
          <?php foreach ($sr['hits'] as $hit): ?>
            <?php
              $hitPath = $hit['path'];
              $meta = classifyEntry('blob', basename($hitPath));
              $blobParams = ['r' => $rk, 'a' => 'blob', 'ref' => $sr['ref'], 'p' => $hitPath, 'raw' => preg_match('/\.(md|markdown)$/i', $hitPath) ? '1' : ''];
            ?>
            <div class="hit-file">
              <a class="entry-cell mono" href="<?= h(url($blobParams)) ?>"><img src="<?= h($meta['icon']) ?>" class="file-icon" alt=""><span><?= h(asUtf8($hitPath)) ?></span></a>
              <div class="hit-lines">
                <?php foreach ($hit['lines'] as [$lineNo, $text]): ?>
                  <a href="<?= h(url($blobParams) . '#L' . $lineNo) ?>"><span class="line-num"><?= $lineNo ?></span><?= highlightMatches($text, $searchPattern) ?></a>
                <?php endforeach; ?>
                <?php if ($hit['more'] > 0): ?>
                  <span class="muted" style="padding-left:4.6em;">… <?= $hit['more'] ?> more matching line<?= $hit['more'] === 1 ? '' : 's' ?> in this file</span>
                <?php endif; ?>
              </div>
            </div>
          <?php endforeach; ?>
        <?php endif; ?>
      </div>
    <?php endforeach; ?>
  <?php endif; ?>

<?php elseif ($isHome): ?>
  <div class="create-grid">
    <form method="post" class="create-card">
      <input type="hidden" name="csrf_token" value="<?= h((string) $_SESSION['csrf_token']) ?>">
      <input type="hidden" name="action" value="create_group">
      <h2>Create Group</h2>
      <div class="create-row">
        <input type="text" name="group_name" class="input-field mono" placeholder="e.g. web, tools, asm" required>
        <button type="submit" class="btn-primary">Create Group</button>
      </div>
    </form>

    <form method="post" class="create-card">
      <input type="hidden" name="csrf_token" value="<?= h((string) $_SESSION['csrf_token']) ?>">
      <input type="hidden" name="action" value="create_repo">
      <h2>Create Bare Repository</h2>
      <div class="create-row" style="margin-bottom:8px;">
        <select name="target_group">
          <option value="">Top-level (Ungrouped)</option>
          <?php foreach ($topGroups as $g): ?>
            <option value="<?= h($g) ?>"><?= h($g) ?>/</option>
          <?php endforeach; ?>
        </select>
        <input type="text" name="repo_name" class="input-field mono" placeholder="e.g. my-project (.git added)" required>
      </div>
      <div class="create-row">
        <input type="text" name="description" class="input-field" placeholder="Optional description...">
        <button type="submit" class="btn-primary">Init Bare Repo</button>
      </div>
    </form>
  </div>

  <div class="home-layout">
  <section>
  <h2>Repository Groups</h2>
  <table data-sortable="groups">
    <thead>
      <tr><th data-sort-type="text">Group</th><th style="width:125px;" data-sort-type="num">Repositories</th><th style="width:190px;" data-sort-type="date">Last Activity</th><th style="width:75px;">ZIP</th><th style="width:240px;">Rename</th></tr>
    </thead>
    <tbody>
      <?php foreach ($groupBuckets as $gName => $gRepos): ?>
        <?php
          $latest = '—';
          foreach ($gRepos as $gr) {
              if ($gr['updated'] !== 'Empty' && ($latest === '—' || strcmp($gr['updated'], $latest) > 0)) {
                  $latest = $gr['updated'];
              }
          }
        ?>
        <tr>
          <td class="mono" data-sort="<?= h($gName) ?>">
            <span class="entry-cell">
              <img src="icons/folder.svg" class="file-icon" alt="">
              <strong><a href="<?= h(url(['g' => $gName])) ?>"><?= h($gName) ?></a></strong>
            </span>
          </td>
          <td class="muted mono" data-sort="<?= count($gRepos) ?>"><?= count($gRepos) ?></td>
          <td class="muted mono" data-sort="<?= $latest === '—' ? '' : h($latest) ?>"><?= h($latest) ?></td>
          <td><?php if ($latest !== '—'): ?><a href="<?= h(url(['a' => 'zipmulti', 'g' => $gName])) ?>" title="Download all repositories in this group">ZIP ⤓</a><?php else: ?><span class="muted">—</span><?php endif; ?></td>
          <td>
            <?php if ($gName !== 'Ungrouped' && in_array($gName, $topGroups, true)): ?>
              <form method="post" class="desc-form" onsubmit="return confirmRename(this);">
                <input type="hidden" name="csrf_token" value="<?= h((string) $_SESSION['csrf_token']) ?>">
                <input type="hidden" name="action" value="rename_group">
                <input type="hidden" name="old_group" value="<?= h($gName) ?>">
                <input type="text" name="new_group" class="desc-input mono" value="<?= h($gName) ?>" required pattern="[A-Za-z0-9._\-]+" style="min-width:120px;">
                <button type="submit" class="btn-save">Rename</button>
              </form>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
  </section>

  <section>
  <h2>Recent Pushes</h2>
  <table class="push-table">
    <thead>
      <tr><th style="width:118px;">Pushed</th><th>Repository</th><th>Latest Commit</th></tr>
    </thead>
    <tbody>
      <?php $recentPushes = getRecentPushes($repos, $recentPushCount); ?>
      <?php if (empty($recentPushes)): ?>
        <tr><td colspan="3" class="muted">Nothing has been pushed yet.</td></tr>
      <?php endif; ?>
      <?php foreach ($recentPushes as $push): ?>
        <?php $pushRepo = $push['repo']['key']; ?>
        <tr>
          <td class="muted mono"><?= h(date('Y-m-d H:i:s', $push['time'])) ?></td>
          <td>
            <strong><a href="<?= h(url(['r' => $pushRepo])) ?>"><?= h($pushRepo) ?></a></strong><br>
            <a class="muted mono" href="<?= h(url(['r' => $pushRepo, 'a' => 'commits', 'ref' => $push['branch']])) ?>" title="Commits on this branch"><?= h($push['branch']) ?></a>
          </td>
          <td>
            <a href="<?= h(url(['r' => $pushRepo, 'a' => 'commit', 'ref' => $push['branch'], 'h' => $push['hash']])) ?>"><?= h($push['subject'] !== '' ? $push['subject'] : substr($push['hash'], 0, 7)) ?></a><br>
            <span class="muted"><?= h($push['author']) ?></span>
          </td>
        </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
  </section>
  </div>

<?php elseif (!$repo && $activeGroup !== null): ?>
  <?php $gRepos = $groupBuckets[$activeGroup] ?? []; ?>
  <div class="breadcrumb mono">
    <a href="?">All Groups</a> / <strong><?= h($activeGroup) ?></strong>
  </div>

  <form method="post" class="create-card" style="margin-bottom:18px;">
    <input type="hidden" name="csrf_token" value="<?= h((string) $_SESSION['csrf_token']) ?>">
    <input type="hidden" name="action" value="create_repo">
    <input type="hidden" name="target_group" value="<?= h($activeGroup === 'Ungrouped' ? '' : $activeGroup) ?>">
    <h2>Create Bare Repository in <?= h($activeGroup) ?></h2>
    <div class="create-row">
      <input type="text" name="repo_name" class="input-field mono" placeholder="e.g. my-project (.git added)" required>
      <input type="text" name="description" class="input-field" placeholder="Optional description...">
      <button type="submit" class="btn-primary">Init Bare Repo</button>
    </div>
  </form>

  <?php if (!empty($gRepos)): ?>
    <form id="repoForm" method="post" action="<?= h(url(['a' => 'zipmulti', 'g' => $activeGroup])) ?>" class="sel-bar">
      <input type="hidden" name="csrf_token" value="<?= h((string) $_SESSION['csrf_token']) ?>">
      <span class="muted" data-sel-count="repoForm">Select repositories to download them together as one ZIP.</span>
      <button type="submit" class="btn-primary" data-sel-btn="repoForm" disabled>Download selected as ZIP</button>
      <a class="btn-zip" href="<?= h(url(['a' => 'zipmulti', 'g' => $activeGroup])) ?>">Download all (<?= count($gRepos) ?>) as ZIP</a>
    </form>
  <?php endif; ?>
  <table data-sortable="repos">
    <thead>
      <tr><th class="sel-col"><input type="checkbox" data-select-all="repoForm" title="Select all"></th><th data-sort-type="text">Repository</th><th data-sort-type="text">Description</th><th style="width:190px;" data-sort-type="date">Last Activity</th><th style="width:70px;">ZIP</th><th style="width:240px;">Rename</th></tr>
    </thead>
    <tbody>
      <?php if (empty($gRepos)): ?>
        <tr data-fixed="top"><td colspan="6" class="muted">No repositories in this group yet.</td></tr>
      <?php else: ?>
        <?php foreach ($gRepos as $r): ?>
          <tr>
            <td class="sel-col"><?php if ($r['updated'] !== 'Empty'): ?><input type="checkbox" form="repoForm" name="repos[]" value="<?= h($r['key']) ?>" aria-label="Select <?= h($r['name']) ?>"><?php endif; ?></td>
            <td data-sort="<?= h($r['name']) ?>">
              <span class="entry-cell">
                <img src="icons/code.svg" class="file-icon" alt="">
                <strong><a href="<?= h(url(['r' => $r['key']])) ?>"><?= h($r['name']) ?></a></strong>
              </span>
            </td>
            <td data-sort="<?= h($r['description']) ?>">
              <form method="post" class="desc-form">
                <input type="hidden" name="csrf_token" value="<?= h((string) $_SESSION['csrf_token']) ?>">
                <input type="hidden" name="action" value="update_description">
                <input type="hidden" name="repo" value="<?= h($r['key']) ?>">
                <input type="text" name="description" class="desc-input" value="<?= h($r['description']) ?>" placeholder="Add repository description...">
                <button type="submit" class="btn-save">Save</button>
              </form>
            </td>
            <td class="muted mono" data-sort="<?= $r['updated'] === 'Empty' ? '' : h($r['updated']) ?>"><?= h($r['updated']) ?></td>
            <td><?php if ($r['updated'] !== 'Empty'): ?><a href="<?= h(url(['r' => $r['key'], 'a' => 'zip'])) ?>" title="Download default branch as ZIP">ZIP ⤓</a><?php else: ?><span class="muted">—</span><?php endif; ?></td>
            <td>
              <form method="post" class="desc-form" onsubmit="return confirmRepoRename(this);">
                <input type="hidden" name="csrf_token" value="<?= h((string) $_SESSION['csrf_token']) ?>">
                <input type="hidden" name="action" value="rename_repo">
                <input type="hidden" name="repo" value="<?= h($r['key']) ?>">
                <input type="text" name="new_name" class="desc-input mono" value="<?= h($r['name']) ?>" aria-label="New name for <?= h($r['name']) ?>" required pattern="[A-Za-z0-9._\-]+" style="min-width:120px;">
                <button type="submit" class="btn-save">Rename</button>
              </form>
            </td>
          </tr>
        <?php endforeach; ?>
      <?php endif; ?>
    </tbody>
  </table>

<?php else: ?>
  <div class="nav-tabs">
    <?php if (!$isEmptyRepo): ?>
    <form method="get" style="margin:0;">
      <input type="hidden" name="r" value="<?= h($repo['key']) ?>">
      <input type="hidden" name="a" value="<?= h($action === 'commit' ? 'commits' : $action) ?>">
      <?php if ($path !== ''): ?><input type="hidden" name="p" value="<?= h($path) ?>"><?php endif; ?>
      <select name="ref" onchange="this.form.submit()">
        <?php if (!empty($branches)): ?>
          <optgroup label="Branches">
            <?php foreach ($branches as $b): ?>
              <option value="<?= h($b) ?>" <?= $b === $ref ? 'selected' : '' ?>><?= h($b) ?></option>
            <?php endforeach; ?>
          </optgroup>
        <?php endif; ?>
        <?php if (!empty($tags)): ?>
          <optgroup label="Tags">
            <?php foreach ($tags as $t): ?>
              <option value="<?= h($t) ?>" <?= $t === $ref ? 'selected' : '' ?>><?= h($t) ?></option>
            <?php endforeach; ?>
          </optgroup>
        <?php endif; ?>
      </select>
    </form>
    <?php endif; ?>

    <a href="<?= h(url(['r' => $repo['key'], 'a' => 'tree', 'ref' => $ref])) ?>" class="<?= ($action === 'tree' || $action === 'blob') ? 'active' : '' ?>">Files</a>
    <?php
      // Commits tab follows the current file/folder context
      $commitsCtx = match ($action) {
          'tree', 'blob', 'file_commits' => $path,
          'commit' => trim(str_replace('..', '', (string) ($_GET['from'] ?? '')), '/'),
          default => '',
      };
      $commitsHref = $commitsCtx !== ''
          ? url(['r' => $repo['key'], 'a' => 'file_commits', 'ref' => $ref, 'p' => $commitsCtx])
          : url(['r' => $repo['key'], 'a' => 'commits', 'ref' => $ref]);
    ?>
    <a href="<?= h($commitsHref) ?>" class="<?= ($action === 'commits' || $action === 'file_commits' || $action === 'commit') ? 'active' : '' ?>">Commits</a>

    <?php if (!$isEmptyRepo): ?>
    <div class="nav-spacer create-row">
      <?php if ($action === 'tree' && $path === '' && !empty($missingFiles)): ?>
        <a class="btn-save" href="<?= h(url(['r' => $repo['key'], 'a' => 'addfiles', 'ref' => $addBranch])) ?>">Add <?= h(implode(' / ', $missingFiles)) ?></a>
      <?php endif; ?>
      <a class="btn-zip" href="<?= h(url(['r' => $repo['key'], 'a' => 'zip', 'ref' => $ref])) ?>">Download ZIP</a>
    </div>
    <?php endif; ?>
  </div>

  <?php if ($action === 'addfiles' || ($action === 'tree' && $isEmptyRepo)): ?>
    <?php
      $plainName = preg_replace('/\.git$/i', '', $repo['name']);
      $licenceTexts = in_array('LICENCE.md', $missingFiles, true) ? getLicenceTexts() : [];
      $posted    = $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'add_files'; // failed attempt: keep what was typed
    ?>
    <?php if ($isEmptyRepo): ?>
      <div class="box">
        <div class="box-header">This repository is empty – get started</div>
        <div class="box-body">
          <p class="muted">Use one of these from a command line, or add the first files directly below.</p>
          <?php
            $b = shellWord($addBranch);
            $u = shellWord($cloneUrl);
            echo renderCommands('Clone this repository', 'git clone ' . $u);
            echo renderCommands('Create a new project', "git clone " . $u . "\ncd " . shellWord($plainName) . "\necho " . shellWord('# ' . $plainName) . " > README.md\ngit add README.md\ngit commit -m \"First commit\"\ngit push -u origin " . $b);
            echo renderCommands('Turn an existing folder into a repository', "cd existing-folder\ngit init\ngit add .\ngit commit -m \"First commit\"\ngit branch -M " . $b . "\ngit remote add origin " . $u . "\ngit push -u origin " . $b);
            echo renderCommands('Push an existing repository', "cd existing-repository\ngit remote add origin " . $u . "\ngit push -u origin --all\ngit push origin --tags");
          ?>
        </div>
      </div>
    <?php endif; ?>

    <?php if ($addBranch === ''): ?>
      <p class="muted">Files can only be added to a branch. Select a branch above.</p>
    <?php elseif (empty($missingFiles)): ?>
      <p class="muted">The branch <?= h($addBranch) ?> already has both a README and a licence file.</p>
    <?php else: ?>
      <form method="post" class="box" action="<?= h(url(['r' => $repo['key'], 'a' => 'addfiles', 'ref' => $isEmptyRepo ? '' : $addBranch])) ?>">
        <input type="hidden" name="csrf_token" value="<?= h((string) $_SESSION['csrf_token']) ?>">
        <input type="hidden" name="action" value="add_files">
        <input type="hidden" name="repo" value="<?= h($repo['key']) ?>">
        <input type="hidden" name="branch" value="<?= h($addBranch) ?>">
        <div class="box-header">Add <?= h(implode(' and/or ', $missingFiles)) ?></div>
        <div class="box-body">
          <?php foreach ($missingFiles as $i => $f): ?>
            <?php
              $checked = $posted ? in_array($f, (array) ($_POST['add'] ?? []), true) : $i === 0;
              $text = $posted
                  ? (string) (((array) ($_POST['content'] ?? []))[$f] ?? '')
                  : ($f === 'README.md' ? '# ' . $plainName . "\n" . ($repo['description'] !== '' ? "\n" . $repo['description'] . "\n" : '') : '');
            ?>
            <div class="add-file">
              <label><input type="checkbox" name="add[]" value="<?= h($f) ?>"<?= $checked ? ' checked' : '' ?>> <span class="mono"><?= h($f) ?></span></label>
              <?php if ($f === 'LICENCE.md' && !empty($licenceTexts)): ?>
                <select name="licence" id="licence-select" aria-label="Licence template">
                  <option value="">Blank file</option>
                  <?php foreach (array_keys($licenceTexts) as $l): ?>
                    <option value="<?= h($l) ?>"<?= $posted && ($_POST['licence'] ?? '') === $l ? ' selected' : '' ?>><?= h($l) ?></option>
                  <?php endforeach; ?>
                </select>
                <script type="application/json" id="licence-texts"><?= json_encode($licenceTexts, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?></script>
              <?php endif; ?>
              <textarea name="content[<?= h($f) ?>]" class="input-field mono" rows="8" spellcheck="false" aria-label="Contents of <?= h($f) ?>"<?= $f === 'LICENCE.md' ? ' placeholder="Choose a template above, or paste the licence text here..."' : '' ?>>
<?= h($text) ?></textarea>
            </div>
          <?php endforeach; ?>
          <div class="create-row">
            <input type="text" name="message" class="input-field" placeholder="Commit message (optional)" aria-label="Commit message" value="<?= $posted ? h((string) ($_POST['message'] ?? '')) : '' ?>">
            <button type="submit" class="btn-primary">Commit to <?= h($addBranch) ?></button>
          </div>
          <p class="muted" style="margin:8px 0 0 0;">Committed as <?= h(implode(' <', getCommitIdentity()) . '>') ?>.</p>
        </div>
      </form>
    <?php endif; ?>

  <?php elseif ($action === 'tree'): ?>
    <?php
      $target = $path === '' ? $ref : $ref . ':' . $path;
      $rawTree = trim(git($repo['path'], 'ls-tree -l ' . escapeshellarg($target)));
      $entries = [];
      $treeSizes = getTreeSizes($repo['path'], $target);
      if ($rawTree !== '') {
          foreach (explode("\n", $rawTree) as $line) {
              if (preg_match('/^(\d+)\s+(blob|tree|commit)\s+([a-f0-9]+)\s+(\S+)\t(.+)$/', $line, $m)) {
                  $itemPath = $path === '' ? $m[5] : $path . '/' . $m[5];
                  $meta = classifyEntry($m[2], $m[5]);
                  $entries[] = [
                      'type' => $m[2],
                      'size' => $m[4],
                      'name' => $m[5],
                      'kind' => $meta['label'],
                      'icon' => $meta['icon'],
                      'age'  => getEntryTimestamp($repo['path'], $ref, $itemPath),
                  ];
              }
          }
          usort($entries, static function ($a, $b) {
              if ($a['type'] !== $b['type']) {
                  return $a['type'] === 'tree' ? -1 : 1;
              }
              return strnatcasecmp($a['name'], $b['name']);
          });
      }
    ?>

    <?php if ($path !== ''): ?>
      <div class="breadcrumb mono">
        <a href="<?= h(url(['r' => $repo['key'], 'a' => 'tree', 'ref' => $ref])) ?>"><?= h($repo['key']) ?></a>
        <?php
          $accum = '';
          foreach (explode('/', $path) as $seg) {
              $accum = $accum === '' ? $seg : $accum . '/' . $seg;
              echo ' / <a href="' . h(url(['r' => $repo['key'], 'a' => 'tree', 'ref' => $ref, 'p' => $accum])) . '">' . h($seg) . '</a>';
          }
        ?>
      </div>
    <?php endif; ?>

    <?php if (!empty($entries)): ?>
      <form id="selForm" method="post" action="<?= h(url(['r' => $repo['key'], 'a' => 'zipsel', 'ref' => $ref, 'p' => $path])) ?>" class="sel-bar">
        <input type="hidden" name="csrf_token" value="<?= h((string) $_SESSION['csrf_token']) ?>">
        <span class="muted" data-sel-count="selForm">Select files or folders to download them as a ZIP.</span>
        <button type="submit" class="btn-primary" data-sel-btn="selForm" disabled>Download selected as ZIP</button>
      </form>
    <?php endif; ?>
    <table data-sortable="tree">
      <thead><tr><th class="sel-col"><input type="checkbox" data-select-all="selForm" title="Select all"></th><th data-sort-type="text">Name</th><th style="width:170px;" data-sort-type="text">Type</th><th style="width:190px;" data-sort-type="date">Last Modified</th><th style="width:110px; text-align:right;" data-sort-type="num">Size</th></tr></thead>
      <tbody>
        <?php if ($path !== ''): ?>
          <?php $parent = dirname($path) === '.' ? '' : dirname($path); ?>
          <tr data-fixed="top">
            <td></td>
            <td colspan="4">
              <a class="mono entry-cell" href="<?= h(url(['r' => $repo['key'], 'a' => 'tree', 'ref' => $ref, 'p' => $parent])) ?>">
                <img src="icons/folder.svg" class="file-icon" alt="">
                <span>..</span>
              </a>
            </td>
          </tr>
        <?php endif; ?>
        <?php if (empty($entries)): ?>
          <tr data-fixed="top"><td colspan="5" class="muted">Empty repository or directory.</td></tr>
        <?php else: ?>
          <?php foreach ($entries as $e): ?>
            <?php
              $itemPath = $path === '' ? $e['name'] : $path . '/' . $e['name'];
              $nextAction = $e['type'] === 'tree' ? 'tree' : 'blob';
              $label = $e['type'] === 'tree' ? $e['name'] . '/' : $e['name'];
              $openNewWindow = ($e['type'] === 'blob' && isPdfFile($e['name']));
            ?>
            <tr data-group="<?= $e['type'] === 'tree' ? 0 : 1 ?>">
              <td class="sel-col"><?php if ($e['type'] !== 'commit'): ?><input type="checkbox" form="selForm" name="sel[]" value="<?= h($itemPath) ?>" aria-label="Select <?= h($e['name']) ?>"><?php endif; ?></td>
              <td class="mono" data-sort="<?= h($e['name']) ?>">
                <a class="entry-cell" href="<?= h(url(['r' => $repo['key'], 'a' => $nextAction, 'ref' => $ref, 'p' => $itemPath])) ?>"<?= $openNewWindow ? ' target="_blank" rel="noopener noreferrer"' : '' ?>>
                  <img src="<?= h($e['icon']) ?>" class="file-icon" alt="">
                  <span><?= h($label) ?></span>
                </a>
              </td>
              <td class="muted"><?= h($e['kind']) ?></td>
              <td class="muted mono" data-sort="<?= $e['age'] === '—' ? '' : h($e['age']) ?>"><?= h($e['age']) ?></td>
              <?php
                if ($e['type'] === 'blob') {
                    $sizeBytes = (int) $e['size'];
                    $sizeSort  = (string) $sizeBytes;
                    $sizeHtml  = '<span title="' . h(number_format($sizeBytes, 0, '.', ' ') . ' bytes') . '">' . h(formatSize($sizeBytes)) . '</span>';
                } elseif ($e['type'] === 'tree' && isset($treeSizes['entries'][$e['name']])) {
                    $ts = $treeSizes['entries'][$e['name']];
                    $sizeSort = (string) $ts['bytes'];
                    $sizeHtml = '<span title="' . h(number_format($ts['bytes'], 0, '.', ' ') . ' bytes in ' . $ts['files'] . ' file' . ($ts['files'] === 1 ? '' : 's')) . '">' . h(formatSize($ts['bytes'])) . '</span>';
                } else {
                    $sizeSort = '';
                    $sizeHtml = '—';
                }
              ?>
              <td class="muted mono" style="text-align:right;" data-sort="<?= $sizeSort ?>"><?= $sizeHtml ?></td>
            </tr>
          <?php endforeach; ?>
          <tr data-fixed="bottom">
            <td colspan="4" class="muted" style="text-align:right;">
              Total: <?= $treeSizes['files'] ?> file<?= $treeSizes['files'] === 1 ? '' : 's' ?><?= $path === '' ? ' in repository' : ' in this folder' ?>
            </td>
            <td class="mono" style="text-align:right; font-weight:600;" title="<?= h(number_format($treeSizes['bytes'], 0, '.', ' ')) ?> bytes"><?= h(formatSize($treeSizes['bytes'])) ?></td>
          </tr>
        <?php endif; ?>
      </tbody>
    </table>

    <?php
      foreach ($entries as $e) {
          if ($e['type'] === 'blob' && preg_match('/^readme(\.md|\.markdown|\.txt)?$/i', $e['name'])) {
              $readmePath = $path === '' ? $e['name'] : $path . '/' . $e['name'];
              $readmeContent = git($repo['path'], 'show ' . escapeshellarg($ref . ':' . $readmePath));
              $isMd = (bool) preg_match('/\.(md|markdown)$/i', $e['name']);
              echo '<div class="box"><div class="box-header">' . h($e['name']) . '</div>';
              if ($isMd) {
                  echo '<div class="markdown-body">' . renderMarkdown($readmeContent) . '</div>';
              } else {
                  echo '<pre class="code">' . h(normalizeNewlines($readmeContent)) . '</pre>';
              }
              echo '</div>';
              break;
          }
      }
    ?>

  <?php elseif ($action === 'blob'): ?>
    <?php
      $imgMime = detectImageMime($path);
      $isImage = $imgMime !== null;
      $content = $isImage ? '' : git($repo['path'], 'show ' . escapeshellarg($ref . ':' . $path));
      $sniff = $isImage ? ['binary' => false, 'encoding' => ''] : analyzeContent($content);
      $isBinary = !$isImage && (isBinaryFile($path) || $sniff['binary']);
      $encoding = $isBinary ? '' : $sniff['encoding'];
      $rawSize = strlen($content);
      $hexLimit = 262144; // hex-dump at most 256 KB; the rest is available via Download
      if ($isBinary && $rawSize > $hexLimit) {
          $content = substr($content, 0, $hexLimit);
      } elseif (!$isBinary && !$isImage) {
          $content = toUtf8($content, $encoding);
      }
      $byteSize = $isImage
          ? (int) trim(git($repo['path'], 'cat-file -s ' . escapeshellarg($ref . ':' . $path)))
          : $rawSize;
      $isMarkdown = !$isImage && !$isBinary && (bool) preg_match('/\.(md|markdown)$/i', $path);
      $lang = ($isImage || $isBinary) ? null : detectLanguage($path);
      $entryMeta = classifyEntry('blob', basename($path));
    ?>
    <div class="breadcrumb mono">
      <a href="<?= h(url(['r' => $repo['key'], 'a' => 'tree', 'ref' => $ref])) ?>"><?= h($repo['key']) ?></a>
      <?php
        $parts = explode('/', $path);
        $fileName = array_pop($parts);
        $accum = '';
        foreach ($parts as $seg) {
            $accum = $accum === '' ? $seg : $accum . '/' . $seg;
            echo ' / <a href="' . h(url(['r' => $repo['key'], 'a' => 'tree', 'ref' => $ref, 'p' => $accum])) . '">' . h($seg) . '</a>';
        }
        echo ' / <strong class="entry-cell"><img src="' . h($entryMeta['icon']) . '" class="file-icon" alt="">' . h($fileName) . '</strong>';
      ?>
    </div>

    <div class="box">
      <div class="box-header">
        <span class="mono entry-cell"><img src="<?= h($entryMeta['icon']) ?>" class="file-icon" alt=""><span><?= h($path) ?></span></span>
        <span class="muted" style="font-weight:normal;">
          <?= h($entryMeta['label']) ?>
          <?php if ($isBinary): ?>
            &nbsp;|&nbsp; <span title="Shown as hex dump">Binary</span>
          <?php elseif ($encoding !== ''): ?>
            &nbsp;|&nbsp; <span title="Character encoding (detected)"><?= h(encodingLabel($encoding)) ?></span>
          <?php endif; ?>
          <?php $eol = (!$isImage && !$isBinary) ? detectLineEndings($content) : ''; ?>
          <?php if ($eol !== ''): ?>
            &nbsp;|&nbsp;
            <span title="Line endings"<?= $eol === 'Mixed' ? ' style="color:var(--del-fg);"' : '' ?>><?= h($eol) ?></span>
          <?php endif; ?>
          &nbsp;|&nbsp;
          <a href="<?= h(url(['r' => $repo['key'], 'a' => 'file_commits', 'ref' => $ref, 'p' => $path])) ?>">Commits</a>
          &nbsp;|&nbsp;
          <?php if (!$isImage && !$isBinary): ?>
            <a href="<?= h(url(['r' => $repo['key'], 'a' => 'plain', 'ref' => $ref, 'p' => $path])) ?>" target="_blank" rel="noopener noreferrer">Plain text ↗</a>
            &nbsp;|&nbsp;
          <?php endif; ?>
          <a href="<?= h(url(['r' => $repo['key'], 'a' => 'download', 'ref' => $ref, 'p' => $path])) ?>" download="<?= h(basename($path)) ?>">Download ⤓</a>
          &nbsp;|&nbsp;
          <?php if ($isImage): ?>
            <a href="<?= h(url(['r' => $repo['key'], 'a' => 'img', 'ref' => $ref, 'p' => $path])) ?>" target="_blank" rel="noopener noreferrer">Open fullscreen ↗</a>
            &nbsp;|&nbsp;
          <?php endif; ?>
          <?php if ($isMarkdown): ?>
            <?php if ($rawMode): ?>
              <a href="<?= h(url(['r' => $repo['key'], 'a' => 'blob', 'ref' => $ref, 'p' => $path])) ?>">Rendered</a> · <strong>Raw</strong>
            <?php else: ?>
              <strong>Rendered</strong> · <a href="<?= h(url(['r' => $repo['key'], 'a' => 'blob', 'ref' => $ref, 'p' => $path, 'raw' => '1'])) ?>">Raw</a>
            <?php endif; ?>
            &nbsp;|&nbsp;
          <?php endif; ?>
          <?= $byteSize ?> bytes
        </span>
      </div>

      <?php if ($isImage): ?>
        <div class="image-preview">
          <a href="<?= h(url(['r' => $repo['key'], 'a' => 'img', 'ref' => $ref, 'p' => $path])) ?>" target="_blank" rel="noopener noreferrer" title="Open fullscreen in new tab">
            <img src="<?= h(url(['r' => $repo['key'], 'a' => 'img', 'ref' => $ref, 'p' => $path])) ?>" alt="<?= h($fileName) ?>">
          </a>
        </div>
      <?php elseif ($isBinary): ?>
        <?php if ($rawSize > $hexLimit): ?>
          <div class="muted" style="padding:8px 14px; border-bottom:1px solid var(--border);">
            Showing the first <?= h(formatSize($hexLimit)) ?> of <?= h(formatSize($rawSize)) ?>. Use Download for the complete file.
          </div>
        <?php endif; ?>
        <pre class="code mono"><?= renderBinaryDump($content) ?></pre>
      <?php elseif ($isMarkdown && !$rawMode): ?>
        <div class="markdown-body"><?= renderMarkdown($content) ?></div>
      <?php else: ?>
        <pre class="code"><?= renderCodeLines($content, $lang) ?></pre>
      <?php endif; ?>
    </div>

  <?php elseif ($action === 'file_commits'): ?>
    <?php
      $rawLog = trim(git($repo['path'], 'log -n 50 --format="%H%x09%h%x09%an%x09%cI%x09%s" ' . escapeshellarg($ref) . ' -- ' . escapeshellarg($path)));
      $commits = $rawLog !== '' ? explode("\n", $rawLog) : [];
      // Object type of each path prefix at $ref ('' when it no longer exists there, e.g. deleted)
      $segs = explode('/', $path);
      $segTypes = [];
      $acc = '';
      foreach ($segs as $seg) {
          $acc = $acc === '' ? $seg : $acc . '/' . $seg;
          $segTypes[] = trim(git($repo['path'], 'cat-file -t ' . escapeshellarg($ref . ':' . $acc)));
      }
      $lastType = end($segTypes);
      // A deleted path is a folder if its history ever touched files below it
      $isDirCtx = $lastType === 'tree'
          || ($lastType === '' && trim(git($repo['path'], 'log -n 1 --format=%H ' . escapeshellarg($ref) . ' -- ' . escapeshellarg($path . '/'))) !== '');
    ?>
    <div class="breadcrumb mono">
      <a href="<?= h(url(['r' => $repo['key'], 'a' => 'tree', 'ref' => $ref])) ?>"><?= h($repo['key']) ?></a>
      <?php
        $acc = '';
        foreach ($segs as $i => $seg):
            $acc = $acc === '' ? $seg : $acc . '/' . $seg;
            $segAction = $segTypes[$i] === 'tree' ? 'tree' : 'blob';
            $extra = ($segAction === 'blob' && isPdfFile($acc)) ? ' target="_blank" rel="noopener noreferrer"' : '';
      ?>
        <?php if ($segTypes[$i] === ''): ?>
          / <span class="muted" title="Not present in <?= h($ref) ?>"><?= h($seg) ?></span>
        <?php else: ?>
          / <a href="<?= h(url(['r' => $repo['key'], 'a' => $segAction, 'ref' => $ref, 'p' => $acc])) ?>"<?= $extra ?>><?= h($seg) ?></a>
        <?php endif; ?>
      <?php endforeach; ?>
      <?php if ($lastType === ''): ?><span class="muted">(deleted)</span><?php endif; ?>
      / <strong>Commits</strong>
      · <a href="<?= h(url(['r' => $repo['key'], 'a' => 'commits', 'ref' => $ref])) ?>">all commits</a>
    </div>
    <table>
      <thead><tr><th>Commit</th><th>Message</th><th>Author</th><th style="width:190px;">Date</th></tr></thead>
      <tbody>
        <?php if (empty($commits)): ?>
          <tr><td colspan="4" class="muted">No commits found for this <?= $isDirCtx ? 'folder' : 'file' ?>.</td></tr>
        <?php else: ?>
          <?php foreach ($commits as $c): ?>
            <?php [$fullHash, $shortHash, $author, $rawDate, $subject] = array_pad(explode("\t", $c, 5), 5, ''); ?>
            <tr>
              <td class="mono"><a href="<?= h(url(['r' => $repo['key'], 'a' => 'commit', 'ref' => $ref, 'h' => $fullHash, 'p' => $path, 'from' => $path])) ?>"><?= h($shortHash) ?></a></td>
              <td><a href="<?= h(url(['r' => $repo['key'], 'a' => 'commit', 'ref' => $ref, 'h' => $fullHash, 'p' => $path, 'from' => $path])) ?>"><?= h($subject) ?></a></td>
              <td class="muted"><?= h($author) ?></td>
              <td class="muted mono"><?= h(formatTimestamp($rawDate)) ?></td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>

  <?php elseif ($action === 'commits'): ?>
    <?php
      $rawLog = trim(git($repo['path'], 'log -n 50 --format="%H%x09%h%x09%an%x09%cI%x09%s" ' . escapeshellarg($ref)));
      $commits = $rawLog !== '' ? explode("\n", $rawLog) : [];
    ?>
    <table>
      <thead><tr><th>Commit</th><th>Message</th><th>Author</th><th style="width:190px;">Date</th></tr></thead>
      <tbody>
        <?php if (empty($commits)): ?>
          <tr><td colspan="4" class="muted">No commits found.</td></tr>
        <?php else: ?>
          <?php foreach ($commits as $c): ?>
            <?php [$fullHash, $shortHash, $author, $rawDate, $subject] = array_pad(explode("\t", $c, 5), 5, ''); ?>
            <tr>
              <td class="mono"><a href="<?= h(url(['r' => $repo['key'], 'a' => 'commit', 'ref' => $ref, 'h' => $fullHash])) ?>"><?= h($shortHash) ?></a></td>
              <td><a href="<?= h(url(['r' => $repo['key'], 'a' => 'commit', 'ref' => $ref, 'h' => $fullHash])) ?>"><?= h($subject) ?></a></td>
              <td class="muted"><?= h($author) ?></td>
              <td class="muted mono"><?= h(formatTimestamp($rawDate)) ?></td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>

  <?php elseif ($action === 'commit' && $hash !== ''): ?>
    <?php
      $header = git($repo['path'], 'show --no-patch --format="Commit: %H%nAuthor: %an <%ae>%nDate:   %ad%n%n%B" ' . escapeshellarg($hash));
      $diffBase = commitDiffBase($repo['path'], $hash);
      $changed = getCommitFiles($repo['path'], $diffBase, $hash);
      $selected = null;
      foreach ($changed as $f) {
          if ($path !== '' && ($f['path'] === $path || $f['old'] === $path)) { $selected = $f; break; }
      }
      // Coming from a folder's history: preselect the first changed file inside that folder
      if ($selected === null && $path !== '') {
          foreach ($changed as $f) {
              if (str_starts_with($f['path'], $path . '/') || str_starts_with((string) ($f['old'] ?? ''), $path . '/')) { $selected = $f; break; }
          }
      }
      $selected ??= $changed[0] ?? null;
      $totalAdd = array_sum(array_map(static fn($f) => $f['add'] ?? 0, $changed));
      $totalDel = array_sum(array_map(static fn($f) => $f['del'] ?? 0, $changed));
      $statusNames = ['A' => 'Added', 'M' => 'Modified', 'D' => 'Deleted', 'R' => 'Renamed', 'C' => 'Copied', 'T' => 'Type changed'];
      $from = (string) ($_GET['from'] ?? '');
    ?>
    <?php if ($from !== '' && ($fromPath = trim(str_replace('..', '', $from), '/')) !== ''): ?>
      <div class="breadcrumb mono">
        <a href="<?= h(url(['r' => $repo['key'], 'a' => 'file_commits', 'ref' => $ref, 'p' => $fromPath])) ?>">← Commits for <?= h(basename($fromPath)) ?></a>
      </div>
    <?php endif; ?>
    <div class="box">
      <div class="box-header">Commit Details</div>
      <pre class="code"><?= h(asUtf8($header)) ?></pre>
    </div>

    <div class="commit-layout">
      <nav class="box commit-files" aria-label="Changed files">
        <div class="box-header">
          <span><?= count($changed) ?> file<?= count($changed) === 1 ? '' : 's' ?> changed</span>
          <span class="mono" style="font-weight:normal;"><span class="stat-add">+<?= $totalAdd ?></span> <span class="stat-del">−<?= $totalDel ?></span></span>
        </div>
        <?php if (empty($changed)): ?>
          <div class="muted diff-empty">No file changes.</div>
        <?php else: ?>
          <ul>
            <?php foreach ($changed as $f):
              $isSel = $selected !== null && $f['path'] === $selected['path'];
              $dir = dirname($f['path']);
              $linkParams = ['r' => $repo['key'], 'a' => 'commit', 'ref' => $ref, 'h' => $hash, 'p' => $f['path'], 'from' => $from];
            ?>
              <li>
                <a href="<?= h(url($linkParams)) ?>#diff" class="<?= $isSel ? 'active' : '' ?>"<?= $isSel ? ' aria-current="true"' : '' ?>
                   title="<?= h(($statusNames[$f['status']] ?? $f['status']) . ': ' . ($f['status'] === 'R' ? $f['old'] . ' → ' : '') . $f['path']) ?>">
                  <span class="fstatus fstatus-<?= h($f['status']) ?>"><?= h($f['status']) ?></span>
                  <span class="fname">
                    <span class="mono"><?= h(basename($f['path'])) ?></span>
                    <?php if ($dir !== '.'): ?><span class="fdir mono"><?= h($dir) ?></span><?php endif; ?>
                  </span>
                  <span class="fstat mono">
                    <?php if ($f['add'] === null): ?>
                      <span class="muted">bin</span>
                    <?php else: ?>
                      <?php if ($f['add'] > 0): ?><span class="stat-add">+<?= $f['add'] ?></span><?php endif; ?>
                      <?php if ($f['del'] > 0): ?><span class="stat-del">−<?= $f['del'] ?></span><?php endif; ?>
                    <?php endif; ?>
                  </span>
                </a>
              </li>
            <?php endforeach; ?>
          </ul>
        <?php endif; ?>
      </nav>

      <?php if ($selected !== null):
        $pathspec = ' -- ' . escapeshellarg($selected['path']);
        if ($selected['old'] !== $selected['path']) {
            $pathspec .= ' ' . escapeshellarg($selected['old']);
        }
        $fileDiff = git($repo['path'], 'diff -M --no-color --no-ext-diff ' . escapeshellarg($diffBase) . ' ' . escapeshellarg($hash) . $pathspec);
      ?>
        <div class="box commit-diff" id="diff">
          <div class="box-header">
            <span class="mono">
              <?php if ($selected['status'] === 'R'): ?><?= h($selected['old']) ?> → <?php endif; ?><?= h($selected['path']) ?>
            </span>
            <span class="muted" style="font-weight:normal;">
              <?= h($statusNames[$selected['status']] ?? $selected['status']) ?>
              <?php if ($selected['status'] !== 'D'): ?>
                &nbsp;|&nbsp; <a href="<?= h(url(['r' => $repo['key'], 'a' => 'blob', 'ref' => $hash, 'p' => $selected['path']])) ?>">View file</a>
              <?php endif; ?>
              &nbsp;|&nbsp; <a href="<?= h(url(['r' => $repo['key'], 'a' => 'file_commits', 'ref' => $ref, 'p' => $selected['path']])) ?>">History</a>
            </span>
          </div>
          <div class="split-wrap"><?= renderSplitDiff($fileDiff, detectLanguage($selected['path'])) ?></div>
        </div>
      <?php endif; ?>
    </div>
  <?php endif; ?>

<?php endif; ?>
</div>

<footer class="site-footer">
  <?php if ($logoFile !== '' && is_file(__DIR__ . '/' . $logoFile)): ?>
    <a href="https://git-scm.com/community/logos" rel="noopener noreferrer">Git Logo</a> by Jason Long is licensed under
    <a href="https://creativecommons.org/licenses/by/3.0/" rel="noopener noreferrer">CC BY 3.0</a>.
  <?php endif; ?>
  Search and copy icons from <a href="https://github.com/primer/octicons" rel="noopener noreferrer">Octicons</a> by GitHub, licensed under the
  <a href="https://github.com/primer/octicons/blob/main/LICENSE" rel="noopener noreferrer">MIT License</a>.
</footer>

<script>
function confirmRename(form) {
  const oldName = form.old_group.value;
  const newName = form.new_group.value.trim();
  if (newName === '' || newName === oldName) { return false; }
  return confirm('Rename group "' + oldName + '" to "' + newName + '"?\n\nClone URLs for all repositories in this group will change, so existing clones need:\n  git remote set-url origin <new url>');
}

function confirmRepoRename(form) {
  const oldName = form.repo.value.split('/').pop();
  let newName = form.new_name.value.trim();
  if (/\.git$/i.test(oldName) && !/\.git$/i.test(newName)) { newName += '.git'; }
  if (newName === oldName) { return false; }
  return confirm('Rename repository "' + oldName + '" to "' + newName + '"?\n\nIts clone URL will change, so existing clones need:\n  git remote set-url origin <new url>');
}

function setupSelection(formId) {
  const boxes = () => Array.from(document.querySelectorAll('input[type=checkbox][form="' + formId + '"]'));
  const all = document.querySelector('[data-select-all="' + formId + '"]');
  const btn = document.querySelector('[data-sel-btn="' + formId + '"]');
  const info = document.querySelector('[data-sel-count="' + formId + '"]');
  if (!btn) { return; }
  const defaultInfo = info ? info.textContent : '';
  const update = () => {
    const list = boxes();
    const n = list.filter(b => b.checked).length;
    btn.disabled = n === 0;
    if (info) { info.textContent = n === 0 ? defaultInfo : n + ' selected'; }
    if (all) { all.checked = n > 0 && n === list.length; all.indeterminate = n > 0 && n < list.length; }
  };
  boxes().forEach(b => b.addEventListener('change', update));
  if (all) { all.addEventListener('change', () => { boxes().forEach(b => { b.checked = all.checked; }); update(); }); }
  update();
}
setupSelection('selForm');
setupSelection('repoForm');

// Column sorting for tables marked data-sortable="<name>". Click a header to sort, click again to reverse.
// Rows with data-fixed="top|bottom" stay put; data-group keeps folders before files; empty values go last.
// The choice is remembered per table name in localStorage.
function setupSortable(table) {
  const name = table.dataset.sortable;
  const body = table.tBodies[0];
  const heads = Array.from(table.tHead.rows[0].cells);
  const collator = new Intl.Collator(undefined, { numeric: true, sensitivity: 'base' });
  Array.from(body.rows).forEach((r, i) => { r._order = i; });
  const valueOf = (row, col) => {
    const cell = row.cells[col];
    return cell ? (cell.dataset.sort !== undefined ? cell.dataset.sort : cell.textContent.trim()) : '';
  };
  const apply = (col, dir) => {
    const th = heads[col];
    if (!th || !th.dataset.sortType) { return; }
    const type = th.dataset.sortType;
    const rows = Array.from(body.rows);
    const top = rows.filter(r => r.dataset.fixed === 'top');
    const bottom = rows.filter(r => r.dataset.fixed === 'bottom');
    const movable = rows.filter(r => !r.dataset.fixed);
    movable.sort((a, b) => {
      const ga = Number(a.dataset.group || 0), gb = Number(b.dataset.group || 0);
      if (ga !== gb) { return ga - gb; }
      const va = valueOf(a, col), vb = valueOf(b, col);
      if (va === '' || vb === '') { return (va === '') - (vb === '') || a._order - b._order; }
      const c = type === 'num' ? Number(va) - Number(vb) : collator.compare(va, vb);
      return c !== 0 ? dir * c : a._order - b._order; // ties keep the server's order
    });
    [...top, ...movable, ...bottom].forEach(r => body.appendChild(r));
    heads.forEach(h => {
      h.removeAttribute('aria-sort');
      const arrow = h.querySelector('.sort-arrow');
      if (arrow) { arrow.textContent = '↕'; }
    });
    th.setAttribute('aria-sort', dir > 0 ? 'ascending' : 'descending');
    th.querySelector('.sort-arrow').textContent = dir > 0 ? '▲' : '▼';
    try { localStorage.setItem('sort:' + name, col + ':' + dir); } catch (e) {}
  };
  heads.forEach((th, col) => {
    if (!th.dataset.sortType) { return; }
    const btn = document.createElement('button');
    btn.type = 'button';
    btn.className = 'th-sort';
    btn.title = 'Sort by ' + th.textContent.trim();
    btn.append(...th.childNodes);
    const arrow = document.createElement('span');
    arrow.className = 'sort-arrow';
    arrow.textContent = '↕';
    btn.appendChild(arrow);
    th.appendChild(btn);
    btn.addEventListener('click', () => {
      const current = th.getAttribute('aria-sort');
      // First click: names ascending, dates and sizes newest/largest first
      const dir = current ? (current === 'ascending' ? -1 : 1) : (th.dataset.sortType === 'text' ? 1 : -1);
      apply(col, dir);
    });
  });
  let saved = null;
  try { saved = localStorage.getItem('sort:' + name); } catch (e) {}
  if (saved) {
    const [col, dir] = saved.split(':').map(Number);
    apply(col, dir === -1 ? -1 : 1);
  }
}
document.querySelectorAll('table[data-sortable]').forEach(setupSortable);

// Search page: the folder field and the ref only apply to the repository they were chosen for
(function () {
  const scope = document.getElementById('search-scope');
  const folder = document.getElementById('search-path');
  if (!scope || !folder) { return; }
  const refInput = document.querySelector('input[data-ref-for]');
  const sync = () => {
    const isRepo = scope.value.startsWith('r:');
    folder.disabled = !isRepo;
    if (refInput) { refInput.disabled = scope.value !== refInput.dataset.refFor; }
  };
  scope.addEventListener('change', () => { folder.value = ''; sync(); });
  sync();
})();

// Add-files form: typing in a file's text box selects that file
document.querySelectorAll('.add-file').forEach(el => {
  el.querySelector('textarea').addEventListener('input', () => { el.querySelector('input[type=checkbox]').checked = true; });
});

// Licence drop-down: fill the text box from the chosen template, asking first if it would discard edits
(function () {
  const select = document.getElementById('licence-select');
  if (!select) { return; }
  const texts = JSON.parse(document.getElementById('licence-texts').textContent);
  const box = select.closest('.add-file');
  const area = box.querySelector('textarea');
  let current = select.value;
  select.addEventListener('change', () => {
    const edited = area.value.trim() !== '' && area.value.trim() !== (texts[current] || '').trim();
    if (edited && !confirm('Replace the licence text you have edited?')) {
      select.value = current;
      return;
    }
    current = select.value;
    area.value = texts[current] || '';
    area.scrollTop = 0;
    if (current !== '') { box.querySelector('input[type=checkbox]').checked = true; }
  });
})();

// Copy text to the clipboard and show "Copied!" or "Copy failed" on the button (label = the element holding its text).
// execCommand goes first: navigator.clipboard can be blocked by the browser, or never answer.
function copyText(text, btn, label) {
  const show = (message, ok) => {
    btn.classList.toggle('copied', ok);
    label.textContent = message;
    setTimeout(() => {
      btn.classList.remove('copied');
      label.textContent = 'Copy';
    }, 1800);
  };
  const failed = err => {
    console.error('Copy failed:', err);
    show('Copy failed', false);
  };

  const tmp = document.createElement('textarea');
  tmp.value = text;
  tmp.style.position = 'fixed';
  tmp.style.opacity = '0';
  document.body.appendChild(tmp);
  tmp.select();
  let copied = false;
  try { copied = document.execCommand('copy'); } catch (e) {}
  document.body.removeChild(tmp);
  btn.focus({ preventScroll: true });

  if (copied) {
    show('Copied!', true);
  } else if (navigator.clipboard) {
    navigator.clipboard.writeText(text).then(() => show('Copied!', true), failed);
  } else {
    failed('no clipboard access');
  }
}

function copyCloneUrl() {
  copyText(document.getElementById('clone-url').dataset.url, document.getElementById('copy-btn'), document.getElementById('copy-label'));
}
document.querySelectorAll('[data-copy]').forEach(btn => btn.addEventListener('click', () => copyText(btn.dataset.copy, btn, btn)));
</script>
<script>
// Keep --header-h in sync with the sticky header's real height (used for scroll offsets).
(function () {
  const hdr = document.getElementById('site-header');
  if (!hdr) return;
  const sync = () => document.documentElement.style.setProperty('--header-h', hdr.offsetHeight + 'px');
  sync();
  if (window.ResizeObserver) new ResizeObserver(sync).observe(hdr); else window.addEventListener('resize', sync);
})();
</script>
</body>
</html>
