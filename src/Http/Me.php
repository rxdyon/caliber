<?php
declare(strict_types=1);

namespace Relay\Http;

use Relay\Core\Config;
use Relay\Core\DB;
use Relay\Core\RateLimit;
use Relay\Core\Request;
use Relay\Core\Response;
use Relay\Core\Settings;
use Relay\Core\View;
use Relay\Domain\Consent;
use Relay\Domain\CustomerAuth;
use Relay\Domain\Tickets;

/**
 * Customer cabinet: sign in with Telegram or VK, see all requests, reply from the browser.
 * A reply from the site lands in the same ticket and the agent's answer arrives both here and in the messenger.
 */
final class Me
{
    public static function page(): void
    {
        header('Cache-Control: no-store');
        $contact = CustomerAuth::current();
        $tickets = $contact ? DB::all('SELECT * FROM tickets WHERE contact_id = ? ORDER BY id DESC LIMIT 30', [$contact['id']]) : [];
        $open = null;
        if ($contact) {
            $want = (string) ($_GET['t'] ?? '');
            foreach ($tickets as $t) {
                if ($want !== '' ? $t['public_id'] === $want : $t['status'] !== 'closed') {
                    $open = $t;
                    break;
                }
            }
            $open ??= $tickets[0] ?? null;
        }
        $new = !$open || !empty($_GET['new']);
        $owner = $open && !$new && !empty($open['assignee_id']) ? \Relay\Domain\Agents::find((int) $open['assignee_id']) : null;
        foreach ($tickets as &$t) {
            $t['last'] = (string) DB::val("SELECT LEFT(body, 90) FROM messages WHERE ticket_id = ? AND is_internal = 0 AND author IN ('contact', 'agent', 'ai') ORDER BY id DESC LIMIT 1", [$t['id']]);
            $t['unread'] = (int) DB::val("SELECT COUNT(*) FROM messages WHERE ticket_id = ? AND is_internal = 0 AND author IN ('agent', 'ai') AND id > COALESCE((SELECT MAX(id) FROM messages WHERE ticket_id = ? AND author = 'contact'), 0)", [$t['id'], $t['id']]);
        }
        unset($t);
        Response::html(View::render('me/page', [
            'brand'    => (string) Settings::get('brand.name', 'Relay'),
            'hours'    => (string) Settings::get('support.hours', 'Ежедневно 10:00–22:00 (МСК)'),
            'contact'  => $contact,
            'tickets'  => $tickets,
            'open'     => $open,
            'new'      => $new,
            'owner'    => $owner,
            'pick'     => isset($_GET['t']) || !empty($_GET['new']),
            'messages' => $open ? self::thread((int) $open['id']) : [],
            'consent'  => $contact ? Consent::has($contact) : false,
            'legal'    => Consent::links(),
            'csrf'     => self::csrf(),
        ]));
    }

    public static function login(): void
    {
        if (!RateLimit::hit('me-login:' . Request::ip(), 20, 600)) {
            Response::json(['error' => 'Слишком много попыток, подождите пару минут'], 429);
            return;
        }
        $r = CustomerAuth::start(Request::ip(), (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''));
        if (!$r['links']) {
            Response::json(['error' => 'Вход через мессенджеры ещё не настроен'], 503);
            return;
        }
        Response::json($r);
    }

    public static function poll(): void
    {
        $state = CustomerAuth::poll((string) ($_GET['k'] ?? ''));
        if (is_int($state)) {
            CustomerAuth::open($state, Request::ip(), (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''));
            Response::json(['state' => 'ok']);
            return;
        }
        Response::json(['state' => $state]);
    }

    public static function logout(): void
    {
        if (self::checkCsrf()) {
            CustomerAuth::logout(!empty($_POST['all']));
        }
        Response::redirect('me');
    }

    /** Reply from the browser: into the open ticket, or a new request. */
    public static function send(): void
    {
        $contact = CustomerAuth::current();
        $text = trim((string) ($_POST['text'] ?? ''));
        if (!$contact || !self::checkCsrf()) {
            Response::redirect('me');
            return;
        }
        $json = ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'fetch';
        $fail = static function (string $msg) use ($json) {
            $json ? Response::json(['error' => $msg], 422) : Response::redirect('me', $msg);
        };
        if ($text === '' || mb_strlen($text) > 4000 || !RateLimit::hit('me-send:' . $contact['id'], 20, 300)) {
            $fail($text === '' ? 'Сообщение пустое' : 'Слишком часто — подождите минуту');
            return;
        }
        if (!Consent::has($contact)) {
            if (empty($_POST['consent'])) {
                $fail('Отметьте согласие на обработку персональных данных');
                return;
            }
            $contact = Consent::give($contact, 'web cabinet checkbox v' . Consent::version(), Request::ip(), (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''));
        }
        $ticket = null;
        if (!empty($_POST['ticket'])) {
            $ticket = Tickets::findByPublicId((string) $_POST['ticket']);
            if ($ticket && (int) $ticket['contact_id'] !== (int) $contact['id']) {
                $ticket = null;
            }
        }
        if (empty($_POST['new'])) {
            $ticket ??= Tickets::activeFor((int) $contact['id']);
        }
        $created = false;
        if ($ticket) {
            Tickets::addCustomerMessage($ticket, $contact, $text, 'web');
        } else {
            $cat = in_array($_POST['category'] ?? '', Tickets::CATEGORIES, true) ? $_POST['category'] : 'question';
            $ticket = Tickets::create($contact, $cat, $text, 'web');
            $created = true;
        }
        if ($json) {
            $after = max(0, (int) ($_POST['after'] ?? 0));
            Response::json(['ok' => true, 'ticket' => $ticket['public_id'], 'created' => $created, 'url' => Config::url('me?t=' . $ticket['public_id']), 'messages' => self::thread((int) $ticket['id'], $after)]);
            return;
        }
        Response::redirect('me?t=' . $ticket['public_id'] . '#end');
    }

    /** Star rating of a closed request from the cabinet. */
    /** The customer ends their dialog from the cabinet. */
    public static function end(): void
    {
        $contact = CustomerAuth::current();
        $t = $contact && self::checkCsrf() ? Tickets::findByPublicId((string) ($_POST['ticket'] ?? '')) : null;
        if ($t && (int) $t['contact_id'] === (int) $contact['id'] && $t['status'] !== 'closed') {
            Tickets::endByCustomer($t, $contact);
        }
        Response::redirect('me?t=' . rawurlencode((string) ($t['public_id'] ?? '')), $t ? 'Диалог завершён — оцените, пожалуйста, ответ' : null);
    }

    public static function rate(): void
    {
        $contact = CustomerAuth::current();
        $t = $contact && self::checkCsrf() ? Tickets::findByPublicId((string) ($_POST['ticket'] ?? '')) : null;
        $ok = $t && (int) $t['contact_id'] === (int) $contact['id'] && Tickets::rate($t, (int) ($_POST['score'] ?? 0));
        Response::json(['ok' => (bool) $ok], $ok ? 200 : 422);
    }

    /** Live updates for the open thread. */
    public static function thread(int $ticketId, int $after = 0): array
    {
        return array_map(static fn($m) => [
            'id'     => (int) $m['id'],
            'me'     => $m['author'] === 'contact',
            'name'   => $m['author'] === 'agent' ? $m['agent_name'] . ($m['agent_number'] ? ' · #' . str_pad((string) $m['agent_number'], 3, '0', STR_PAD_LEFT) : '') : ($m['author'] === 'ai' ? 'ИИ-помощник' : null),
            'avatar' => $m['author'] === 'agent' && $m['agent_seed'] ? Config::url('a/' . $m['agent_seed'] . '.svg') : null,
            'text'   => $m['body'],
            'via'    => $m['via'],
            'time'   => date('H:i', strtotime($m['created_at'])),
            'ts'     => strtotime($m['created_at']),
        ], array_values(array_filter(
            Tickets::messages($ticketId, $after),
            static fn($m) => !$m['is_internal'] && in_array($m['author'], ['contact', 'agent', 'ai'], true)
        )));
    }

    public static function updates(): void
    {
        $contact = CustomerAuth::current();
        $t = $contact ? Tickets::findByPublicId((string) ($_GET['t'] ?? '')) : null;
        if (!$t || (int) $t['contact_id'] !== (int) $contact['id']) {
            Response::json(['messages' => []]);
            return;
        }
        Response::json(['status' => $t['status'], 'rating' => $t['rating'] !== null ? (int) $t['rating'] : null, 'messages' => self::thread((int) $t['id'], max(0, (int) ($_GET['after'] ?? 0)))]);
    }

    private static function csrf(): string
    {
        $raw = (string) ($_COOKIE[CustomerAuth::COOKIE] ?? 'anon');
        return substr(hash_hmac('sha256', 'me|' . $raw, (string) Config::get('app.key', 'dev')), 0, 32);
    }

    private static function checkCsrf(): bool
    {
        return hash_equals(self::csrf(), (string) ($_POST['_csrf'] ?? ''));
    }
}
