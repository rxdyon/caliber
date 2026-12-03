<?php
declare(strict_types=1);

namespace Relay\Core;

use PDO;
use PDOStatement;

final class DB
{
    private static ?PDO $pdo = null;

    public static function pdo(): PDO
    {
        if (self::$pdo === null) {
            $dsn = sprintf(
                'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
                Config::get('db.host', '127.0.0.1'),
                (int) Config::get('db.port', 3306),
                Config::get('db.name', 'relay')
            );
            self::$pdo = new PDO($dsn, (string) Config::get('db.user', 'relay'), (string) Config::get('db.pass', ''), [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
            ]);
            self::$pdo->exec("SET time_zone = '" . date('P') . "', sql_mode = 'STRICT_TRANS_TABLES,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO'");
        }
        return self::$pdo;
    }

    public static function reset(): void
    {
        self::$pdo = null;
    }

    public static function q(string $sql, array $args = []): PDOStatement
    {
        try {
            $st = self::pdo()->prepare($sql);
            $st->execute($args);
            return $st;
        } catch (\PDOException $e) {
            // Long-running daemons: the server closed an idle connection. Reconnect once and retry.
            if (self::$pdo !== null && !self::$pdo->inTransaction() && preg_match('~gone away|Lost connection|2006|2013~i', $e->getMessage())) {
                self::reset();
                $st = self::pdo()->prepare($sql);
                $st->execute($args);
                return $st;
            }
            throw $e;
        }
    }

    public static function row(string $sql, array $args = []): ?array
    {
        $r = self::q($sql, $args)->fetch();
        return $r === false ? null : $r;
    }

    public static function all(string $sql, array $args = []): array
    {
        return self::q($sql, $args)->fetchAll();
    }

    public static function val(string $sql, array $args = []): mixed
    {
        $v = self::q($sql, $args)->fetchColumn();
        return $v === false ? null : $v;
    }

    public static function insert(string $table, array $data): int
    {
        $cols = array_keys($data);
        $sql = sprintf(
            'INSERT INTO `%s` (`%s`) VALUES (%s)',
            $table,
            implode('`,`', $cols),
            implode(',', array_fill(0, count($cols), '?'))
        );
        self::q($sql, array_values($data));
        return (int) self::pdo()->lastInsertId();
    }

    public static function update(string $table, array $data, string $where, array $args = []): int
    {
        $set = implode(',', array_map(static fn($c) => "`$c` = ?", array_keys($data)));
        return self::q("UPDATE `$table` SET $set WHERE $where", [...array_values($data), ...$args])->rowCount();
    }

    public static function tx(callable $fn): mixed
    {
        $pdo = self::pdo();
        $pdo->beginTransaction();
        try {
            $r = $fn();
            $pdo->commit();
            return $r;
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }
}
