<?php
declare(strict_types=1);
// Applies migrations/*.sql in order and remembers them in schema_migrations.
require_once dirname(__DIR__) . '/src/bootstrap.php';

use Relay\Core\DB;

DB::q('CREATE TABLE IF NOT EXISTS schema_migrations (name VARCHAR(120) PRIMARY KEY, applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB');
$done = array_column(DB::all('SELECT name FROM schema_migrations'), 'name');
$files = glob(APP_ROOT . '/migrations/*.sql') ?: [];
sort($files);
$applied = 0;
foreach ($files as $file) {
    $name = basename($file);
    if (in_array($name, $done, true)) {
        continue;
    }
    $sql = preg_replace('/^\s*--.*$/m', '', (string) file_get_contents($file));
    foreach (array_filter(array_map('trim', explode(";\n", $sql))) as $statement) {
        DB::pdo()->exec($statement);
    }
    DB::insert('schema_migrations', ['name' => $name]);
    echo "applied $name\n";
    $applied++;
}
echo $applied ? "migrations: $applied applied\n" : "migrations: up to date\n";

// Built-in reply templates (only missing ones are added; edited templates are never overwritten).
if (DB::val("SHOW COLUMNS FROM macros LIKE 'shortcut'")) {
    $n = \Relay\Domain\Macros::seed();
    if ($n) {
        echo "templates: $n added\n";
    }
}
