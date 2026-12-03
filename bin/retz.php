<?php
declare(strict_types=1);
// One-off: moves every stored DATETIME from one timezone to another (DATETIME has no zone, the app writes local time).
// Usage: php bin/retz.php Asia/Vladivostok Europe/Moscow  — then set 'timezone' in config.php to the new zone.
require_once dirname(__DIR__) . '/src/bootstrap.php';

use Relay\Core\DB;

[$from, $to] = [$argv[1] ?? '', $argv[2] ?? ''];
if (!in_array($from, timezone_identifiers_list(), true) || !in_array($to, timezone_identifiers_list(), true)) {
    fwrite(STDERR, "usage: php bin/retz.php <from-zone> <to-zone>\n");
    exit(1);
}
$now = new DateTimeImmutable('now');
$diff = (new DateTimeZone($to))->getOffset($now) - (new DateTimeZone($from))->getOffset($now);
if ($diff === 0) {
    exit("nothing to do\n");
}
$cols = DB::all("SELECT TABLE_NAME t, COLUMN_NAME c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND DATA_TYPE = 'datetime'");
DB::pdo()->beginTransaction();
foreach ($cols as $r) {
    DB::q("UPDATE `{$r['t']}` SET `{$r['c']}` = `{$r['c']}` + INTERVAL ? SECOND WHERE `{$r['c']}` IS NOT NULL", [$diff]);
}
DB::pdo()->commit();
printf("shifted %d columns by %+d h\n", count($cols), intdiv($diff, 3600));
