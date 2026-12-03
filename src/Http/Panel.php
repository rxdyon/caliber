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
use Relay\Domain\Contacts;
use Relay\Domain\Delivery;
use Relay\Domain\Invites;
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
        self::page('dashboard', ['stats' => Stats::overview(14), 'queue' => $recent], 'Обзор');
    }

    public static function tickets(): void
    {
        if (!$agent = self::guard()) {
            return;
        }
        $status = in_array($_GET['status'] ?? '', ['open', 'pending', 'closed', 'all'], true) ? $_GET['status'] : 'open';
        $channel = in_array($_GET['channel'] ?? '', ['telegram', 'vk', 'web'], true) ? $_GET['channel'] : '';
        $mine = isset($_GET['mine']);
        $q = Request::input('q');

        $where = ['1 = 1'];
        $args = [];
        if ($status !== 'all') { $where[] = 't.status = ?'; $args[] = $status; }
        if ($channel !== '')   { $where[] = 'c.channel = ?'; $args[] = $channel; }
        if ($mine)             { $where[] = 't.assignee_id = ?'; $args[] = $agent['id']; }
        if ($q !== '') {
            $where[] = '(t.public_id = ? OR t.subject LIKE ? OR c.name LIKE ? OR c.username LIKE ?)';
            array_push($args, strtoupper(ltrim($q, '#')), "%$q%", "%$q%", "%$q%");
        }
        $order = $status === 'open' ? 't.priority DESC, t.last_message_at ASC' : 't.last_message_at DESC';
        $rows = DB::all(
            'SELECT t.*, c.name contact_name, c.username, c.channel, a.name assignee_name,
                    (SELECT body FROM messages m WHERE m.ticket_id = t.id AND m.is_internal = 0 ORDER BY m.id DESC LIMIT 1) last_body
             FROM tickets t JOIN contacts c ON c.id = t.contact_id LEFT JOIN agents a ON a.id = t.assignee_id
             WHERE ' . implode(' AND ', $where) . " ORDER BY $order LIMIT 100",
            $args
        );
        self::page('tickets', compact('rows', 'status', 'channel', 'mine', 'q'), 'Тикеты');
    }

    public static function ticket(string $id): void
    {
        if (!self::guard()) {
            return;
        }
        $ticket = Tickets::find((int) $id);
        if (!$ticket) {
            Response::error(404);
            return;
        }
        $contact = Contacts::find((int) $ticket['contact_id']);
        $history = DB::all('SELECT id, public_id, status, subject, created_at FROM tickets WHERE contact_id = ? AND id <> ? ORDER BY id DESC LIMIT 8', [$contact['id'], $ticket['id']]);
        self::page('ticket', [
            'ticket'   => $ticket,
            'contact'  => $contact,
            'messages' => Tickets::messages((int) $ticket['id']),
            'history'  => $history,
            'agents'   => DB::all('SELECT id, name FROM agents WHERE is_active = 1 ORDER BY name'),
            'macros'   => DB::all('SELECT * FROM macros ORDER BY title'),
            'aiReady'  => Assistant::enabled(),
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
        switch ($action) {
            case 'reply':
                $text = Request::input('text');
                if ($text === '') {
                    break;
                }
                $text = strtr($text, ['{agent}' => $agent['name'], '{name}' => Contacts::find((int) $ticket['contact_id'])['name'] ?? '']);
                Tickets::reply($ticket, $agent, $text, 'panel', isset($_POST['internal']));
                if (isset($_POST['close'])) {
                    Tickets::close(Tickets::find((int) $ticket['id']), $agent);
                }
                if (Request::wantsJson()) {
                    Response::json(['ok' => true]);
                    return;
                }
                break;
            case 'close':
                Tickets::close($ticket, $agent);
                break;
            case 'reopen':
                DB::q("UPDATE tickets SET status = 'open', closed_at = NULL WHERE id = ?", [$ticket['id']]);
                break;
            case 'assign':
                $to = (int) Request::input('agent_id');
                DB::q('UPDATE tickets SET assignee_id = ? WHERE id = ?', [$to ?: null, $ticket['id']]);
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

    public static function settings(): void
    {
        if (!self::guard('admin')) {
            return;
        }
        $keys = ['brand.name', 'brand.partner', 'telegram.bot_username', 'telegram.staff_chat', 'vk.group_id', 'vk.confirmation', 'ai.enabled', 'ai.base_url', 'ai.model', 'ai.knowledge', 'support.hours'];
        $values = [];
        foreach ($keys as $k) {
            $values[$k] = (string) Settings::get($k, '');
        }
        foreach (Settings::SECRET as $k) {
            $values[$k] = (string) Settings::get($k, '') !== '';
        }
        self::page('settings', [
            'values'  => $values,
            'macros'  => DB::all('SELECT * FROM macros ORDER BY title'),
            'webhook' => Telegram::enabled() ? (Telegram::call('getWebhookInfo')['result'] ?? null) : null,
            'vkUrl'   => Config::url('hooks/vk'),
        ], 'Настройки');
    }

    public static function settingsSave(): void
    {
        if (!$agent = self::guard('admin')) {
            return;
        }
        $plain = ['brand.name', 'brand.partner', 'telegram.bot_username', 'telegram.staff_chat', 'vk.group_id', 'vk.confirmation', 'ai.base_url', 'ai.model', 'ai.knowledge', 'support.hours'];
        foreach ($plain as $k) {
            $field = str_replace('.', '_', $k);
            if (isset($_POST[$field])) {
                Settings::set($k, trim((string) $_POST[$field]));
            }
        }
        Settings::set('ai.enabled', isset($_POST['ai_enabled']) ? '1' : '0');
        foreach (['telegram.token', 'vk.token', 'vk.secret', 'ai.key'] as $k) {
            $v = trim((string) ($_POST[str_replace('.', '_', $k)] ?? ''));
            if ($v !== '') {
                Settings::set($k, $v); // empty field = keep the current secret
            }
        }
        $notes = ['Настройки сохранены.'];
        if (isset($_POST['telegram_token']) && trim((string) $_POST['telegram_token']) !== '') {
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
        Response::redirect('panel/settings', self::connectTelegram());
    }

    /** Validates the token, stores the bot username and registers the webhook. */
    private static function connectTelegram(): string
    {
        $me = Telegram::call('getMe');
        if (!($me['ok'] ?? false)) {
            return 'Telegram: токен не подходит (' . ($me['description'] ?? 'нет ответа') . ').';
        }
        Settings::set('telegram.bot_username', (string) $me['result']['username']);
        $secret = (string) Settings::get('telegram.secret', '');
        if ($secret === '') {
            $secret = bin2hex(random_bytes(24));
            Settings::set('telegram.secret', $secret);
        }
        $res = Telegram::setWebhook(Config::url('hooks/telegram'), $secret);
        Telegram::call('setMyCommands', ['commands' => [['command' => 'start', 'description' => 'Начать / меню поддержки']]]);
        return ($res['ok'] ?? false)
            ? "Telegram: бот @{$me['result']['username']} подключён, вебхук установлен."
            : 'Telegram: вебхук не установлен — ' . ($res['description'] ?? 'ошибка');
    }

    public static function macroSave(): void
    {
        if (!self::guard('manager')) {
            return;
        }
        $id = (int) Request::input('id');
        $title = Request::input('title');
        $body = Request::input('body');
        if (Request::input('delete') === '1' && $id) {
            DB::q('DELETE FROM macros WHERE id = ?', [$id]);
        } elseif ($title !== '' && $body !== '') {
            $id ? DB::q('UPDATE macros SET title = ?, body = ? WHERE id = ?', [mb_substr($title, 0, 80), $body, $id])
                : DB::insert('macros', ['title' => mb_substr($title, 0, 80), 'body' => $body]);
        }
        Response::redirect('panel/settings#macros', 'Шаблоны обновлены.');
    }

    public static function broadcastForm(): void
    {
        if (!self::guard('manager')) {
            return;
        }
        $reach = array_column(DB::all("SELECT channel, COUNT(*) n FROM contacts WHERE is_blocked = 0 AND channel <> 'web' AND (banned_until IS NULL OR banned_until < NOW()) GROUP BY channel"), 'n', 'channel');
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
        $rows = DB::all("SELECT channel, external_id FROM contacts WHERE is_blocked = 0 AND channel IN ($in) AND (banned_until IS NULL OR banned_until < NOW())", $channels);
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
