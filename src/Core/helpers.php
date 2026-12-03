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
