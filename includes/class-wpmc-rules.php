<?php
if (!defined('ABSPATH')) exit;

/**
 * Pure decision logic (no database, no filesystem): classification, verification and the
 * keep/candidate rules. Kept separate so it can be tested on its own.
 */
final class WPMC_Rules {
    // Calibrated on synthetic images: the same picture resized/recompressed scores mean <= 1.3,
    // max <= 6.7; different pictures on a white background (logos, products) score max >= 45.
    const SIG_MEAN_MAX = 2.5;
    const SIG_CELL_MAX = 20;
    const SIG_FLAT_STD = 5.0;
    const AHASH_MAX    = 10;
    const DEEP_MEAN_MAX = 3.5;
    const DEEP_CELL_MAX = 28;
    const MIN_SIDE     = 48;

    const REGISTERED   = ['original', 'orig_image', 'size', 'edit_backup'];
    const PRIMARY      = ['original', 'orig_image', 'backup_dir', 'unregistered'];

    static function backup_regex() {
        $re = '~(?:^|/)(?:backups?|bak|old|archives?|updraft|wpvividbackups|jetbackup|duplicator|ai1wm-backups|backwpup[^/]*|backup[-_][^/]*|[^/]*[-_]backups?|[^/]*[-_]old|old[-_][^/]*)(?=/)~i';
        return apply_filters('wpmc_backup_regex', $re);
    }

    static function is_backup($rel) {
        $d = dirname($rel);
        if ($d === '.' || $d === '') return false;
        return (bool) preg_match(self::backup_regex(), $d . '/');
    }

    /** Folders that are not the WordPress year/month layout belong to plugins/themes: never touched. */
    static function is_plugin_dir($rel) {
        $r = preg_replace('~^sites/\d+/~', '', $rel);
        if (strpos($r, '/') === false) return false;
        $first = substr($r, 0, strpos($r, '/'));
        return !preg_match('/^\d{4}$/', $first);
    }

    /** Candidate parent paths for a "name-WxH.ext" file, or [] when the name is not a size name. */
    static function size_parents($rel) {
        if (!preg_match('/^(.*)-\d+x\d+(\.[A-Za-z0-9]+)$/', $rel, $m)) return [];
        $b = $m[1]; $e = $m[2];
        $out = [$b . $e, $b . '-scaled' . $e];
        if (substr($b, -7) === '-scaled') $out[] = substr($b, 0, -7) . $e;
        if (preg_match('/^(.*)-e\d{10,}$/', $b, $mm)) { $out[] = $mm[1] . $e; $out[] = $mm[1] . '-scaled' . $e; }
        return array_values(array_unique($out));
    }

    /** Paths whose presence makes a .webp/.avif file a converted sibling of another image. */
    static function converted_partners($rel) {
        if (!preg_match('/^(.*)\.(webp|avif)$/i', $rel, $m)) return [];
        $stem = $m[1];
        if (preg_match('/\.(?:jpe?g|png|gif)$/i', $stem)) return [$stem];       // photo.jpg.webp
        return [$stem . '.jpg', $stem . '.jpeg', $stem . '.png', $stem . '.gif']; // photo.webp
    }

    // ---- signatures -------------------------------------------------------------------

    static function ahash($bytes) {
        $luma = [];
        for ($i = 0; $i < 256; $i++) {
            $o = $i * 3;
            $luma[$i] = (ord($bytes[$o]) * 299 + ord($bytes[$o + 1]) * 587 + ord($bytes[$o + 2]) * 114) / 1000;
        }
        $cells = [];
        for ($y = 0; $y < 8; $y++) for ($x = 0; $x < 8; $x++) {
            $cells[] = ($luma[(2 * $y) * 16 + 2 * $x] + $luma[(2 * $y) * 16 + 2 * $x + 1]
                      + $luma[(2 * $y + 1) * 16 + 2 * $x] + $luma[(2 * $y + 1) * 16 + 2 * $x + 1]) / 4;
        }
        $mean = array_sum($cells) / 64;
        $h = 0;
        foreach ($cells as $v) $h = ($h << 1) | ($v > $mean ? 1 : 0);
        return $h;
    }

    private static $pc = null;
    static function hamming($a, $b) {
        if (self::$pc === null) {
            self::$pc = [];
            for ($i = 0; $i < 65536; $i++) self::$pc[$i] = ($i & 1) + (self::$pc[$i >> 1] ?? 0);
        }
        $x = $a ^ $b;
        return self::$pc[$x & 0xFFFF] + self::$pc[($x >> 16) & 0xFFFF] + self::$pc[($x >> 32) & 0xFFFF] + self::$pc[($x >> 48) & 0xFFFF];
    }

    static function luma_std($raw) {
        $n = 256; $sum = 0; $sq = 0;
        for ($i = 0; $i < $n; $i++) {
            $o = $i * 3;
            $l = (ord($raw[$o]) * 299 + ord($raw[$o + 1]) * 587 + ord($raw[$o + 2]) * 114) / 1000;
            $sum += $l; $sq += $l * $l;
        }
        $mean = $sum / $n;
        return sqrt(max(0, $sq / $n - $mean * $mean));
    }

    /** Same picture? Compares every one of the 256 cells, so one different region fails the check. */
    static function verify_sig($a64, $b64) {
        $a = base64_decode((string) $a64, true); $b = base64_decode((string) $b64, true);
        if ($a === false || $b === false || strlen($a) !== 768 || strlen($b) !== 768) return false;
        if (self::luma_std($a) < self::SIG_FLAT_STD || self::luma_std($b) < self::SIG_FLAT_STD) return false;
        $total = 0; $max = 0;
        for ($i = 0; $i < 256; $i++) {
            $o = $i * 3;
            $d = (abs(ord($a[$o]) - ord($b[$o])) + abs(ord($a[$o + 1]) - ord($b[$o + 1])) + abs(ord($a[$o + 2]) - ord($b[$o + 2]))) / 3;
            $total += $d;
            if ($d > $max) $max = $d;
            if ($max > self::SIG_CELL_MAX) return false;
        }
        return ($total / 256) <= self::SIG_MEAN_MAX;
    }

    /**
     * Strict check on two raw 32x32 RGB grids. Every cell is compared with the best-matching cell in
     * the other image's 3x3 neighbourhood (both directions): resampling noise at edges is tolerated,
     * a different object, even a small one on a plain background, is not.
     */
    static function verify_deep($a, $b, $n = 32) {
        if ($n < 1) return false;
        if (strlen($a) !== $n * $n * 3 || strlen($b) !== $n * $n * 3) return false;
        if (self::luma_std_n($a, $n) < self::SIG_FLAT_STD || self::luma_std_n($b, $n) < self::SIG_FLAT_STD) return false;
        $cells = [];
        foreach ([$a, $b] as $k => $s) {
            for ($i = 0; $i < $n * $n; $i++) $cells[$k][$i] = [ord($s[$i * 3]), ord($s[$i * 3 + 1]), ord($s[$i * 3 + 2])];
        }
        $total = 0; $count = 0;
        foreach ([[0, 1], [1, 0]] as $pair) {
            list($x, $y) = $pair;
            for ($cy = 0; $cy < $n; $cy++) for ($cx = 0; $cx < $n; $cx++) {
                $c = $cells[$x][$cy * $n + $cx]; $best = 1e9;
                for ($dy = -1; $dy <= 1; $dy++) for ($dx = -1; $dx <= 1; $dx++) {
                    $nx = $cx + $dx; $ny = $cy + $dy;
                    if ($nx < 0 || $ny < 0 || $nx >= $n || $ny >= $n) continue;
                    $o = $cells[$y][$ny * $n + $nx];
                    $d = (abs($c[0] - $o[0]) + abs($c[1] - $o[1]) + abs($c[2] - $o[2])) / 3;
                    if ($d < $best) $best = $d;
                }
                if ($best > self::DEEP_CELL_MAX) return false;
                $total += $best; $count++;
            }
        }
        return ($total / $count) <= self::DEEP_MEAN_MAX;
    }

    static function luma_std_n($raw, $n) {
        $cnt = $n * $n; $sum = 0; $sq = 0;
        for ($i = 0; $i < $cnt; $i++) {
            $o = $i * 3;
            $l = (ord($raw[$o]) * 299 + ord($raw[$o + 1]) * 587 + ord($raw[$o + 2]) * 114) / 1000;
            $sum += $l; $sq += $l * $l;
        }
        $mean = $sum / $cnt;
        return sqrt(max(0, $sq / $cnt - $mean * $mean));
    }

    // ---- keep / candidate rules ---------------------------------------------------------

    /**
     * Decide every member of one group of same-picture files.
     * Member keys: id, path, role, att(int), reg(bool), refs(int), px(int), bytes(int), mtime(int), sha(string|null).
     * $verify(a, b) -> bool confirms by content that member a is the same picture as member b.
     * Returns id => [decision, cat, reason, keeper_id].
     *
     * Policy: keep (1) the best ACTIVE copy (referenced, then registered) and (2) the highest-resolution
     * copy. Everything else is a candidate only if it is unregistered, unreferenced, not recent, not in a
     * plugin folder AND verified against the highest-resolution copy.
     */
    static function decide_group(array $m, callable $verify, $recent_cutoff) {
        $cmpActive = function ($x, $y) {
            return [(int) ($y['refs'] > 0), (int) $y['reg'], (int) !self::is_backup($y['path']), $y['px'], $y['bytes'], -strlen($y['path']), -$y['id']]
               <=> [(int) ($x['refs'] > 0), (int) $x['reg'], (int) !self::is_backup($x['path']), $x['px'], $x['bytes'], -strlen($x['path']), -$x['id']];
        };
        $cmpBest = function ($x, $y) {
            return [$y['px'], (int) $y['reg'], $y['bytes'], -strlen($y['path']), -$y['id']]
               <=> [$x['px'], (int) $x['reg'], $x['bytes'], -strlen($x['path']), -$x['id']];
        };
        $byId = [];
        foreach ($m as $r) $byId[$r['id']] = $r;
        $a = array_values($byId); usort($a, $cmpActive); $active = $a[0];
        $b = array_values($byId); usort($b, $cmpBest);   $best = $b[0];
        // Same resolution: keep just the active copy unless another one is clearly larger in bytes
        // (a proxy for less compression), so identical copies do not both survive.
        if ($best['px'] === $active['px'] && $best['id'] !== $active['id'] && $active['bytes'] >= 0.9 * $best['bytes']) $best = $active;

        $out = [];
        foreach ($byId as $id => $f) {
            if ($id === $active['id'] || $id === $best['id']) {
                $why = ($id === $active['id'])
                    ? 'KEEP ACTIVE' . ($id === $best['id'] ? ' (also highest resolution)' : '')
                    : 'KEEP: highest resolution copy';
                $out[$id] = ['keep', '', $why, 0];
                continue;
            }
            if ($f['reg']) {
                if ($f['att'] > 0 && ($f['att'] === $active['att'] || $f['att'] === $best['att'])) {
                    $out[$id] = ['protected', '', 'Another file of the same Media Library image', $best['id']]; continue;
                }
                $out[$id] = ['protected', 'regdup', 'Registered duplicate in the Media Library: merge manually', $best['id']]; continue;
            }
            if ($f['refs'] > 0) { $out[$id] = ['protected', '', 'Referenced in content, settings or theme files', $best['id']]; continue; }
            if ($f['role'] === 'plugin_dir' || $f['role'] === 'converted') { $out[$id] = ['protected', '', 'Plugin-managed file', $best['id']]; continue; }
            if ($f['mtime'] >= $recent_cutoff) { $out[$id] = ['protected', '', 'Modified recently', $best['id']]; continue; }
            // Byte-identical to a kept copy? (checked against both kept copies, not only the highest resolution)
            $twin = null;
            foreach ([$best, $active] as $k) if ($f['sha'] !== null && $k['sha'] !== null && $f['sha'] === $k['sha']) { $twin = $k; break; }
            if ($twin) { $out[$id] = ['candidate', 'exact', 'Byte-identical to a kept copy', $twin['id']]; continue; }
            if ($verify($f, $best)) {
                $out[$id] = ['candidate', 'visual', 'Visually verified copy; resolution not above the kept copy', $best['id']]; continue;
            }
            $out[$id] = ['similar', 'similar', 'Looks similar but could not be verified: review only', $best['id']];
        }
        return $out;
    }
}
