<?php
declare(strict_types=1);

namespace Relay\Http;

use Relay\Bot\CustomerBot;
use Relay\Bot\WebChat;
use Relay\Core\Config;
use Relay\Core\DB;
use Relay\Core\RateLimit;
use Relay\Core\Request;
use Relay\Core\Response;
use Relay\Domain\Consent;
use Relay\Domain\Contacts;
use Relay\Domain\Tickets;

/** Web chat widget on the landing page. The visitor is identified by a signed cookie. */
final class WebApi
{
    private const COOKIE = 'relay_visitor';

    public static function send(): void
    {
        $in = Request::json();
        $text = trim((string) ($in['text'] ?? ''));
        $name = trim((string) ($in['name'] ?? ''));
        if ($text === '' || mb_strlen($text) > 2000) {
            Response::json(['error' => 'Напишите сообщение до 2000 символов'], 422);
            return;
        }
        if (!RateLimit::hit('web-ip:' . Request::ip(), 30, 600)) {
            Response::json(['error' => 'Слишком много сообщений, попробуйте позже'], 429);
            return;
        }
        $visitor = self::visitor(true);
        $contact = Contacts::resolve('web', $visitor, $name !== '' ? mb_substr($name, 0, 60) : 'Гость сайта', null, (string) ($in['lang'] ?? 'ru'));
        if (!Consent::has($contact)) {
            if (empty($in['consent'])) {
                Response::json(['error' => 'Отметьте согласие на обработку персональных данных', 'need_consent' => true], 428);
                return;
            }
            $contact = Consent::give($contact, 'web checkbox «Я даю согласие на обработку персональных данных» v' . Consent::version(), Request::ip(), (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''));
        }
        CustomerBot::handle($contact, $text);
        $ticket = Tickets::activeFor((int) $contact['id']);
        Response::json([
            'ticket' => $ticket['public_id'] ?? null,
            'notes'  => WebChat::drain(),
            'messages' => $ticket ? self::publicMessages((int) $ticket['id'], 0) : [],
        ]);
    }

    public static function poll(): void
    {
        $visitor = self::visitor(false);
        $after = max(0, (int) ($_GET['after'] ?? 0));
        if ($visitor === null) {
            Response::json(['messages' => []]);
            return;
        }
        $contact = DB::row("SELECT * FROM contacts WHERE channel = 'web' AND external_id = ?", [$visitor]);
        $ticket = $contact ? DB::row('SELECT * FROM tickets WHERE contact_id = ? ORDER BY id DESC LIMIT 1', [$contact['id']]) : null;
        Response::json([
            'ticket'   => $ticket['public_id'] ?? null,
            'status'   => $ticket['status'] ?? null,
            'consent'  => $contact ? Consent::has($contact) : false,
            'messages' => $ticket ? self::publicMessages((int) $ticket['id'], $after) : [],
        ]);
    }

    private static function publicMessages(int $ticketId, int $after): array
    {
        return array_map(static fn($m) => [
            'id'     => (int) $m['id'],
            'from'   => $m['author'] === 'contact' ? 'me' : 'support',
            'name'   => $m['author'] === 'agent' ? $m['agent_name'] . ($m['agent_number'] ? ' · #' . str_pad((string) $m['agent_number'], 3, '0', STR_PAD_LEFT) : '') : null,
            'avatar' => $m['author'] === 'agent' && $m['agent_seed'] ? Config::url('a/' . $m['agent_seed'] . '.svg') : null,
            'text'   => $m['body'],
            'time'   => date('H:i', strtotime($m['created_at'])),
        ], array_values(array_filter(
            Tickets::messages($ticketId, $after),
            static fn($m) => !$m['is_internal'] && in_array($m['author'], ['contact', 'agent', 'ai'], true)
        )));
    }

    /** Visitor id = random id + HMAC, so it cannot be guessed or forged. */
    private static function visitor(bool $create): ?string
    {
        $key = (string) Config::get('app.key', 'dev');
        $raw = (string) ($_COOKIE[self::COOKIE] ?? '');
        if (preg_match('/^([a-f0-9]{24})\.([a-f0-9]{16})$/', $raw, $m) && hash_equals(substr(hash_hmac('sha256', $m[1], $key), 0, 16), $m[2])) {
            return $m[1];
        }
        if (!$create) {
            return null;
        }
        $id = bin2hex(random_bytes(12));
        setcookie(self::COOKIE, $id . '.' . substr(hash_hmac('sha256', $id, $key), 0, 16), [
            'expires'  => time() + 86400 * 180,
            'path'     => Config::path(''),
            'secure'   => str_starts_with((string) Config::get('app.url', ''), 'https://'),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        return $id;
    }
}
