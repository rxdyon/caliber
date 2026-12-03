<?php
declare(strict_types=1);

namespace Relay\Render;

/** PNG version of the generated agent avatar (same seed → same palette and orb as the SVG one). */
final class Avatar
{
    private const PALETTES = [
        ['#21A038', '#42E3B4', '#0B3D2E'], ['#2FC8E8', '#7B61FF', '#14123A'], ['#42E3B4', '#2FC8E8', '#06303A'],
        ['#7B61FF', '#E25CFF', '#1E0F3D'], ['#FFB547', '#FF5C7A', '#3A1020'], ['#00D1FF', '#21A038', '#032A33'],
        ['#B4FF6B', '#21A038', '#122A0A'], ['#FF7A59', '#FFD36B', '#3A1A0A'], ['#5C8DFF', '#42E3B4', '#0C1A3D'],
        ['#E25CFF', '#2FC8E8', '#24093A'], ['#9DFFCF', '#7B61FF', '#101A2A'], ['#FF5C7A', '#7B61FF', '#2A0A1E'],
    ];

    public static function png(string $seed, int $size = 256): \GdImage
    {
        $file = Card::dir() . '/ava-' . md5($seed . $size . Card::VERSION) . '.png';
        if (is_file($file) && ($im = @imagecreatefrompng($file))) {
            return $im;
        }
        $h = hash('sha256', $seed);
        $n = static fn(int $i, int $mod) => hexdec(substr($h, $i * 2, 2)) % $mod;
        [$a, $b, $bg] = array_map([self::class, 'hex'], self::PALETTES[$n(0, count(self::PALETTES))]);
        $im = imagecreatetruecolor($size, $size);
        imagealphablending($im, true);
        for ($y = 0; $y < $size; $y++) {
            imageline($im, 0, $y, $size, $y, Card::col($im, Card::mix($bg, [5, 7, 11], $y / $size)));
        }
        $bx = (int) ((20 + $n(2, 60)) / 100 * $size);
        $by = (int) ((20 + $n(3, 60)) / 100 * $size);
        for ($i = 30; $i > 0; $i--) {
            imagefilledellipse($im, $bx, $by, (int) ($size * 1.4 * $i / 30), (int) ($size * 1.4 * $i / 30), Card::col($im, $a, 124));
        }
        $orb = Card::orb($size, $a, $b, $bg, $n(7, 3));
        imagecopy($im, $orb, (int) (($n(4, 24) - 12) / 100 * $size), (int) (($n(5, 22) - 10) / 100 * $size), 0, 0, $size, $size);
        imagedestroy($orb);
        @imagepng($im, $file, 6);
        return $im;
    }

    public static function hex(string $h): array
    {
        return [hexdec(substr($h, 1, 2)), hexdec(substr($h, 3, 2)), hexdec(substr($h, 5, 2))];
    }
}
