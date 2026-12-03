<?php
declare(strict_types=1);

namespace Relay\Domain;

use Relay\Core\Config;
use Relay\Core\DB;
use Relay\Core\Settings;

/**
 * Consent to personal-data processing (152-FZ art. 9, a separate document since 01.09.2025).
 * Before the first ticket a customer accepts the consent document; every acceptance is logged with the
 * document version, channel and evidence. /revoke withdraws it; data is erased 30 days later (art. 21 p. 5).
 */
final class Consent
{
    /** Bump when the consent text changes materially — customers will be asked again. */
    public const VERSION = '2026-12-03';
    /** Correspondence is kept for this long after the last message, then erased automatically. */
    public const RETENTION_YEARS = 3;

    public static function required(): bool
    {
        return Settings::bool('legal.consent_required', true);
    }

    public static function has(array $contact): bool
    {
        return !self::required() || ($contact['consent_version'] ?? null) === self::version();
    }

    public static function version(): string
    {
        return (string) Settings::get('legal.version', self::VERSION) ?: self::VERSION;
    }

    public static function give(array $contact, string $evidence, ?string $ip = null, ?string $ua = null): array
    {
        DB::insert('consents', [
            'contact_id' => $contact['id'],
            'doc'        => 'pd',
            'version'    => self::version(),
            'channel'    => $contact['channel'],
            'ip'         => $ip,
            'user_agent' => $ua !== null ? mb_substr($ua, 0, 255) : null,
            'evidence'   => mb_substr($evidence, 0, 255),
        ]);
        Contacts::update((int) $contact['id'], ['consent_version' => self::version()]);
        $contact['consent_version'] = self::version();
        return $contact;
    }

    public static function revoke(array $contact): void
    {
        DB::q('UPDATE consents SET revoked_at = NOW() WHERE contact_id = ? AND revoked_at IS NULL', [$contact['id']]);
        Contacts::update((int) $contact['id'], ['consent_version' => null, 'pending_text' => null, 'pending_attachments' => null, 'mode' => 'human', 'awaiting' => null]);
        DB::q('DELETE FROM ai_turns WHERE contact_id = ?', [$contact['id']]);
        foreach (DB::all("SELECT * FROM tickets WHERE contact_id = ? AND status <> 'closed'", [$contact['id']]) as $t) {
            Tickets::close($t, null, false);
        }
    }

    /** Erases contacts who withdrew consent more than 30 days ago (messages and tickets cascade). */
    public static function purge(): int
    {
        $ids = DB::all(
            'SELECT c.id FROM contacts c
              WHERE c.consent_version IS NULL
                AND EXISTS (SELECT 1 FROM consents s WHERE s.contact_id = c.id AND s.revoked_at < NOW() - INTERVAL 30 DAY)
                AND NOT EXISTS (SELECT 1 FROM consents s WHERE s.contact_id = c.id AND s.revoked_at IS NULL)'
        );
        // Retention limit from the policy: 3 years after the last message.
        $stale = DB::all(
            "SELECT c.id FROM contacts c
              WHERE NOT EXISTS (SELECT 1 FROM tickets t WHERE t.contact_id = c.id AND (t.status <> 'closed' OR t.last_message_at > NOW() - INTERVAL " . self::RETENTION_YEARS . " YEAR))
                AND COALESCE(c.last_seen_at, c.created_at) < NOW() - INTERVAL " . self::RETENTION_YEARS . " YEAR"
        );
        foreach (array_merge($ids, $stale) as $r) {
            DB::q('DELETE FROM contacts WHERE id = ?', [$r['id']]);
        }
        return count($ids) + count($stale);
    }

    public static function lastFor(int $contactId): ?array
    {
        return DB::row('SELECT * FROM consents WHERE contact_id = ? ORDER BY id DESC LIMIT 1', [$contactId]);
    }

    public static function links(): array
    {
        return [
            'consent' => Config::url('legal/consent'),
            'privacy' => Config::url('legal/privacy'),
            'offer'   => Config::url('legal/offer'),
        ];
    }

    /** Operator details used in all legal documents (editable in the panel → Settings → Legal). */
    public static function operator(): array
    {
        return [
            'name'     => (string) Settings::get('legal.operator', 'Суслов Д. В.'),
            'short'    => (string) Settings::get('legal.operator_short', 'Суслов Д. В.'),
            'status'   => (string) Settings::get('legal.status', 'физическое лицо'),
            'inn'      => (string) Settings::get('legal.inn', '253813304625'),
            'email'    => (string) Settings::get('legal.email', 'hello@rxdyon.tech'),
            'telegram' => (string) Settings::get('legal.telegram', '@rxdyon'),
            'site'     => (string) Settings::get('legal.site', 'https://rxdyon.tech'),
            'city'     => (string) Settings::get('legal.city', 'г. Владивосток'),
            'server'   => (string) Settings::get('legal.server', 'Российская Федерация'),
            'version'  => self::version(),
        ];
    }
}
