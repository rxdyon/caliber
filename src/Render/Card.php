<?php
declare(strict_types=1);

namespace Relay\Render;

use Relay\Core\Settings;

/**
 * Picture cards for the bots (GD, no external tools): welcome / menu screens, "ticket created",
 * "your operator", "solved", sign-in confirmation. Dark glass look with a glossy 3D orb, Unbounded + Onest.
 *
 * Speed: the blurred background of every tone is rendered once and kept on disk; a card is the background
 * plus text, ~30–60 ms, then cached by content hash. Telegram file_id / VK attachment are reused, so the
 * same card is uploaded only once (see Cards).
 */
final class Card
{
    public const W = 1280;
    public const H = 640;
    public const VERSION = 'c5';

    /** [main, second, deep] */
    public const TONES = [
        'violet' => [[123, 97, 255], [47, 200, 232], [20, 18, 58]],
        'green'  => [[33, 160, 56], [66, 227, 180], [6, 40, 28]],
        'sky'    => [[47, 200, 232], [92, 141, 255], [8, 28, 52]],
        'amber'  => [[255, 181, 71], [255, 92, 122], [58, 26, 10]],
        'rose'   => [[255, 92, 122], [226, 92, 255], [42, 10, 30]],
        'mint'   => [[66, 227, 180], [180, 255, 107], [6, 42, 40]],
    ];

    /**
     * @param array{tone?: string, kicker?: string, title: string, subtitle?: string, chips?: list<string>,
     *              big?: string, avatar?: string, footer?: string} $c
     */
    public static function render(array $c): string
    {
        [$im, $hero] = self::compose($c);
        self::hero($im, $hero, 0.0);
        imagedestroy($hero['img']);
        ob_start();
        imagejpeg($im, null, 90);
        imagedestroy($im);
        return (string) ob_get_clean();
    }

    /**
     * Looping MP4 (Telegram shows it as a GIF): the orb / avatar floats, sparkles twinkle and a glass shine
     * sweeps over the card. The static layer is drawn once, each frame only re-composites the hero, so
     * 48 frames take ~1 s plus encoding. Called from a background job, never on the chat path.
     */
    public static function animate(array $c, string $out): bool
    {
        $ff = \Relay\AI\Voice::ffmpeg();
        if ($ff === null) {
            return false;
        }
        [$base, $hero] = self::compose($c);
        $dir = sys_get_temp_dir() . '/relay-anim-' . bin2hex(random_bytes(4));
        @mkdir($dir, 0700, true);
        $n = 48;
        for ($i = 0; $i < $n; $i++) {
            $f = imagecreatetruecolor(self::W, self::H);
            imagecopy($f, $base, 0, 0, 0, 0, self::W, self::H);
            imagealphablending($f, true);
            self::hero($f, $hero, $i / $n);
            imagejpeg($f, sprintf('%s/%03d.jpg', $dir, $i), 88);
            imagedestroy($f);
        }
        imagedestroy($base);
        imagedestroy($hero['img']);
        $cmd = escapeshellarg($ff) . ' -y -loglevel error -framerate 24 -i ' . escapeshellarg($dir . '/%03d.jpg')
            . ' -vf scale=960:480 -c:v libx264 -preset veryfast -crf 25 -pix_fmt yuv420p -movflags +faststart -an ' . escapeshellarg($out . '.part.mp4') . ' 2>&1';
        exec($cmd, $log, $rc);
        array_map('unlink', glob($dir . '/*.jpg') ?: []);
        @rmdir($dir);
        return $rc === 0 && is_file($out . '.part.mp4') && rename($out . '.part.mp4', $out);
    }

    /**
     * GIF for VK from the rendered MP4: 640 px, 15 fps, one shared 128-colour palette (diff mode keeps it
     * small, ~0.6–1.5 MB). VK plays GIF documents inline and on loop, like Telegram animations.
     */
    public static function gif(string $mp4, string $out): bool
    {
        $ff = \Relay\AI\Voice::ffmpeg();
        if ($ff === null || !is_file($mp4)) {
            return false;
        }
        $vf = 'fps=15,scale=640:-1:flags=lanczos,split[a][b];[a]palettegen=max_colors=128:stats_mode=diff[p];[b][p]paletteuse=dither=bayer:bayer_scale=4:diff_mode=rectangle';
        exec(escapeshellarg($ff) . ' -y -loglevel error -i ' . escapeshellarg($mp4) . ' -filter_complex ' . escapeshellarg($vf) . ' -loop 0 ' . escapeshellarg($out . '.part.gif') . ' 2>&1', $log, $rc);
        return $rc === 0 && is_file($out . '.part.gif') && rename($out . '.part.gif', $out);
    }

    /** Static layer (background, texts) and the hero sprite drawn per frame. */
    private static function compose(array $c): array
    {
        $tone = isset(self::TONES[$c['tone'] ?? '']) ? $c['tone'] : 'violet';
        [$a, $b, $deep] = self::TONES[$tone];
        $im = self::background($tone);
        imagealphablending($im, true);
        imageantialias($im, true);

        // right side: avatar (agent cards) or a glossy orb
        if (!empty($c['avatar'])) {
            $ava = Avatar::png((string) $c['avatar'], 300);
            $sprite = self::transparent(300, 300);
            self::roundedImage($sprite, $ava, 0, 0, 300, 80);
            imagedestroy($ava);
            $hero = ['img' => $sprite, 'x' => 850, 'y' => 150, 'size' => 300, 'shadow' => [1000, 470, 170, 26], 'b' => $b];
        } else {
            $orb = self::orb(380, $a, $b, $deep, (int) (hexdec(substr(md5($c['title']), 0, 2)) % 3));
            $hero = ['img' => $orb, 'x' => 810, 'y' => 120, 'size' => 380, 'shadow' => [1000, 520, 190, 30], 'b' => $b];
        }

        $white = self::rgba([255, 255, 255]);
        $soft = self::rgba([206, 212, 228]);
        $x = 84;

        // brand
        $brand = (string) Settings::get('brand.name', 'Relay');
        self::gradientRect($im, $x, 64, 44, 44, $a, $b, 14);
        imagefilledellipse($im, $x + 16, $y = 80, 10, 10, self::rgba([255, 255, 255], 30));
        imagettftext($im, 22, 0, $x + 60, 96, $white, self::font('Unbounded-Medium'), $brand);
        $tag = mb_strtoupper((string) ($c['footer'] ?? 'support'));
        $tw = self::width($tag, 15, 'Onest-SemiBold', 2);
        self::spaced($im, $tag, 15, self::W - 84 - (int) $tw, 92, self::rgba([255, 255, 255], 50), 'Onest-SemiBold', 2);

        $y = 210;
        if (!empty($c['kicker'])) {
            $k = mb_strtoupper(mb_substr((string) $c['kicker'], 0, 48));
            $kw = (int) self::width($k, 17, 'Onest-SemiBold', 2);
            self::pill($im, $x, $y - 34, $kw + 40, 46, self::rgba([255, 255, 255], 108));
            imagefilledellipse($im, $x + 20, $y - 11, 9, 9, self::rgba($b));
            self::spaced($im, $k, 17, $x + 34, $y - 3, $white, 'Onest-SemiBold', 2);
            $y += 56;
        }
        if (!empty($c['big'])) {
            // keep the big line clear of the hero on the right (orb starts at x≈840)
            $bs = 92;
            while ($bs > 56 && self::width((string) $c['big'], $bs, 'Unbounded-Bold') > 720) {
                $bs -= 4;
            }
            imagettftext($im, $bs, 0, $x - 4, $y + 88, $white, self::font('Unbounded-Bold'), (string) $c['big']);
            $y += 120;
        }
        $maxW = 700;
        $size = !empty($c['big']) ? 36 : 58;
        $lines = self::wrap((string) $c['title'], $size, 'Unbounded-Bold', $maxW);
        while (count($lines) > 2 && $size > 34) {
            $size -= 6;
            $lines = self::wrap((string) $c['title'], $size, 'Unbounded-Bold', $maxW);
        }
        foreach (array_slice($lines, 0, 3) as $line) {
            $y += (int) ($size * 1.28);
            imagettftext($im, $size, 0, $x - 2, $y, $white, self::font('Unbounded-Bold'), $line);
        }
        if (!empty($c['subtitle'])) {
            $y += 22;
            foreach (array_slice(self::wrap((string) $c['subtitle'], 24, 'Onest-Regular', 680), 0, 3) as $line) {
                $y += 36;
                imagettftext($im, 24, 0, $x, $y, $soft, self::font('Onest-Regular'), $line);
            }
        }
        if (!empty($c['chips'])) {
            $cx = $x;
            $cy = self::H - 104;
            foreach (array_slice($c['chips'], 0, 4) as $i => $chip) {
                $chip = mb_substr((string) $chip, 0, 34);
                $w = (int) self::width($chip, 19, 'Onest-SemiBold') + 44;
                if ($cx + $w > 820) {
                    break;
                }
                self::pill($im, $cx, $cy, $w, 50, $i === 0 ? self::rgba($a, 30) : self::rgba([255, 255, 255], 106));
                imagettftext($im, 19, 0, $cx + 22, $cy + 33, $white, self::font('Onest-SemiBold'), $chip);
                $cx += $w + 12;
            }
        }
        return [$im, $hero];
    }

    /** Draws the hero at loop phase $t (0..1). $t = 0 is the resting pose used for the static card. */
    private static function hero(\GdImage $im, array $h, float $t): void
    {
        $w = sin($t * 2 * M_PI);
        $dy = (int) round(-12 * $w);
        [$sx, $sy, $rx, $ry] = $h['shadow'];
        self::shadow($im, $sx, $sy, (int) ($rx * (1 - .07 * $w)), (int) ($ry * (1 - .1 * $w)));
        imagecopy($im, $h['img'], $h['x'], $h['y'] + $dy, 0, 0, $h['size'], $h['size']);
        if ($t === 0.0) {
            return;
        }
        // sparkles around the hero
        foreach ([[770, 170, 0.0, 16], [1210, 230, .33, 12], [1150, 520, .66, 14], [800, 470, .5, 10]] as [$px, $py, $ph, $r]) {
            $k = max(0.0, sin(($t + $ph) * 2 * M_PI));
            if ($k < .05) {
                continue;
            }
            $col = self::rgba([255, 255, 255], (int) (127 - 110 * $k));
            $rr = (int) ($r * (.5 + .5 * $k));
            imagefilledpolygon($im, [$px, $py - $rr, $px + (int) ($rr * .22), $py, $px, $py + $rr, $px - (int) ($rr * .22), $py], $col);
            imagefilledpolygon($im, [$px - $rr, $py, $px, $py - (int) ($rr * .22), $px + $rr, $py, $px, $py + (int) ($rr * .22)], $col);
        }
        // glass shine sweeping left → right during the first half of the loop
        if ($t < .5) {
            $x = (int) (-300 + ($t / .5) * (self::W + 600));
            imagefilledpolygon($im, [$x, 0, $x + 90, 0, $x - 230, self::H, $x - 320, self::H], self::rgba([255, 255, 255], 118));
            imagefilledpolygon($im, [$x + 110, 0, $x + 130, 0, $x - 190, self::H, $x - 210, self::H], self::rgba([255, 255, 255], 114));
        }
    }

    // ── background ──────────────────────────────────────────────────────

    public static function background(string $tone): \GdImage
    {
        $file = self::dir() . '/bg-' . $tone . '-' . self::VERSION . '.png';
        if (is_file($file) && ($im = @imagecreatefrompng($file))) {
            return $im;
        }
        [$a, $b, $deep] = self::TONES[$tone];
        // mesh gradient computed on a tiny grid (soft gaussian blobs), then scaled up bilinearly: smooth and fast
        $base = self::mix([9, 11, 18], $deep, .55);
        $blobs = [[.88, .1, .42, $a, .95], [.98, .95, .38, $b, .8], [.12, 1.05, .35, $deep, .9], [.45, -.1, .3, $b, .35], [.62, .55, .22, $a, .25]];
        $sw = 192;
        $sh = 96;
        $s = imagecreatetruecolor($sw, $sh);
        for ($y = 0; $y < $sh; $y++) {
            for ($x = 0; $x < $sw; $x++) {
                $c = $base;
                foreach ($blobs as [$bx, $by, $br, $rgb, $k]) {
                    $dx = ($x / $sw - $bx) * 2;
                    $dy = ($y / $sh - $by);
                    $c = self::mix($c, $rgb, $k * exp(-($dx * $dx + $dy * $dy) / (2 * $br * $br)));
                }
                imagesetpixel($s, $x, $y, ($c[0] << 16) | ($c[1] << 8) | $c[2]);
            }
        }
        $im = imagecreatetruecolor(self::W, self::H);
        imagecopyresampled($im, $s, 0, 0, 0, 0, self::W, self::H, $sw, $sh);
        imagedestroy($s);
        imagealphablending($im, true);
        // left-side shade for text contrast
        for ($x = 0; $x < 860; $x += 4) {
            $alpha = (int) (127 - 70 * (1 - $x / 860) ** 1.6);
            imagefilledrectangle($im, $x, 0, $x + 3, self::H, self::col($im, [6, 8, 13], $alpha));
        }
        // fine grid
        $line = self::col($im, [255, 255, 255], 121);
        for ($x = 64; $x < self::W; $x += 64) {
            imageline($im, $x, 0, $x, self::H, $line);
        }
        for ($y = 64; $y < self::H; $y += 64) {
            imageline($im, 0, $y, self::W, $y, $line);
        }
        // grain against banding
        $tile = imagecreatetruecolor(128, 128);
        imagesavealpha($tile, true);
        imagealphablending($tile, false);
        imagefill($tile, 0, 0, imagecolorallocatealpha($tile, 0, 0, 0, 127));
        mt_srand(7);
        for ($i = 0; $i < 2600; $i++) {
            $v = mt_rand(0, 1) ? 255 : 0;
            imagesetpixel($tile, mt_rand(0, 127), mt_rand(0, 127), imagecolorallocatealpha($tile, $v, $v, $v, mt_rand(112, 122)));
        }
        mt_srand();
        imagesettile($im, $tile);
        imagefilledrectangle($im, 0, 0, self::W, self::H, IMG_COLOR_TILED);
        imagedestroy($tile);
        // frame
        imagerectangle($im, 0, 0, self::W - 1, self::H - 1, self::col($im, [255, 255, 255], 112));
        @imagepng($im, $file, 6);
        return $im;
    }

    /** Glossy sphere / rounded capsule with a highlight and an orbit ring, supersampled for smooth edges. */
    public static function orb(int $size, array $a, array $b, array $deep, int $shape = 0): \GdImage
    {
        $S = $size * 2;
        $im = self::transparent($S, $S);
        imagealphablending($im, true);
        $c = $S / 2;
        $r = $S * 0.34;
        $hx = $c - $r * 0.38;
        $hy = $c - $r * 0.42;
        $steps = 90;
        $angle = $shape === 2 ? -0.5 : 0.35;
        for ($i = 0; $i <= $steps; $i++) {
            $t = $i / $steps;                      // 0 = edge, 1 = highlight
            $rr = $r * (1 - $t);
            $cx = $c + ($hx - $c) * $t;
            $cy = $c + ($hy - $c) * $t;
            $color = $t < .35 ? self::mix($deep, $b, $t / .35) : ($t < .82 ? self::mix($b, $a, ($t - .35) / .47) : self::mix($a, [255, 255, 255], ($t - .82) / .18 * .9));
            $col = self::col($im, $color);
            if ($shape === 0) {
                imagefilledellipse($im, (int) $cx, (int) $cy, (int) ($rr * 2), (int) ($rr * 2), $col);
            } else {
                $w = $shape === 2 ? $rr * 1.15 : $rr;
                $h = $shape === 2 ? $rr * 0.62 : $rr;
                imagefilledpolygon($im, self::roundedPoly($cx, $cy, $w, $h, min($w, $h) * 0.6, $angle), $col);
            }
        }
        // orbit ring
        $ringC = self::col($im, $b, 55);
        for ($k = -3; $k <= 3; $k++) {
            self::ellipseRot($im, $c, $c, $r + 46 + $k * .6, $r * .36 + $k * .6, -0.35, $ringC, $k === 0 ? 3 : 1);
        }
        // specular highlight
        imagefilledellipse($im, (int) ($c - $r * .42), (int) ($c - $r * .48), (int) ($r * .5), (int) ($r * .28), self::col($im, [255, 255, 255], 70));
        $out = self::transparent($size, $size);
        imagecopyresampled($out, $im, 0, 0, 0, 0, $size, $size, $S, $S);
        imagedestroy($im);
        return $out;
    }

    // ── helpers ─────────────────────────────────────────────────────────

    public static function dir(): string
    {
        $dir = APP_ROOT . '/storage/cards';
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        return $dir;
    }

    public static function font(string $name): string
    {
        return APP_ROOT . '/resources/fonts/' . $name . '.ttf';
    }

    private static function wrap(string $text, int $size, string $font, int $maxW): array
    {
        $lines = [];
        $cur = '';
        foreach (preg_split('/\s+/u', trim($text)) ?: [] as $word) {
            $try = $cur === '' ? $word : $cur . ' ' . $word;
            if ($cur !== '' && self::width($try, $size, $font) > $maxW) {
                $lines[] = $cur;
                $cur = $word;
            } else {
                $cur = $try;
            }
        }
        if ($cur !== '') {
            $lines[] = $cur;
        }
        return $lines;
    }

    private static function width(string $text, int $size, string $font, int $spacing = 0): float
    {
        $box = imagettfbbox($size, 0, self::font($font), $text);
        return ($box[2] - $box[0]) + $spacing * max(0, mb_strlen($text) - 1);
    }

    private static function spaced(\GdImage $im, string $text, int $size, int $x, int $y, int $color, string $font, int $spacing): void
    {
        foreach (mb_str_split($text) as $ch) {
            $box = imagettftext($im, $size, 0, $x, $y, $color, self::font($font), $ch);
            $x = $box[2] + $spacing;
        }
    }

    private static function pill(\GdImage $im, int $x, int $y, int $w, int $h, int $color): void
    {
        $r = intdiv($h, 2);
        imagefilledrectangle($im, $x + $r, $y, $x + $w - $r, $y + $h, $color);
        imagefilledarc($im, $x + $r, $y + $r, $h, $h, 90, 270, $color, IMG_ARC_PIE);
        imagefilledarc($im, $x + $w - $r, $y + $r, $h, $h, 270, 90, $color, IMG_ARC_PIE);
    }

    private static function gradientRect(\GdImage $im, int $x, int $y, int $w, int $h, array $a, array $b, int $radius): void
    {
        $tmp = self::transparent($w * 2, $h * 2);
        for ($i = 0; $i < $w * 2; $i++) {
            imageline($tmp, $i, 0, $i, $h * 2, self::col($tmp, self::mix($a, $b, $i / ($w * 2))));
        }
        self::maskRounded($tmp, $radius * 2);
        imagecopyresampled($im, $tmp, $x, $y, 0, 0, $w, $h, $w * 2, $h * 2);
        imagedestroy($tmp);
    }

    private static function roundedImage(\GdImage $dst, \GdImage $src, int $x, int $y, int $size, int $radius): void
    {
        $tmp = self::transparent($size, $size);
        imagecopyresampled($tmp, $src, 0, 0, 0, 0, $size, $size, imagesx($src), imagesy($src));
        self::maskRounded($tmp, $radius);
        imagecopy($dst, $tmp, $x, $y, 0, 0, $size, $size);
        imagedestroy($tmp);
        // thin light border
        $border = self::col($dst, [255, 255, 255], 100);
        imagesetthickness($dst, 2);
        imagearc($dst, $x + $radius, $y + $radius, $radius * 2, $radius * 2, 180, 270, $border);
        imagearc($dst, $x + $size - $radius, $y + $radius, $radius * 2, $radius * 2, 270, 360, $border);
        imagearc($dst, $x + $radius, $y + $size - $radius, $radius * 2, $radius * 2, 90, 180, $border);
        imagearc($dst, $x + $size - $radius, $y + $size - $radius, $radius * 2, $radius * 2, 0, 90, $border);
        imageline($dst, $x + $radius, $y, $x + $size - $radius, $y, $border);
        imageline($dst, $x + $radius, $y + $size, $x + $size - $radius, $y + $size, $border);
        imageline($dst, $x, $y + $radius, $x, $y + $size - $radius, $border);
        imageline($dst, $x + $size, $y + $radius, $x + $size, $y + $size - $radius, $border);
        imagesetthickness($dst, 1);
    }

    /** Makes the corners outside the radius transparent (corner pixels only — cheap). */
    private static function maskRounded(\GdImage $im, int $r): void
    {
        $w = imagesx($im);
        $h = imagesy($im);
        imagealphablending($im, false);
        $clear = imagecolorallocatealpha($im, 0, 0, 0, 127);
        foreach ([[0, 0, $r, $r], [$w - $r, 0, $w - $r - 1, $r], [0, $h - $r, $r, $h - $r - 1], [$w - $r, $h - $r, $w - $r - 1, $h - $r - 1]] as [$x0, $y0, $cx, $cy]) {
            for ($y = $y0; $y < $y0 + $r; $y++) {
                for ($x = $x0; $x < $x0 + $r; $x++) {
                    $d = sqrt(($x - $cx) ** 2 + ($y - $cy) ** 2) - $r;
                    if ($d > 0.5) {
                        imagesetpixel($im, $x, $y, $clear);
                    } elseif ($d > -0.5) {
                        $c = imagecolorat($im, $x, $y);
                        $alpha = ($c >> 24) & 0x7F;
                        $alpha = (int) min(127, $alpha + (127 - $alpha) * ($d + 0.5));
                        imagesetpixel($im, $x, $y, ($c & 0xFFFFFF) | ($alpha << 24));
                    }
                }
            }
        }
        imagealphablending($im, true);
    }

    private static function shadow(\GdImage $im, int $cx, int $cy, int $rx, int $ry): void
    {
        for ($i = 16; $i >= 1; $i--) {
            $k = $i / 16;
            imagefilledellipse($im, $cx, $cy, (int) ($rx * 2 * (0.55 + $k * 0.6)), (int) ($ry * 2 * (0.5 + $k * 0.7)), self::col($im, [0, 0, 0], 121));
        }
    }

    private static function ellipseRot(\GdImage $im, float $cx, float $cy, float $rx, float $ry, float $angle, int $color, int $thick): void
    {
        imagesetthickness($im, $thick);
        $prev = null;
        for ($t = 0; $t <= 2 * M_PI + 0.01; $t += 0.03) {
            $x = $rx * cos($t);
            $y = $ry * sin($t);
            $p = [(int) ($cx + $x * cos($angle) - $y * sin($angle)), (int) ($cy + $x * sin($angle) + $y * cos($angle))];
            // the back half of the ring hides behind the orb
            if ($prev && !(sin($t) < 0 && abs($x) < $rx * 0.72)) {
                imageline($im, $prev[0], $prev[1], $p[0], $p[1], $color);
            }
            $prev = $p;
        }
        imagesetthickness($im, 1);
    }

    /** @return list<int> flat point list of a rotated rounded rectangle */
    private static function roundedPoly(float $cx, float $cy, float $w, float $h, float $r, float $angle): array
    {
        $pts = [];
        $corners = [[$w - $r, -$h + $r, -M_PI / 2], [$w - $r, $h - $r, 0], [-$w + $r, $h - $r, M_PI / 2], [-$w + $r, -$h + $r, M_PI]];
        foreach ($corners as [$ox, $oy, $start]) {
            for ($k = 0; $k <= 6; $k++) {
                $t = $start + $k / 6 * M_PI / 2;
                $x = $ox + $r * cos($t);
                $y = $oy + $r * sin($t);
                $pts[] = (int) ($cx + $x * cos($angle) - $y * sin($angle));
                $pts[] = (int) ($cy + $x * sin($angle) + $y * cos($angle));
            }
        }
        return $pts;
    }

    public static function transparent(int $w, int $h): \GdImage
    {
        $im = imagecreatetruecolor($w, $h);
        imagesavealpha($im, true);
        imagealphablending($im, false);
        imagefill($im, 0, 0, imagecolorallocatealpha($im, 0, 0, 0, 127));
        imagealphablending($im, true);
        return $im;
    }

    public static function mix(array $x, array $y, float $t): array
    {
        $t = max(0.0, min(1.0, $t));
        return [(int) ($x[0] + ($y[0] - $x[0]) * $t), (int) ($x[1] + ($y[1] - $x[1]) * $t), (int) ($x[2] + ($y[2] - $x[2]) * $t)];
    }

    public static function col(\GdImage $im, array $rgb, int $alpha = 0): int
    {
        return imagecolorallocatealpha($im, $rgb[0], $rgb[1], $rgb[2], $alpha);
    }

    /** Truecolor colour value without allocating (works on any truecolor image). */
    private static function rgba(array $rgb, int $alpha = 0): int
    {
        return ($alpha << 24) | ($rgb[0] << 16) | ($rgb[1] << 8) | $rgb[2];
    }
}
