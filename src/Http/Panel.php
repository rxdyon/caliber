<?php
declare(strict_types=1);

namespace Relay\Http;

use Relay\AI\Assistant;
use Relay\Bot\TelegramBot;
use Relay\Channels\Telegram;
use Relay\Channels\Vk;
use Relay\Core\Audit;
use Relay\Core\Auth;
use Relay\Core\Config;
use Relay\Core\DB;
use Relay\Core\RateLimit;
use Relay\Core\Request;
use Relay\Core\Response;
use Relay\Core\Settings;
use Relay\Core\View;
use Relay\Domain\Agents;
use Relay\Domain\Consent;
use Relay\Domain\Contacts;
use Relay\Domain\Delivery;
use Relay\Domain\Health;
use Relay\Domain\Invites;
use Relay\Domain\Macros;
use Relay\Domain\StaffDesk;
use Relay\Domain\Stats;
use Relay\Domain\Tickets;

/** Web panel for the support team. */
final class Panel
{
    /** Guards a panel action: signed-in agent with the given rank, valid CSRF on POST. */
    private static function guard(string $role = 'agent'): ?array
    {
        $agent = Auth::agent();
        if (!$agent) {
            Request::wantsJson() ? Response::json(['error' => 'auth'], 401) : Response::redirect('panel/login');
            return null;
        }
        if (!Auth::can($role, $agent)) {
            Response::error(403);
            return null;
        }
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && !Auth::checkCsrf($_POST['_csrf'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null))) {
            Response::error(419);
            return null;
        }
        return $agent;
    }

    private static function page(string $tpl, array $vars, string $title): void
    {
        $vars += ['agent' => Auth::agent(), 'title' => $title, 'flash' => Response::flash(), 'csrf' => Auth::csrf(), 'counts' => self::counts()];
        Response::html(View::panel($tpl, $vars));
    }

    private static function counts(): array
    {
        return DB::row("SELECT SUM(status = 'open') open, SUM(status = 'pending') pending, SUM(status = 'open' AND assignee_id IS NULL) unassigned FROM tickets") ?? [];
    }

    // ── auth ────────────────────────────────────────────────────────────

    public static function loginForm(): void
    {
        if (Auth::agent()) {
            Response::redirect('panel');
            return;
        }
        Response::html(View::render('panel/login', ['csrf' => Auth::csrf(), 'error' => Response::flash()]));
    }

    public static function login(): void
    {
        if (!Auth::checkCsrf($_POST['_csrf'] ?? null)) {
            Response::redirect('panel/login', 'Обновите страницу и попробуйте снова.');
            return;
        }
        $ip = Request::ip();
        if (!RateLimit::hit('login:' . $ip, 8, 900)) {
            Response::redirect('panel/login', 'Слишком много попыток. Подождите ' . ceil(RateLimit::retryIn('login:' . $ip) / 60) . ' мин.');
            return;
        }
        if (!Auth::attempt(mb_strtolower(Request::input('login')), (string) ($_POST['password'] ?? ''), $ip)) {
            Response::redirect('panel/login', 'Неверный логин или пароль.');
            return;
        }
        Response::redirect('panel');
    }

    public static function logout(): void
    {
        if (Auth::checkCsrf($_POST['_csrf'] ?? null)) {
            Auth::logout();
        }
        Response::redirect('panel/login');
    }

    /** One-time link: set login and password (new teammate or password reset). */
    public static function setupForm(string $token): void
    {
        $invite = Invites::valid($token, 'setup');
        $agent = $invite ? Agents::find((int) $invite['agent_id']) : null;
        Response::html(View::render('panel/setup', ['token' => $token, 'agent' => $agent, 'csrf' => Auth::csrf(), 'error' => Response::flash(), 'mode' => 'setup']), $agent ? 200 : 410);
    }

    public static function setup(string $token): void
    {
        $invite = Invites::valid($token, 'setup');
        $agent = $invite ? Agents::find((int) $invite['agent_id']) : null;
        if (!$agent || !Auth::checkCsrf($_POST['_csrf'] ?? null)) {
            Response::redirect('panel/setup/' . $token, 'Ссылка устарела или форма просрочена.');
            return;
        }
        $login = mb_strtolower(Request::input('login'));
        $password = (string) ($_POST['password'] ?? '');
        if ($error = self::credentialsError($login, $password, (int) $agent['id'])) {
            Response::redirect('panel/setup/' . $token, $error);
            return;
        }
        DB::q('UPDATE agents SET login = ?, password_hash = ? WHERE id = ?', [$login, password_hash($password, PASSWORD_DEFAULT), $agent['id']]);
        Invites::consume($token, (int) $agent['id']);
        Audit::log((int) $agent['id'], 'password_set', '', Request::ip());
        Auth::login(Agents::find((int) $agent['id']));
        Response::redirect('panel', 'Готово! Добро пожаловать.');
    }

    /** Web invite (no Telegram needed): choose a name, login and password. */
    public static function joinForm(string $token): void
    {
        $invite = Invites::valid($token, 'invite');
        Response::html(View::render('panel/setup', ['token' => $token, 'invite' => $invite, 'csrf' => Auth::csrf(), 'error' => Response::flash(), 'mode' => 'join']), $invite ? 200 : 410);
    }

    public static function join(string $token): void
    {
        $invite = Invites::valid($token, 'invite');
        if (!$invite || !Auth::checkCsrf($_POST['_csrf'] ?? null)) {
            Response::redirect('panel/join/' . $token, 'Приглашение устарело.');
            return;
        }
        $name = Request::input('name');
        $login = mb_strtolower(Request::input('login'));
        $password = (string) ($_POST['password'] ?? '');
        if (mb_strlen($name) < 2) {
            Response::redirect('panel/join/' . $token, 'Укажите имя — его увидят клиенты.');
            return;
        }
        if ($error = self::credentialsError($login, $password, 0)) {
            Response::redirect('panel/join/' . $token, $error);
            return;
        }
        $agent = Agents::create($name, $invite['role'], $login, $password);
        Invites::consume($token, (int) $agent['id']);
        Audit::log((int) $agent['id'], 'invite_accepted', $invite['role'], Request::ip());
        Auth::login($agent);
        Response::redirect('panel', 'Добро пожаловать в команду!');
    }

    private static function credentialsError(string $login, string $password, int $selfId): ?string
    {
        if (!preg_match('/^[a-z0-9._-]{3,32}$/', $login)) {
            return 'Логин: 3–32 символа, латиница, цифры, точка, дефис.';
        }
        if (mb_strlen($password) < 10) {
            return 'Пароль — минимум 10 символов.';
        }
        if (DB::val('SELECT 1 FROM agents WHERE login = ? AND id <> ?', [$login, $selfId])) {
            return 'Такой логин уже занят.';
        }
        return null;
    }

    // ── dashboard & tickets ─────────────────────────────────────────────

    public static function dashboard(): void
    {
        if (!self::guard()) {
            return;
        }
        $recent = DB::all(
            "SELECT t.*, c.name contact_name, c.channel FROM tickets t JOIN contacts c ON c.id = t.contact_id
             WHERE t.status = 'open' ORDER BY t.priority DESC, t.last_message_at ASC LIMIT 6"
        );
        self::page('dashboard', ['stats' => Stats::overview(14), 'insights' => Stats::insights(28), 'pulse' => Stats::pulse(), 'queue' => $recent], 'Обзор');
    }

    /** Live dashboard counters and activity feed (polled every 5 s while the tab is visible). */
    public static function pulse(): void
    {
        if (!self::guard()) {
            return;
        }
        header('Cache-Control: no-store');
        Response::json(Stats::pulse());
    }

    /** Command palette search: tickets, contacts and macros in one cheap round trip (LIMIT-ed, indexed columns). */
    public static function search(): void
    {
        if (!self::guard()) {
            return;
        }
        $q = trim((string) ($_GET['q'] ?? ''));
        $out = ['tickets' => [], 'contacts' => [], 'macros' => []];
        if ($q !== '' && mb_strlen($q) <= 80) {
            $like = '%' . addcslashes($q, '%_\\') . '%';
            $pid = ltrim($q, '#');
            $out['tickets'] = DB::all(
                "SELECT t.id, t.public_id, t.subject, t.status, t.ai_summary, c.name contact, c.channel FROM tickets t JOIN contacts c ON c.id = t.contact_id
                 WHERE t.public_id LIKE ? OR t.subject LIKE ? OR c.name LIKE ? ORDER BY t.id DESC LIMIT 6",
                [addcslashes($pid, '%_\\') . '%', $like, $like]
            );
            $out['contacts'] = DB::all(
                "SELECT c.id, c.name, c.username, c.channel, (SELECT t.id FROM tickets t WHERE t.contact_id = c.id ORDER BY t.id DESC LIMIT 1) last_ticket
                 FROM contacts c WHERE c.name LIKE ? OR c.username LIKE ? ORDER BY c.id DESC LIMIT 4",
                [$like, $like]
            );
            $out['macros'] = DB::all('SELECT id, title, LEFT(body, 80) body FROM macros WHERE title LIKE ? OR body LIKE ? ORDER BY title LIMIT 4', [$like, $like]);
        }
        header('Cache-Control: no-store');
        Response::json($out);
    }

    /** Filters for the inbox: from the query string, or the last ones remembered in a cookie. */
    private static function filters(bool $fromQuery): array
    {
        $src = $_GET;
        if (!$fromQuery) {
            parse_str((string) ($_COOKIE['relay_q'] ?? ''), $src);
        }
        $f = [
            'status'  => in_array($src['status'] ?? '', ['open', 'pending', 'closed', 'all'], true) ? $src['status'] : 'open',
            'channel' => in_array($src['channel'] ?? '', ['telegram', 'vk', 'web'], true) ? $src['channel'] : '',
            'mine'    => !empty($src['mine']),
            'free'    => !empty($src['free']),
            'q'       => mb_substr(trim((string) ($src['q'] ?? '')), 0, 80),
        ];
        if ($fromQuery && !headers_sent()) {
            setcookie('relay_q', http_build_query(array_filter($f)), ['expires' => time() + 86400 * 30, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax', 'secure' => ($_SERVER['HTTPS'] ?? '') === 'on' || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https']);
        }
        return $f;
    }

    private static function queue(array $agent, array $f): array
    {
        $where = ['1 = 1'];
        $args = [];
        if ($f['status'] !== 'all') { $where[] = 't.status = ?'; $args[] = $f['status']; }
        if ($f['channel'] !== '')   { $where[] = 'c.channel = ?'; $args[] = $f['channel']; }
        if ($f['mine'])             { $where[] = 't.assignee_id = ?'; $args[] = $agent['id']; }
        if ($f['free'])             { $where[] = 't.assignee_id IS NULL'; }
        if ($f['q'] !== '') {
            $q = $f['q'];
            $where[] = '(t.public_id = ? OR t.subject LIKE ? OR c.name LIKE ? OR c.username LIKE ?)';
            array_push($args, strtoupper(ltrim($q, '#')), "%$q%", "%$q%", "%$q%");
        }
        $order = $f['status'] === 'open' ? 't.priority DESC, t.last_message_at ASC' : 't.last_message_at DESC';
        return DB::all(
            'SELECT t.*, c.name contact_name, c.username, c.channel, a.name assignee_name, a.number assignee_number,
                    (SELECT body FROM messages m WHERE m.ticket_id = t.id AND m.is_internal = 0 ORDER BY m.id DESC LIMIT 1) last_body,
                    (SELECT author FROM messages m WHERE m.ticket_id = t.id AND m.is_internal = 0 ORDER BY m.id DESC LIMIT 1) last_author
             FROM tickets t JOIN contacts c ON c.id = t.contact_id LEFT JOIN agents a ON a.id = t.assignee_id
             WHERE ' . implode(' AND ', $where) . " ORDER BY $order LIMIT 100",
            $args
        );
    }

    public static function tickets(): void
    {
        if (!$agent = self::guard()) {
            return;
        }
        $f = self::filters(true);
        self::page('tickets', ['rows' => self::queue($agent, $f), 'f' => $f, 'activeId' => 0], 'Тикеты');
    }

    /** Live refresh of the inbox list (HTML fragment). */
    public static function queueFragment(): void
    {
        if (!$agent = self::guard()) {
            return;
        }
        $f = self::filters(false);
        header('Cache-Control: no-store');
        header('Content-Type: text/html; charset=utf-8');
        echo View::render('panel/_queue_items', ['rows' => self::queue($agent, $f), 'activeId' => (int) ($_GET['active'] ?? 0)]);
    }

    public static function ticket(string $id): void
    {
        if (!$agent = self::guard()) {
            return;
        }
        $ticket = Tickets::find((int) $id);
        if (!$ticket) {
            Response::error(404);
            return;
        }
        $contact = Contacts::find((int) $ticket['contact_id']);
        $history = DB::all('SELECT id, public_id, status, subject, created_at FROM tickets WHERE contact_id = ? AND id <> ? ORDER BY id DESC LIMIT 8', [$contact['id'], $ticket['id']]);
        $f = self::filters(false);
        self::page('ticket', [
            'rows'     => self::queue($agent, $f),
            'f'        => $f,
            'activeId' => (int) $ticket['id'],
            'ticket'   => $ticket,
            'contact'  => $contact,
            'messages' => Tickets::messages((int) $ticket['id']),
            'history'  => $history,
            'agents'   => DB::all('SELECT id, name, number FROM agents WHERE is_active = 1 ORDER BY number'),
            'macros'   => Macros::grouped(),
            'aiReady'  => Assistant::enabled(),
            'consent'  => Consent::lastFor((int) $contact['id']),
        ], '#' . $ticket['public_id']);
    }

    /** JSON polling for new messages in an open ticket view. */
    public static function ticketPoll(string $id): void
    {
        if (!self::guard()) {
            return;
        }
        $ticket = Tickets::find((int) $id);
        if (!$ticket) {
            Response::json(['error' => 'not found'], 404);
            return;
        }
        $messages = array_map(static fn($m) => [
            'id' => (int) $m['id'],
            'html' => View::render('panel/_message', ['m' => $m]),
        ], Tickets::messages((int) $id, max(0, (int) ($_GET['after'] ?? 0))));
        Response::json(['status' => $ticket['status'], 'messages' => $messages, 'counts' => self::counts()]);
    }

    public static function ticketAction(string $id, string $action): void
    {
        if (!$agent = self::guard()) {
            return;
        }
        $ticket = Tickets::find((int) $id);
        if (!$ticket) {
            Response::error(404);
            return;
        }
        $back = 'panel/tickets/' . $ticket['id'];
        // Ownership lock: only the assignee (or a senior) answers, closes or sends templates. Notes stay open.
        $note = $action === 'reply' && isset($_POST['internal']);
        if (in_array($action, ['reply', 'macro', 'close', 'ai'], true) && !$note && ($owner = Tickets::lockedBy($ticket, $agent))) {
            $msg = Tickets::lockText($ticket, $owner);
            if (Request::wantsJson()) {
                Response::json(['error' => $msg], 423);
                return;
            }
            Response::redirect($back, $msg);
            return;
        }
        switch ($action) {
            case 'reply':
                $text = Request::input('text');
                if ($text === '') {
                    break;
                }
                $text = Macros::render($text, $ticket, Contacts::find((int) $ticket['contact_id']), $agent);
                if (($mid = (int) Request::input('macro_id')) && ($m = Macros::find($mid))) {
                    Macros::used($mid);
                }
                Tickets::reply($ticket, $agent, $text, 'panel', isset($_POST['internal']));
                if (isset($_POST['close'])) {
                    Tickets::close(Tickets::find((int) $ticket['id']), $agent);
                }
                if (Request::wantsJson()) {
                    Response::json(['ok' => true]);
                    return;
                }
                break;
            case 'macro':
                $macro = Macros::find((int) Request::input('macro_id'));
                if ($macro && $ticket['status'] !== 'closed') {
                    Tickets::replyWithMacro($ticket, $agent, $macro, 'panel');
                }
                if (Request::wantsJson()) {
                    Response::json(['ok' => (bool) $macro]);
                    return;
                }
                break;
            case 'close':
                Tickets::close($ticket, $agent);
                break;
            case 'ai':
                $err = Tickets::handToAi($ticket, $agent, 'panel');
                Response::redirect($back, $err !== '' ? $err : 'Диалог передан ИИ-помощнику');
                return;
            case 'reopen':
                DB::q("UPDATE tickets SET status = 'open', closed_at = NULL WHERE id = ?", [$ticket['id']]);
                break;
            case 'take':
                Response::redirect($back, \Relay\Bot\TelegramBot::take($ticket, $agent, 'panel'));
                return;
            case 'assign':
                // operators may only take a free ticket or release their own; seniors may hand over anything
                $to = (int) Request::input('agent_id');
                $mine = (int) ($ticket['assignee_id'] ?? 0) === (int) $agent['id'];
                if (!Agents::isSenior($agent) && !($mine && $to === 0) && !(!$ticket['assignee_id'] && $to === (int) $agent['id'])) {
                    Response::redirect($back, 'Передавать тикеты могут менеджеры и выше');
                    return;
                }
                if ($to && ($target = Agents::find($to))) {
                    Tickets::assign($ticket, $target, $agent);
                    \Relay\Domain\Desk::mirror($ticket, '🔁 <b>' . \Relay\Channels\Telegram::escape(Agents::publicName($target)) . '</b> теперь ведёт тикет (назначил(а) ' . \Relay\Channels\Telegram::escape($agent['name']) . ')', true, 'all');
                } else {
                    DB::q('UPDATE tickets SET assignee_id = NULL WHERE id = ?', [$ticket['id']]);
                    \Relay\Domain\Desk::status(Tickets::find((int) $ticket['id']));
                    \Relay\Domain\Desk::mirror($ticket, '↩ Тикет снова свободен', false, 'all');
                }
                break;
            case 'priority':
                DB::q('UPDATE tickets SET priority = ? WHERE id = ?', [max(0, min(2, (int) Request::input('priority'))), $ticket['id']]);
                break;
            case 'draft':
                $history = array_map(
                    static fn($r) => ['role' => $r['author'] === 'contact' ? 'user' : 'assistant', 'content' => $r['body']],
                    array_values(array_filter(Tickets::messages((int) $ticket['id']), static fn($r) => !$r['is_internal'] && $r['author'] !== 'system'))
                );
                $draft = Assistant::answer($history, 'draft');
                Response::json($draft ? ['draft' => $draft] : ['error' => 'ИИ недоступен — проверьте настройки'], $draft ? 200 : 503);
                return;
            case 'ban':
                if (!Auth::can('manager', $agent)) {
                    Response::error(403);
                    return;
                }
                $hours = max(0, min(24 * 365, (int) Request::input('hours', '24')));
                Contacts::update((int) $ticket['contact_id'], ['banned_until' => $hours ? date('Y-m-d H:i:s', time() + $hours * 3600) : null]);
                Audit::log((int) $agent['id'], $hours ? 'contact_banned' : 'contact_unbanned', "ticket {$ticket['public_id']}, {$hours}h", Request::ip());
                break;
            default:
                Response::error(404);
                return;
        }
        Response::redirect($back);
    }

    /** Streams a customer's attachment (Telegram file_id or VK url) to a signed-in agent; cached on disk. */
    public static function file(string $messageId, string $index): void
    {
        if (!self::guard()) {
            return;
        }
        $raw = DB::val('SELECT attachments FROM messages WHERE id = ?', [(int) $messageId]);
        $att = $raw ? (json_decode((string) $raw, true)[(int) $index] ?? null) : null;
        if (!$att) {
            Response::error(404);
            return;
        }
        $key = md5(($att['file_id'] ?? '') . ($att['url'] ?? ''));
        $dir = APP_ROOT . '/storage/files';
        $cached = glob("$dir/$key.*") ?: [];
        if ($cached) {
            $path = $cached[0];
        } else {
            $bytes = null;
            $ext = 'bin';
            if (!empty($att['file_id'])) {
                if ($got = Telegram::download((string) $att['file_id'])) {
                    [$bytes, $remote] = $got;
                    $ext = strtolower(pathinfo($remote, PATHINFO_EXTENSION)) ?: 'bin';
                }
            } elseif (!empty($att['url']) && preg_match('~^https://[\w.-]*(vk\.com|vk\.me|userapi\.com|vkuserphoto\.ru|vk-cdn\.net|vkuseraudio\.net)/~', (string) $att['url'])) {
                $res = \Relay\Core\Http::get((string) $att['url'], 30);
                if ($res['code'] === 200) {
                    $bytes = $res['raw'];
                    $ext = strtolower(pathinfo((string) parse_url((string) $att['url'], PHP_URL_PATH), PATHINFO_EXTENSION)) ?: 'jpg';
                }
            }
            if ($bytes === null) {
                Response::error(404);
                return;
            }
            @mkdir($dir, 0770, true);
            $ext = preg_replace('~[^a-z0-9]~', '', $ext) ?: 'bin';
            $path = "$dir/$key.$ext";
            file_put_contents($path, $bytes);
        }
        $ext = pathinfo($path, PATHINFO_EXTENSION);
        $types = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'gif' => 'image/gif', 'mp4' => 'video/mp4', 'oga' => 'audio/ogg', 'ogg' => 'audio/ogg', 'mp3' => 'audio/mpeg', 'pdf' => 'application/pdf'];
        $type = $types[$ext] ?? 'application/octet-stream';
        header('Content-Type: ' . $type);
        header("Content-Security-Policy: default-src 'none'; sandbox");
        header('Cache-Control: private, max-age=86400');
        $inline = str_starts_with($type, 'image/') || str_starts_with($type, 'audio/') || str_starts_with($type, 'video/');
        header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . preg_replace('~[^\w.-]~u', '_', (string) ($att['name'] ?? "file.$ext")) . '"');
        header('Content-Length: ' . filesize($path));
        readfile($path);
    }

    // ── team ────────────────────────────────────────────────────────────

    public static function team(): void
    {
        if (!self::guard()) {
            return;
        }
        self::page('team', ['agents' => Agents::all(), 'invites' => Invites::active(), 'newLink' => $_SESSION['new_link'] ?? null], 'Команда');
        unset($_SESSION['new_link']);
    }

    public static function teamInvite(): void
    {
        if (!$agent = self::guard('manager')) {
            return;
        }
        $role = Request::input('role', 'agent');
        if (!in_array($role, ['agent', 'manager', 'admin'], true) || !Agents::canGrant($agent, $role)) {
            Response::redirect('panel/team', 'Эту роль вы выдать не можете.');
            return;
        }
        $hours = max(1, min(168, (int) Request::input('hours', '48')));
        $token = Invites::create('invite', $role, null, (int) $agent['id'], $hours);
        Audit::log((int) $agent['id'], 'invite_created', $role, Request::ip());
        $_SESSION['new_link'] = ['web' => Config::url('panel/join/' . $token), 'telegram' => Settings::get('telegram.bot_username') ? TelegramBot::inviteLink($token) : null];
        Response::redirect('panel/team', 'Приглашение создано — отправьте ссылку человеку.');
    }

    public static function teamUpdate(string $id): void
    {
        if (!$actor = self::guard('manager')) {
            return;
        }
        $target = Agents::find((int) $id);
        if (!$target || !Agents::canManage($actor, $target)) {
            Response::redirect('panel/team', 'Недостаточно прав для этого сотрудника.');
            return;
        }
        $op = Request::input('op');
        if ($op === 'role') {
            $role = Request::input('role');
            if (!in_array($role, ['agent', 'manager', 'admin'], true) || !Agents::canGrant($actor, $role)) {
                Response::redirect('panel/team', 'Эту роль вы выдать не можете.');
                return;
            }
            DB::q('UPDATE agents SET role = ? WHERE id = ?', [$role, $target['id']]);
        } elseif ($op === 'toggle') {
            DB::q('UPDATE agents SET is_active = 1 - is_active WHERE id = ?', [$target['id']]);
        } elseif ($op === 'reset') {
            $token = Invites::create('setup', null, (int) $target['id'], (int) $actor['id'], 48);
            $_SESSION['new_link'] = ['web' => Config::url('panel/setup/' . $token), 'telegram' => null, 'reset' => $target['name']];
        }
        Audit::log((int) $actor['id'], 'agent_' . $op, $target['name'], Request::ip());
        Response::redirect('panel/team', 'Сохранено.');
    }

    public static function profile(): void
    {
        if (!$agent = self::guard()) {
            return;
        }
        $name = Request::input('name');
        if (mb_strlen($name) >= 2) {
            DB::q('UPDATE agents SET name = ? WHERE id = ?', [mb_substr($name, 0, 80), $agent['id']]);
        }
        $sig = Request::input('signature');
        DB::q('UPDATE agents SET signature = ? WHERE id = ?', [$sig !== '' ? mb_substr($sig, 0, 120) : null, $agent['id']]);
        if (Request::input('op') === 'avatar') {
            DB::q('UPDATE agents SET avatar_seed = ? WHERE id = ?', [bin2hex(random_bytes(6)), $agent['id']]);
            Response::redirect('panel/team', 'Новая аватарка готова.');
            return;
        }
        if (Request::input('op') === 'link_telegram') {
            if (!Settings::get('telegram.bot_username')) {
                Response::redirect('panel/team', 'Сначала подключите Telegram-бота в настройках.');
                return;
            }
            $token = Invites::create('link', null, (int) $agent['id'], (int) $agent['id'], 1);
            $_SESSION['new_link'] = ['telegram' => TelegramBot::linkUrl($token), 'web' => null, 'link' => true];
            Response::redirect('panel/team', 'Откройте ссылку в Telegram в течение часа — аккаунт привяжется автоматически.');
            return;
        }
        if (Request::input('op') === 'link_vk') {
            $gid = (int) Settings::get('vk.group_id', '0');
            if (!$gid || !Vk::enabled()) {
                Response::redirect('panel/team', 'Сначала подключите сообщество VK в настройках.');
                return;
            }
            $token = Invites::create('vklink', null, (int) $agent['id'], (int) $agent['id'], 1);
            $_SESSION['new_link'] = ['telegram' => "https://vk.me/club{$gid}?ref=alink_{$token}", 'web' => null, 'link' => true, 'vk' => "/link {$token}"];
            Response::redirect('panel/team', 'Откройте ссылку и напишите сообществу любое сообщение (или отправьте команду из блока ниже) — VK привяжется.');
            return;
        }
        if (Request::input('op') === 'unlink_vk') {
            DB::q('UPDATE agents SET vk_id = NULL WHERE id = ?', [$agent['id']]);
            Response::redirect('panel/team', 'VK отвязан.');
            return;
        }
        if (Request::input('op') === 'unlink_telegram') {
            DB::q('UPDATE agents SET telegram_id = NULL WHERE id = ?', [$agent['id']]);
            Response::redirect('panel/team', 'Telegram отвязан.');
            return;
        }
        $tg = Request::input('telegram_id');
        if ($tg !== '' && ctype_digit($tg)) {
            try {
                DB::q('UPDATE agents SET telegram_id = ? WHERE id = ?', [(int) $tg, $agent['id']]);
            } catch (\PDOException) {
                Response::redirect('panel/team', 'Этот Telegram ID уже привязан к другому сотруднику.');
                return;
            }
        }
        Response::redirect('panel/team', 'Профиль обновлён.');
    }

    // ── settings, macros, broadcast, audit ──────────────────────────────

    /** Plain (non-secret) settings editable in the panel, field name = key with dots → underscores. */
    private const PLAIN = [
        'brand.name', 'brand.partner', 'support.hours',
        'telegram.bot_username', 'telegram.staff_chat', 'telegram.mode', 'telegram.api_base',
        'vk.group_id', 'vk.confirmation', 'vk.mode',
        'ai.provider', 'ai.order', 'ai.giga_model', 'ai.giga_scope', 'ai.cf_model', 'ai.or_model', 'ai.gemini_model', 'ai.gemini_base', 'ai.base_url', 'ai.model', 'ai.knowledge',
        'voice.name', 'voice.style', 'voice.engine', 'voice.yandex_voice', 'voice.yandex_folder', 'voice.clone_url',
        'sla.minutes', 'sla.autoclose_hours', 'desk.ephemeral', 'desk.autoclean_hours',
        'legal.operator', 'legal.operator_short', 'legal.status', 'legal.inn', 'legal.email', 'legal.telegram', 'legal.site', 'legal.city',
    ];
    private const FLAGS = ['ai.enabled' => false, 'voice.enabled' => false, 'voice.auto' => false, 'legal.consent_required' => true, 'ai.stream' => true, 'ai.proxy_all' => false, 'emoji.enabled' => true, 'cards.enabled' => true, 'telegram.private_topics' => false, 'ai.triage' => true, 'telegram.effects' => true, 'cards.animated' => true, 'vk.gif' => false];
    private const SECRETS = ['telegram.token', 'telegram.proxy', 'vk.token', 'vk.secret', 'ai.key', 'ai.gemini_key', 'ai.gemini_relay_secret', 'ai.proxy', 'ai.giga_key', 'ai.cf_account', 'ai.cf_token', 'ai.or_key', 'voice.yandex_key', 'metrics.token'];

    public static function settings(): void
    {
        if (!self::guard('admin')) {
            return;
        }
        $values = [];
        foreach (self::PLAIN as $k) {
            $values[$k] = (string) Settings::get($k, '');
        }
        foreach (self::FLAGS as $k => $def) {
            $values[$k] = Settings::bool($k, $def);
        }
        foreach (Settings::SECRET as $k) {
            $values[$k] = (string) Settings::get($k, '') !== '';
        }
        self::page('settings', [
            'values' => $values,
            'health' => Health::report(),
            'vkUrl'  => Config::url('hooks/vk'),
            'legal'  => Consent::links(),
        ], 'Настройки');
    }

    public static function settingsSave(): void
    {
        if (!$agent = self::guard('admin')) {
            return;
        }
        $oldMode = (string) Settings::get('telegram.mode', 'polling');
        foreach (self::PLAIN as $k) {
            $field = str_replace('.', '_', $k);
            if (isset($_POST[$field])) {
                Settings::set($k, trim((string) $_POST[$field]));
            }
        }
        if (isset($_POST['_flags'])) {
            foreach (self::FLAGS as $k => $def) {
                Settings::set($k, isset($_POST[str_replace('.', '_', $k)]) ? '1' : '0');
            }
        }
        foreach (self::SECRETS as $k) {
            $field = str_replace('.', '_', $k);
            $v = trim((string) ($_POST[$field] ?? ''));
            if ($v !== '') {
                Settings::set($k, $v === '-' ? '' : $v); // empty = keep, "-" = erase
            }
        }
        \Relay\Core\Kv::delete('ai.down_until');
        foreach (array_keys(Assistant::NAMES) as $p) {
            \Relay\Core\Kv::delete('ai.skip.' . $p);
        }
        \Relay\Core\Kv::delete('emoji.off_until');
        foreach (array_keys(\Relay\AI\Voice::ENGINES) as $e) {
            \Relay\Core\Kv::delete('voice.down.' . $e);
        }
        \Relay\Core\Jobs::push('voice_warm', [], 5);
        $notes = ['Настройки сохранены.'];
        if (trim((string) ($_POST['telegram_token'] ?? '')) !== '' || (string) Settings::get('telegram.mode', 'polling') !== $oldMode) {
            $notes[] = self::connectTelegram();
        }
        Audit::log((int) $agent['id'], 'settings_saved', '', Request::ip());
        Response::redirect('panel/settings', implode(' ', $notes));
    }

    public static function telegramConnect(): void
    {
        if (!$agent = self::guard('admin')) {
            return;
        }
        $msg = self::connectTelegram();
        $staff = StaffDesk::refresh();
        Response::redirect('panel/settings', $msg . ' Группа: ' . $staff['text'] . '.');
    }

    /** Validates the token, stores the bot username, sets commands and the receive mode. */
    private static function connectTelegram(): string
    {
        $me = Telegram::call('getMe');
        if (!($me['ok'] ?? false)) {
            return 'Telegram: токен не подходит или API недоступен (' . ($me['description'] ?? 'нет ответа') . ').';
        }
        Settings::set('telegram.bot_username', (string) $me['result']['username']);
        Telegram::setCommands();
        if ((string) Settings::get('telegram.mode', 'polling') === 'polling') {
            Telegram::call('deleteWebhook', ['drop_pending_updates' => false]);
            return "Telegram: бот @{$me['result']['username']} работает через long polling — входящие соединения не нужны.";
        }
        $secret = (string) Settings::get('telegram.secret', '');
        if ($secret === '') {
            $secret = bin2hex(random_bytes(24));
            Settings::set('telegram.secret', $secret);
        }
        $res = Telegram::setWebhook(Config::url('hooks/telegram'), $secret);
        return ($res['ok'] ?? false)
            ? "Telegram: бот @{$me['result']['username']} подключён, вебхук установлен."
            : 'Telegram: вебхук не установлен — ' . ($res['description'] ?? 'ошибка');
    }

    /** One click: paste the community token, everything else is configured automatically. */
    public static function vkConnect(): void
    {
        if (!$agent = self::guard('admin')) {
            return;
        }
        $token = trim((string) ($_POST['vk_token'] ?? ''));
        if ($token === '') {
            $token = (string) Settings::get('vk.token', '');
        }
        if ($token === '') {
            Response::redirect('panel/settings#vk', 'Вставьте ключ доступа сообщества.');
            return;
        }
        [$ok, $group, $steps] = Vk::connect($token);
        if ($ok) {
            Settings::set('vk.token', $token);
            Settings::set('vk.group_id', (string) $group['id']);
            Settings::set('vk.mode', 'longpoll');
            \Relay\Core\Kv::delete('vk.ts');
            Audit::log((int) $agent['id'], 'vk_connected', 'club' . $group['id'], Request::ip());
        }
        Response::redirect('panel/settings#vk', 'ВКонтакте: ' . implode('; ', $steps) . '.');
    }

    /** Sends a tiny prompt through the configured providers and reports which one answered. */
    /** Global cleanup of both staff chats (Telegram group + VK conversation), in the background. */
    public static function cleanChats(): void
    {
        if (!$agent = self::guard('admin')) {
            return;
        }
        $hours = max(0, (int) ($_POST['hours'] ?? 0));
        $n = 0;
        foreach ([StaffDesk::chatId(), \Relay\Domain\VkDesk::peer()] as $chat) {
            if ($chat !== null) {
                \Relay\Core\Jobs::push('chat_clean', ['chat' => $chat, 'hours' => $hours, 'agent' => (int) $agent['id']], 1);
                $n++;
            }
        }
        Response::redirect('panel/settings#desk', $n ? 'Чистка запущена в фоне — отчёт придёт в чаты команды.' : 'Чаты команды не привязаны.');
    }

    public static function aiTest(): void
    {
        if (!self::guard('admin')) {
            return;
        }
        \Relay\Core\Kv::delete('ai.down_until');
        foreach (array_keys(Assistant::NAMES) as $p) {
            \Relay\Core\Kv::delete('ai.skip.' . $p);
        }
        \Relay\Core\Kv::delete('emoji.off_until');
        $only = (string) ($_GET['p'] ?? $_POST['p'] ?? '');
        $list = $only !== '' && isset(Assistant::NAMES[$only]) ? [$only] : Assistant::providers();
        $lines = [];
        $okAny = false;
        foreach ($list as $p) {
            $t = hrtime(true);
            $answer = Assistant::answerWith('Ответь одним коротким предложением по-русски.', [['role' => 'user', 'content' => 'Скажи, что ты на связи.']], $p);
            $ms = (int) ((hrtime(true) - $t) / 1e6);
            $okAny = $okAny || $answer !== null;
            $lines[] = Assistant::NAMES[$p] . ($answer !== null ? " ✓ {$ms} мс" : ' ✗ ' . mb_substr((string) Assistant::$lastError, 0, 90));
        }
        $text = $lines ? implode(' · ', $lines) : 'Нет настроенных провайдеров';
        if (Request::wantsJson()) {
            Response::json(['ok' => $okAny, 'text' => $text]);
            return;
        }
        Response::redirect('panel/settings#ai', 'ИИ: ' . $text);
    }

    /** Synthesises a sample phrase with the chosen voice and returns OGG/Opus for the browser player. */
    public static function voiceTest(): void
    {
        if (!self::guard('admin')) {
            return;
        }
        $t0 = microtime(true);
        $file = \Relay\AI\Voice::synth('Здравствуйте! Это служба поддержки. Мы уже разбираемся с вашим вопросом.');
        if (!$file) {
            Response::json(['error' => 'Не удалось синтезировать: ' . (\Relay\AI\Voice::$lastError ?? 'нужен ключ SpeechKit или Gemini и ffmpeg')], 503);
            return;
        }
        header('X-Voice-Engine: ' . (\Relay\AI\Voice::$used ?? 'cache'));
        header('X-Voice-Ms: ' . (int) round((microtime(true) - $t0) * 1000));
        header('Content-Type: audio/ogg');
        header('Cache-Control: no-store');
        readfile($file);
    }

    // ── reply templates ─────────────────────────────────────────────────

    // ── bot scenario ────────────────────────────────────────────────────

    public static function flow(): void
    {
        if (!$agent = self::guard('manager')) {
            return;
        }
        $tree = \Relay\Domain\Flow::tree();
        $sel = (int) ($_GET['n'] ?? 0);
        $node = $sel ? \Relay\Domain\Flow::find($sel) : null;
        $new = isset($_GET['add']) ? (int) $_GET['add'] : null;
        $node ??= $new === null ? ($tree[0] ?? null) : null;
        $totals = DB::row('SELECT SUM(views) v, SUM(helped) h, SUM(escalated) e FROM flow_nodes') ?? [];
        self::page('flow', compact('tree', 'node', 'new', 'totals'), 'Сценарий бота');
    }

    public static function flowSave(): void
    {
        if (!$agent = self::guard('manager')) {
            return;
        }
        $op = Request::input('op');
        $id = (int) Request::input('id');
        if ($op === 'up' || $op === 'down') {
            \Relay\Domain\Flow::move($id, $op === 'up' ? -1 : 1);
            Response::redirect('panel/flow?n=' . $id);
            return;
        }
        if ($op === 'delete') {
            $n = \Relay\Domain\Flow::find($id);
            \Relay\Domain\Flow::delete($id);
            Audit::log((int) $agent['id'], 'flow_deleted', (string) ($n['title'] ?? $id), Request::ip());
            Response::redirect('panel/flow' . ($n && $n['parent_id'] ? '?n=' . $n['parent_id'] : ''), 'Удалено вместе с вложенными пунктами.');
            return;
        }
        $saved = \Relay\Domain\Flow::save($_POST, $id ?: null);
        Audit::log((int) $agent['id'], $id ? 'flow_updated' : 'flow_created', (string) Request::input('title'), Request::ip());
        Response::redirect('panel/flow?n=' . $saved, 'Сохранено — бот уже показывает новую версию.');
    }

    /** Card preview for the editor (same renderer as the bot). */
    public static function flowCard(string $id): void
    {
        if (!self::guard('manager')) {
            return;
        }
        $n = \Relay\Domain\Flow::find((int) $id);
        if (!$n) {
            Response::error(404);
            return;
        }
        $body = \Relay\Domain\Flow::body($n);
        $spec = \Relay\Bot\Screens::card($n, 'ru', $n['parent_id'] ? (string) strtok(strip_tags(str_replace("\n", ' ', $body)), '.') : \Relay\Bot\Texts::get('flow.card_root', [], 'ru'));
        header('Content-Type: image/jpeg');
        header('Cache-Control: private, max-age=60');
        echo \Relay\Render\Cards::bytes($spec);
    }

    // ── projects: presets of brand, scenario, templates and AI knowledge ──

    public static function projects(): void
    {
        if (!self::guard('admin')) {
            return;
        }
        $all = \Relay\Domain\Projects::all();
        $preview = array_map(static fn($p) => \Relay\Domain\Projects::preview($p['slug']), $all);
        self::page('projects', ['projects' => $all, 'preview' => $preview, 'current' => \Relay\Domain\Projects::slug(), 'rollback' => \Relay\Domain\Projects::canRollback()], 'Проекты');
    }

    public static function projectApply(string $slug): void
    {
        if (!$agent = self::guard('admin')) {
            return;
        }
        if ($slug === 'rollback') {
            $ok = \Relay\Domain\Projects::rollback($agent);
            Response::redirect('panel/projects', $ok ? 'Прежний сценарий вернули.' : 'Резервной копии сценария нет.');
            return;
        }
        $p = \Relay\Domain\Projects::get($slug);
        $parts = array_values(array_intersect((array) ($_POST['parts'] ?? []), ['flow', 'macros', 'settings']));
        if (!$p || !$parts) {
            Response::redirect('panel/projects', $p ? 'Отметьте, что применить.' : 'Такого проекта нет.');
            return;
        }
        $done = \Relay\Domain\Projects::apply($slug, $parts, $agent);
        Response::redirect('panel/projects', "«{$p['name']}» применён: экранов {$done['flow']}, новых шаблонов {$done['macros']}, настроек {$done['settings']}.");
    }

    public static function macros(): void
    {
        if (!self::guard()) {
            return;
        }
        $edit = isset($_GET['edit']) ? Macros::find((int) $_GET['edit']) : null;
        self::page('macros', ['groups' => Macros::grouped(), 'edit' => $edit, 'isNew' => isset($_GET['new'])], 'Шаблоны');
    }

    public static function macroSave(): void
    {
        if (!$agent = self::guard('manager')) {
            return;
        }
        $id = (int) Request::input('id');
        if (Request::input('op') === 'seed') {
            $n = Macros::seed();
            Response::redirect('panel/macros', $n ? "Добавлено шаблонов из библиотеки: $n." : 'Все шаблоны библиотеки уже на месте.');
            return;
        }
        if (Request::input('op') === 'delete' && $id) {
            DB::q('DELETE FROM macros WHERE id = ?', [$id]);
            Audit::log((int) $agent['id'], 'macro_deleted', (string) $id, Request::ip());
            Response::redirect('panel/macros', 'Шаблон удалён.');
            return;
        }
        if (Request::input('title') === '' || Request::input('body') === '') {
            Response::redirect('panel/macros' . ($id ? '?edit=' . $id : '?new'), 'Нужны название и текст.');
            return;
        }
        try {
            $id = Macros::save($id ?: null, $_POST);
        } catch (\PDOException) {
            Response::redirect('panel/macros' . ($id ? '?edit=' . $id : '?new'), 'Такая команда уже занята другим шаблоном.');
            return;
        }
        Response::redirect('panel/macros#m' . $id, 'Шаблон сохранён.');
    }

    public static function broadcastForm(): void
    {
        if (!self::guard('manager')) {
            return;
        }
        $reach = array_column(DB::all("SELECT channel, COUNT(*) n FROM contacts WHERE is_blocked = 0 AND channel <> 'web' AND consent_version IS NOT NULL AND (banned_until IS NULL OR banned_until < NOW()) GROUP BY channel"), 'n', 'channel');
        $queued = (int) DB::val('SELECT COUNT(*) FROM outbox WHERE sent_at IS NULL AND attempts < 5');
        self::page('broadcast', ['reach' => $reach, 'queued' => $queued], 'Рассылка');
    }

    public static function broadcast(): void
    {
        if (!$agent = self::guard('manager')) {
            return;
        }
        $text = Request::input('text');
        $channels = array_values(array_intersect((array) ($_POST['channels'] ?? []), ['telegram', 'vk']));
        if ($text === '' || !$channels) {
            Response::redirect('panel/broadcast', 'Нужен текст и хотя бы один канал.');
            return;
        }
        $in = implode(',', array_fill(0, count($channels), '?'));
        $rows = DB::all("SELECT channel, external_id FROM contacts WHERE is_blocked = 0 AND channel IN ($in) AND consent_version IS NOT NULL AND (banned_until IS NULL OR banned_until < NOW())", $channels);
        $html = Telegram::escape($text);
        foreach ($rows as $i => $r) {
            Delivery::enqueue($r['channel'], (string) $r['external_id'], $html, null, intdiv($i, 20)); // ~20 per second
        }
        Audit::log((int) $agent['id'], 'broadcast', count($rows) . ' recipients', Request::ip());
        Response::redirect('panel/broadcast', 'В очереди: ' . count($rows) . '. Отправка идёт в фоне.');
    }

    public static function audit(): void
    {
        if (!self::guard('admin')) {
            return;
        }
        $rows = DB::all('SELECT au.*, a.name agent_name FROM audit au LEFT JOIN agents a ON a.id = au.agent_id ORDER BY au.id DESC LIMIT 200');
        $moderation = DB::all('SELECT mo.*, a.name agent_name FROM moderation mo LEFT JOIN agents a ON a.id = mo.agent_id ORDER BY mo.id DESC LIMIT 50');
        self::page('audit', compact('rows', 'moderation'), 'Журнал');
    }
}
