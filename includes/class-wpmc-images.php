<?php
if (!defined('ABSPATH')) exit;

/** Filesystem and image helpers. All paths handled here are relative to the uploads base dir. */
final class WPMC_Images {
    const EXT_RE = '/\.(?:jpe?g|png|gif|webp|avif|bmp|tiff?)$/i';
    const MAX_PIXELS = 40000000;

    private static $uploads = null;

    static function uploads() {
        if (self::$uploads === null) {
            $u = wp_get_upload_dir();
            $base = !empty($u['basedir']) ? realpath($u['basedir']) : false;
            self::$uploads = [
                'base' => $base ? rtrim(wp_normalize_path($base), '/') : '',
                'url'  => !empty($u['baseurl']) ? rtrim($u['baseurl'], '/') : '',
                'err'  => !empty($u['error']),
            ];
        }
        return self::$uploads;
    }

    static function is_image_name($name) {
        return (bool) preg_match(self::EXT_RE, $name);
    }

    /** Safe absolute path for a relative uploads path, or null. Rejects traversal and symlinks. */
    static function abs_path($rel) {
        $u = self::uploads();
        if ($u['base'] === '' || !is_string($rel) || $rel === '' || strpos($rel, "\0") !== false || strpos($rel, '\\') !== false) return null;
        if ($rel[0] === '/' || preg_match('~(^|/)\.\.?(/|$)~', $rel)) return null;
        if (!self::is_image_name($rel)) return null;
        $abs = $u['base'] . '/' . $rel;
        if (is_link($abs) || !is_file($abs)) return null;
        $real = realpath($abs);
        if (!$real || strpos(wp_normalize_path($real), $u['base'] . '/') !== 0) return null;
        return $abs;
    }

    static function rel($abs) {
        $u = self::uploads();
        $p = wp_normalize_path($abs);
        return strpos($p, $u['base'] . '/') === 0 ? substr($p, strlen($u['base']) + 1) : null;
    }

    static function sha($abs) {
        $h = @hash_file('sha256', $abs);
        return $h === false ? null : $h;
    }

    /** Why the last grid() call returned null: '', 'memory', 'size' or 'decode'. */
    static $skip = '';

    /**
     * Would decoding a w x h image fit into the remaining PHP memory? GD needs ~4 bytes per pixel for a
     * truecolor image plus row pointers and decoder buffers. Running out of memory is a fatal error that
     * no try/catch can stop, so a file that does not fit is skipped instead of being attempted.
     */
    static function fits_memory($w, $h) {
        $lim = function_exists('wp_convert_hr_to_bytes') ? wp_convert_hr_to_bytes((string) ini_get('memory_limit')) : (int) ini_get('memory_limit');
        if ($lim <= 0) return true;   // -1: unlimited
        $need = (int) ($w * $h * 5) + 8 * 1048576;
        return memory_get_usage(true) + $need < $lim;
    }

    /** Decode to an n x n RGB grid (alpha composited over white). Raw bytes, n*n*3 long, or null. */
    static function grid($abs, $n) {
        $g = self::grids($abs, [$n]);
        return $g === null ? null : $g[$n];
    }

    /**
     * Decode the file once and resample it to every requested n x n grid. Decoding is by far the most
     * expensive part of the scan, so one decode serves both the 16x16 prefilter and the 32x32 check.
     * Each grid is exactly what a separate grid($abs, $n) call would return.
     */
    static function grids($abs, array $sizes) {
        self::$skip = '';
        if (!function_exists('imagecreatefromstring') || PHP_INT_SIZE < 8) return null;
        $info = @getimagesize($abs);
        if (!$info || empty($info[0]) || empty($info[1])) { self::$skip = 'decode'; return null; }
        if ($info[0] * $info[1] > self::MAX_PIXELS) { self::$skip = 'size'; return null; }
        if (function_exists('wp_raise_memory_limit')) wp_raise_memory_limit('image');
        if (!self::fits_memory($info[0], $info[1])) { self::$skip = 'memory'; return null; }
        $im = false;
        switch ($info[2]) {
            case IMAGETYPE_JPEG: if (function_exists('imagecreatefromjpeg')) $im = @imagecreatefromjpeg($abs); break;
            case IMAGETYPE_PNG:  if (function_exists('imagecreatefrompng'))  $im = @imagecreatefrompng($abs); break;
            case IMAGETYPE_GIF:  if (function_exists('imagecreatefromgif'))  $im = @imagecreatefromgif($abs); break;
            case IMAGETYPE_WEBP: if (function_exists('imagecreatefromwebp')) $im = @imagecreatefromwebp($abs); break;
            case IMAGETYPE_BMP:  if (function_exists('imagecreatefrombmp'))  $im = @imagecreatefrombmp($abs); break;
        }
        if (!$im) { self::$skip = 'decode'; return null; }
        $out = [];
        foreach ($sizes as $n) {
            $small = imagecreatetruecolor($n, $n);
            imagealphablending($small, true);
            imagefill($small, 0, 0, imagecolorallocate($small, 255, 255, 255));
            imagecopyresampled($small, $im, 0, 0, 0, 0, $n, $n, imagesx($im), imagesy($im));
            $bytes = '';
            for ($y = 0; $y < $n; $y++) for ($x = 0; $x < $n; $x++) {
                $c = imagecolorat($small, $x, $y);
                $bytes .= chr(($c >> 16) & 255) . chr(($c >> 8) & 255) . chr($c & 255);
            }
            imagedestroy($small);
            $out[$n] = $bytes;
        }
        imagedestroy($im);
        return $out;
    }

    /**
     * Stored content signature: [w, h, ahash(int|null), sig(base64|null), deep(base64|null)].
     * sig is the 16x16 prefilter grid. deep is the 32x32 grid used by the strict check; it is kept for
     * files that are decoded in full anyway (files outside the Media Library, the possible candidates),
     * so verifying them later needs no second decode.
     */
    static function compute($abs, $proxy = null) {
        $info = @getimagesize($abs);
        if (!$info || empty($info[0]) || empty($info[1])) return null;
        $w = (int) $info[0]; $h = (int) $info[1];
        // The 16x16 prefilter grid is an area average, so it can be read from a proportional, smaller
        // rendition of the same picture (a registered size) instead of decoding the full original.
        if ($proxy !== null) {
            $g = self::grid($proxy, 16);
            if ($g !== null) return [$w, $h, WPMC_Rules::ahash($g), base64_encode($g), null];
        }
        $g = self::grids($abs, [16, 32]);
        if ($g === null) return [$w, $h, null, null, null];
        return [$w, $h, WPMC_Rules::ahash($g[16]), base64_encode($g[16]), base64_encode($g[32])];
    }

    /**
     * A registered, proportional (uncropped) size of the same attachment that is at least 4x smaller than
     * the original and not older than it, or null. Used to read the grids of Media Library images during
     * the scan. The check right before a file is moved always decodes the real files.
     */
    static function proxy_for($abs, $att_id, $min_side = 128) {
        $meta = get_post_meta((int) $att_id, '_wp_attachment_metadata', true);
        if (!is_array($meta) || empty($meta['sizes']) || !is_array($meta['sizes'])) return null;
        $mw = (int) ($meta['width'] ?? 0); $mh = (int) ($meta['height'] ?? 0);   // corrupt metadata: strings, "0.0"
        if ($mw < 1 || $mh < 1) return null;
        $ratio = $mw / $mh;
        $rel = self::rel($abs);
        if ($rel === null) return null;
        $dir = dirname($rel); $pre = ($dir === '.') ? '' : $dir . '/';
        $best = null; $bestPx = PHP_INT_MAX;
        foreach ($meta['sizes'] as $sz) {
            if (!is_array($sz) || empty($sz['file']) || empty($sz['width']) || empty($sz['height'])) continue;
            $sw = (int) $sz['width']; $sh = (int) $sz['height'];
            if ($sw < 1 || $sh < 1 || min($sw, $sh) < $min_side || $sw * $sh * 4 > $mw * $mh) continue;
            if (abs($sw / $sh - $ratio) / $ratio > 0.01) continue;   // cropped size: different picture area
            if ($sw * $sh >= $bestPx) continue;
            $p = self::abs_path($pre . basename($sz['file']));
            if ($p === null) continue;
            $best = $p; $bestPx = $sw * $sh;
        }
        if ($best === null) return null;
        $mo = @filemtime($abs); $mp = @filemtime($best);
        if ($mo === false || $mp === false || $mp + 1 < $mo) return null;   // original replaced after the sizes were made
        return $best;
    }

    private static $deep_cache = [];

    /** Strict final check on the real files: same picture, tolerant to resizing and recompression. */
    static function deep_same($absA, $absB) {
        $a = self::grid_cached($absA); $b = self::grid_cached($absB);
        return $a !== null && $b !== null && WPMC_Rules::verify_deep($a, $b);
    }

    /**
     * 32x32 grid of a scanned file for the strict check during the scan: the stored one when the file
     * was decoded in full, otherwise a proportional registered size (at least 256 px) of the same Media
     * Library image, otherwise the file itself. Row keys: path, role, att, deep.
     */
    static function deep_grid(array $row) {
        if (!empty($row['deep'])) {
            $g = base64_decode($row['deep'], true);
            if ($g !== false && strlen($g) === 32 * 32 * 3) return $g;
        }
        $abs = self::abs_path($row['path']);
        if (!$abs) return null;
        if (!empty($row['att']) && in_array($row['role'], ['original', 'orig_image'], true)) {
            $proxy = self::proxy_for($abs, $row['att'], 256);
            if ($proxy !== null) { $g = self::grid_cached($proxy); if ($g !== null) return $g; }
        }
        return self::grid_cached($abs);
    }

    /** The kept copy of a group is compared with every other member: decode it once per request. */
    private static function grid_cached($abs) {
        if (array_key_exists($abs, self::$deep_cache)) return self::$deep_cache[$abs];
        if (count(self::$deep_cache) >= 64) self::$deep_cache = [];
        return self::$deep_cache[$abs] = self::grid($abs, 32);
    }
}
