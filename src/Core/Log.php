<?php
declare(strict_types=1);

namespace Relay\Core;

final class Log
{
    public static function write(string $level, string $msg): void
    {
        $dir = APP_ROOT . '/storage/logs';
        if (!is_dir($dir)) {
            @mkdir($dir, 0770, true);
        }
        // never let bot tokens or API keys reach the log files
        $msg = preg_replace(['~\d{8,10}:AA[\w-]{30,}~', '~vk1\.a\.[\w-]+~', '~sk-[\w-]{20,}~'], '***', $msg);
        @file_put_contents($dir . '/' . date('Y-m-d') . '.log', sprintf("[%s] %s %s\n", date('H:i:s'), $level, $msg), FILE_APPEND | LOCK_EX);
    }

    public static function info(string $m): void  { self::write('INFO', $m); }
    public static function error(string $m): void { self::write('ERROR', $m); }
}
