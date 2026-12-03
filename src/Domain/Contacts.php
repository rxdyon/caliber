<?php
declare(strict_types=1);

namespace Relay\Domain;

use Relay\Core\DB;

final class Contacts
{
    /** Finds or creates the contact for a channel user and refreshes the profile. */
    public static function resolve(string $channel, string $externalId, string $name, ?string $username = null, ?string $lang = null): array
    {
        $name = mb_substr(trim($name) ?: $externalId, 0, 120);
        $lang = ($lang !== null && str_starts_with($lang, 'en')) ? 'en' : 'ru';
        DB::q(
            'INSERT INTO contacts (channel, external_id, name, username, lang, last_seen_at)
             VALUES (?, ?, ?, ?, ?, NOW())
             ON DUPLICATE KEY UPDATE name = VALUES(name), username = VALUES(username), last_seen_at = NOW(), is_blocked = 0',
            [$channel, $externalId, $name, $username, $lang]
        );
        return DB::row('SELECT * FROM contacts WHERE channel = ? AND external_id = ?', [$channel, $externalId]);
    }

    public static function find(int $id): ?array
    {
        return DB::row('SELECT * FROM contacts WHERE id = ?', [$id]);
    }

    public static function update(int $id, array $data): void
    {
        DB::update('contacts', $data, 'id = ?', [$id]);
    }

    public static function isBanned(array $c): bool
    {
        return $c['banned_until'] !== null && strtotime($c['banned_until']) > time();
    }

    public static function displayName(array $c): string
    {
        return $c['name'] . ($c['username'] ? ' (@' . $c['username'] . ')' : '');
    }

    public static function profileUrl(array $c): ?string
    {
        return match ($c['channel']) {
            'telegram' => $c['username'] ? 'https://t.me/' . $c['username'] : 'tg://user?id=' . $c['external_id'],
            'vk'       => 'https://vk.com/id' . $c['external_id'],
            default    => null,
        };
    }
}
