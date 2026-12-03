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
    return Config::path('assets/' . $p) . (is_file($f) ? '?v=' . substr(md5_file($f), 0, 8) : '');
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
