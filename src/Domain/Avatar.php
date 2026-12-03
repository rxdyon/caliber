<?php
declare(strict_types=1);

namespace Relay\Domain;

/**
 * Generated agent avatars: a glossy "3D" orb on a soft mesh gradient, unique per seed.
 * Deterministic (same seed → same picture), ~1.5 KB SVG, cached forever by the browser.
 */
final class Avatar
{
    /** Hand-picked palettes that sit well on the dark brand background. */
    private const PALETTES = [
        ['#21A038', '#42E3B4', '#0B3D2E'], ['#2FC8E8', '#7B61FF', '#14123A'], ['#42E3B4', '#2FC8E8', '#06303A'],
        ['#7B61FF', '#E25CFF', '#1E0F3D'], ['#FFB547', '#FF5C7A', '#3A1020'], ['#00D1FF', '#21A038', '#032A33'],
        ['#B4FF6B', '#21A038', '#122A0A'], ['#FF7A59', '#FFD36B', '#3A1A0A'], ['#5C8DFF', '#42E3B4', '#0C1A3D'],
        ['#E25CFF', '#2FC8E8', '#24093A'], ['#9DFFCF', '#7B61FF', '#101A2A'], ['#FF5C7A', '#7B61FF', '#2A0A1E'],
    ];

    public static function svg(string $seed, int $size = 96): string
    {
        $h = hash('sha256', $seed);
        $n = static fn(int $i, int $mod) => hexdec(substr($h, $i * 2, 2)) % $mod;
        [$a, $b, $bg] = self::PALETTES[$n(0, count(self::PALETTES))];
        $id = 'a' . substr($h, 0, 6);
        $angle = $n(1, 360);
        $bx = 20 + $n(2, 60);
        $by = 20 + $n(3, 60);
        $ox = 38 + $n(4, 24);          // orb centre
        $oy = 40 + $n(5, 22);
        $r = 22 + $n(6, 10);
        $shape = $n(7, 3);
        $ring = $n(8, 2) === 1;
        $rot = $n(9, 180);

        $orb = match ($shape) {
            0 => "<circle cx=\"$ox\" cy=\"$oy\" r=\"$r\" fill=\"url(#{$id}o)\"/>",
            1 => sprintf('<rect x="%d" y="%d" width="%d" height="%d" rx="%d" transform="rotate(%d %d %d)" fill="url(#%so)"/>', $ox - $r, $oy - $r, $r * 2, $r * 2, (int) ($r * 0.55), $rot, $ox, $oy, $id),
            default => sprintf('<rect x="%d" y="%d" width="%d" height="%d" rx="%d" transform="rotate(%d %d %d)" fill="url(#%so)"/>', $ox - (int) ($r * 1.15), $oy - (int) ($r * 0.62), (int) ($r * 2.3), (int) ($r * 1.24), (int) ($r * 0.62), -35 + $rot % 70, $ox, $oy, $id),
        };
        $ringSvg = $ring
            ? sprintf('<ellipse cx="%d" cy="%d" rx="%d" ry="%d" fill="none" stroke="%s" stroke-opacity=".55" stroke-width="2.2" transform="rotate(%d %d %d)"/>', $ox, $oy, $r + 12, (int) ($r * 0.38), $b, -18 - $n(10, 30), $ox, $oy)
            : '';

        $sy = $oy + $r + 8;
        $hx = $ox - (int) ($r * 0.38);
        $hy = $oy - (int) ($r * 0.42);
        $hrx = (int) ($r * 0.32);
        $hry = (int) ($r * 0.18);

        return <<<SVG
<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 100 100" width="$size" height="$size">
<defs>
<linearGradient id="{$id}g" gradientTransform="rotate($angle .5 .5)"><stop offset="0" stop-color="$bg"/><stop offset="1" stop-color="#05070B"/></linearGradient>
<radialGradient id="{$id}b" cx="$bx%" cy="$by%" r="70%"><stop offset="0" stop-color="$a" stop-opacity=".75"/><stop offset="1" stop-color="$a" stop-opacity="0"/></radialGradient>
<radialGradient id="{$id}o" cx="35%" cy="30%" r="75%"><stop offset="0" stop-color="#fff" stop-opacity=".95"/><stop offset=".18" stop-color="$a"/><stop offset=".7" stop-color="$b"/><stop offset="1" stop-color="$bg"/></radialGradient>
<filter id="{$id}s" x="-30%" y="-30%" width="160%" height="160%"><feGaussianBlur stdDeviation="5"/></filter>
</defs>
<rect width="100" height="100" fill="url(#{$id}g)"/>
<rect width="100" height="100" fill="url(#{$id}b)"/>
<ellipse cx="$ox" cy="$sy" rx="$r" ry="5" fill="#000" opacity=".45" filter="url(#{$id}s)"/>
$orb
$ringSvg
<ellipse cx="$hx" cy="$hy" rx="$hrx" ry="$hry" fill="#fff" opacity=".5" transform="rotate(-30 $hx $hy)"/>
</svg>
SVG;
    }
}
