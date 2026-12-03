<?php
declare(strict_types=1);
// Creates the first owner account if none exists and writes the credentials to a private file.
// Usage: php bin/create-owner.php [/root/relay-owner.txt]
require_once dirname(__DIR__) . '/src/bootstrap.php';

use Relay\Core\Audit;
use Relay\Core\DB;
use Relay\Domain\Agents;

if (DB::val("SELECT COUNT(*) FROM agents WHERE role = 'owner'")) {
    echo "owner: already exists\n";
    exit(0);
}
$file = $argv[1] ?? (APP_ROOT . '/storage/owner.txt');
$password = rtrim(strtr(base64_encode(random_bytes(15)), '+/', 'Kx'), '=');
$owner = Agents::create('Дмитрий', 'owner', 'owner', $password);
Audit::log((int) $owner['id'], 'owner_created', 'cli');
$old = umask(0077);
file_put_contents($file, "Relay panel: " . \Relay\Core\Config::url('panel/login') . "\nlogin: owner\npassword: $password\n");
umask($old);
chmod($file, 0600);
echo "owner: created, credentials saved to $file\n";
