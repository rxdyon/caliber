<?php
declare(strict_types=1);

use Relay\Core\Config;

function e(mixed $v): string
{
    return htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function url(string $p = ''): string
{
    return Config::path($p);
}

function asset(string $p): string
{
    $f = APP_ROOT . '/public/assets/' . $p;
    static $v = [];
    // mtime + size is enough to bust caches and costs one stat() instead of hashing the file
    $v[$p] ??= ($st = @stat($f)) ? '?v=' . base_convert((string) ($st['mtime'] ^ $st['size']), 10, 36) : '';
    return Config::path('assets/' . $p) . $v[$p];
}

function t(string $key, array $vars = [], ?string $lang = null): string
{
    return Relay\Bot\Texts::get($key, $vars, $lang ?? 'ru');
}

/** Relative time in Russian, e.g. «5 мин назад». */
function ago(?string $dt): string
{
    if (!$dt) {
        return '—';
    }
    $s = time() - strtotime($dt);
    return match (true) {
        $s < 60     => 'только что',
        $s < 3600   => intdiv($s, 60) . ' мин назад',
        $s < 86400  => intdiv($s, 3600) . ' ч назад',
        $s < 604800 => intdiv($s, 86400) . ' дн назад',
        default     => date('d.m.Y', strtotime($dt)),
    };
}

function human_minutes(?float $min): string
{
    if ($min === null) {
        return '—';
    }
    return $min < 1 ? '< 1 мин' : ($min < 60 ? round($min) . ' мин' : round($min / 60, 1) . ' ч');
}

/**
 * Relay mark: a single ribbon drawing the "R" whose leg sends a signal outwards.
 * Animated version: the stroke draws itself, the gradient flows, a pulse runs along the ribbon.
 * Respects prefers-reduced-motion via CSS (.logo * { animation: none }).
 */
function logo(int $size = 32, bool $animated = true, string $class = 'logo'): string
{
    static $n = 0;
    $id = 'rl' . (++$n);
    $path = 'M21 47V25.5A9.5 9.5 0 0 1 30.5 16H35a8.5 8.5 0 0 1 0 17h-5.5L44 47.5';
    $anim = $animated ? <<<SVG
      <animateTransform attributeName="gradientTransform" type="rotate" from="0 32 32" to="360 32 32" dur="9s" repeatCount="indefinite"/>
SVG : '';
    $pulse = $animated ? <<<SVG
  <circle r="2.6" fill="#fff" class="logo__pulse"><animateMotion dur="3.2s" repeatCount="indefinite" keyPoints="0;1" keyTimes="0;1" calcMode="spline" keySplines=".6 0 .3 1" path="$path"/></circle>
  <path class="logo__wave" d="M48.5 41.5a8 8 0 0 1 0 11.5" stroke="url(#{$id}g)" stroke-width="2.6" stroke-linecap="round"/>
  <path class="logo__wave logo__wave--2" d="M52.5 37.5a13.5 13.5 0 0 1 0 19.5" stroke="url(#{$id}g)" stroke-width="2.2" stroke-linecap="round" opacity=".55"/>
SVG : '';
    return <<<SVG
<svg xmlns="http://www.w3.org/2000/svg" class="$class" width="$size" height="$size" viewBox="0 0 64 64" fill="none" aria-hidden="true">
  <defs>
    <linearGradient id="{$id}g" x1="6" y1="6" x2="58" y2="58" gradientUnits="userSpaceOnUse">
      <stop stop-color="#21A038"/><stop offset=".35" stop-color="#42E3B4"/><stop offset=".68" stop-color="#2FC8E8"/><stop offset="1" stop-color="#7B61FF"/>
$anim
    </linearGradient>
    <radialGradient id="{$id}b" cx="30%" cy="20%" r="90%"><stop stop-color="#16202A"/><stop offset="1" stop-color="#07090D"/></radialGradient>
  </defs>
  <rect x="1" y="1" width="62" height="62" rx="19" fill="url(#{$id}b)"/>
  <rect x="1.5" y="1.5" width="61" height="61" rx="18.5" stroke="url(#{$id}g)" stroke-opacity=".35"/>
  <path class="logo__ribbon" d="$path" stroke="url(#{$id}g)" stroke-width="6.2" stroke-linecap="round" stroke-linejoin="round" pathLength="100"/>
$pulse
</svg>
SVG;
}

/** Russian plural: plural(5, 'тикет', 'тикета', 'тикетов'). */
function plural(int $n, string $one, string $few, string $many): string
{
    $n = abs($n) % 100;
    $d = $n % 10;
    return $n > 10 && $n < 20 ? $many : ($d === 1 ? $one : ($d >= 2 && $d <= 4 ? $few : $many));
}

/** Inline stroke icon (24×24, currentColor) for the panel. */
function icon(string $name, int $size = 20): string
{
    static $p = [
        'home'     => '<path d="M3 10.5 12 3l9 7.5V20a1 1 0 0 1-1 1h-5v-6H9v6H4a1 1 0 0 1-1-1z"/>',
        'inbox'    => '<path d="M3 13h5l1.5 3h5L16 13h5"/><path d="M5.5 5h13L21 13v6a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1v-6z"/>',
        'macros'   => '<rect x="4" y="3" width="16" height="18" rx="3"/><path d="M8 8h8M8 12h8M8 16h5"/>',
        'flow'     => '<circle cx="6" cy="6" r="2.5"/><circle cx="18" cy="6" r="2.5"/><circle cx="12" cy="18" r="2.5"/><path d="M6 8.5v2a3 3 0 0 0 3 3h6a3 3 0 0 0 3-3v-2M12 13.5v2"/>',
        'projects' => '<rect x="3" y="3" width="7.5" height="7.5" rx="2"/><rect x="13.5" y="3" width="7.5" height="7.5" rx="2"/><rect x="3" y="13.5" width="7.5" height="7.5" rx="2"/><path d="M17.25 13.5v7.5M13.5 17.25H21"/>',
        'team'     => '<circle cx="9" cy="8" r="3.5"/><path d="M2.5 20a6.5 6.5 0 0 1 13 0"/><path d="M16 4.5a3.5 3.5 0 0 1 0 7M18 14a6 6 0 0 1 3.5 6"/>',
        'send'     => '<path d="M21 3 3 10.5l7 2.5 2.5 7z"/><path d="m10 13 4.5-4.5"/>',
        'settings' => '<circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.7 1.7 0 0 0 .3 1.8l.1.1a2 2 0 1 1-2.8 2.8l-.1-.1a1.7 1.7 0 0 0-1.8-.3 1.7 1.7 0 0 0-1 1.5V21a2 2 0 1 1-4 0v-.1a1.7 1.7 0 0 0-1.1-1.5 1.7 1.7 0 0 0-1.8.3l-.1.1a2 2 0 1 1-2.8-2.8l.1-.1a1.7 1.7 0 0 0 .3-1.8 1.7 1.7 0 0 0-1.5-1H3a2 2 0 1 1 0-4h.1a1.7 1.7 0 0 0 1.5-1.1 1.7 1.7 0 0 0-.3-1.8l-.1-.1a2 2 0 1 1 2.8-2.8l.1.1a1.7 1.7 0 0 0 1.8.3H9a1.7 1.7 0 0 0 1-1.5V3a2 2 0 1 1 4 0v.1a1.7 1.7 0 0 0 1 1.5 1.7 1.7 0 0 0 1.8-.3l.1-.1a2 2 0 1 1 2.8 2.8l-.1.1a1.7 1.7 0 0 0-.3 1.8V9a1.7 1.7 0 0 0 1.5 1H21a2 2 0 1 1 0 4h-.1a1.7 1.7 0 0 0-1.5 1z"/>',
        'log'      => '<path d="M4 6h16M4 12h16M4 18h10"/>',
        'search'   => '<circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/>',
        'moon'     => '<path d="M20 14.5A8 8 0 1 1 9.5 4 6.5 6.5 0 0 0 20 14.5z"/>',
        'sun'      => '<circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M2 12h2M20 12h2M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4"/>',
        'logout'   => '<path d="M15 4h3a2 2 0 0 1 2 2v12a2 2 0 0 1-2 2h-3M10 17l-5-5 5-5M5 12h11"/>',
        'back'     => '<path d="m15 6-6 6 6 6"/>',
        'bolt'     => '<path d="M13 2 4 14h7l-1 8 9-12h-7z"/>',
        'user'     => '<circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/>',
        'panel'    => '<rect x="3" y="4" width="18" height="16" rx="3"/><path d="M15 4v16"/>',
        'status'   => '<path d="M3 12h4l3-8 4 16 3-8h4"/>',
    ];
    return '<svg class="ic" width="' . $size . '" height="' . $size . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . ($p[$name] ?? '') . '</svg>';
}
