<?php
declare(strict_types=1);
// Integration tests against a throwaway MariaDB database. Usage: RELAY_CONFIG=tests/config.php php tests/run.php
require_once dirname(__DIR__) . '/src/bootstrap.php';

use Relay\Bot\TelegramBot;
use Relay\Bot\VkBot;
use Relay\Core\DB;
use Relay\Core\Http;
use Relay\Core\Jobs;
use Relay\Core\Kv;
use Relay\Core\Settings;
use Relay\Domain\Agents;
use Relay\Domain\Contacts;
use Relay\Domain\Consent;
use Relay\Domain\Invites;
use Relay\Domain\Macros;
use Relay\Domain\Tickets;

$dbName = (string) \Relay\Core\Config::get('db.name');
if (!str_contains($dbName, 'test')) {
    fwrite(STDERR, "refusing to run: db.name must contain 'test'\n");
    exit(1);
}

$passed = 0;
$failed = 0;
function check(string $name, bool $ok, string $hint = ''): void
{
    global $passed, $failed;
    $ok ? $passed++ : $failed++;
    echo ($ok ? "  ok   " : "  FAIL ") . $name . ($ok || $hint === '' ? '' : " — $hint") . "\n";
}
function sentTo(string $needle): array
{
    return array_values(array_filter(Http::$sent, static fn($r) => str_contains($r['url'], $needle)));
}
function lastBody(string $method): array
{
    $calls = sentTo($method);
    $last = end($calls);
    if (!$last) {
        return [];
    }
    $json = json_decode((string) $last['body'], true);
    if (is_array($json)) {
        return $json;
    }
    parse_str((string) $last['body'], $form);
    return $form;
}

// fresh schema
foreach (DB::all('SHOW TABLES') as $row) {
    $tables[] = array_values($row)[0];
}
DB::q('SET FOREIGN_KEY_CHECKS = 0');
foreach ($tables ?? [] as $t) {
    DB::q("DROP TABLE `$t`");
}
DB::q('SET FOREIGN_KEY_CHECKS = 1');
ob_start();
require APP_ROOT . '/bin/migrate.php';
ob_end_clean();

Jobs::$inline = true; // run background jobs right away so the assertions see their effects
$messageId = 1000;
Http::fake(static function (string $method, string $url, array $req) use (&$messageId): array {
    if (str_contains($url, 'api.vk.com')) {
        if (str_contains($url, 'users.get')) {
            return ['code' => 200, 'json' => ['response' => [['id' => 7, 'first_name' => 'Ivan', 'last_name' => 'VK', 'screen_name' => 'ivan']]], 'raw' => '', 'error' => ''];
        }
        return ['code' => 200, 'json' => ['response' => ++$messageId], 'raw' => '', 'error' => ''];
    }
    if (str_contains($url, 'getChatMember')) {
        return ['code' => 200, 'json' => ['ok' => true, 'result' => ['status' => 'administrator', 'can_manage_topics' => true]], 'raw' => '', 'error' => ''];
    }
    if (str_contains($url, 'getChat')) {
        return ['code' => 200, 'json' => ['ok' => true, 'result' => ['id' => -100500, 'title' => 'Support', 'is_forum' => true]], 'raw' => '', 'error' => ''];
    }
    if (str_contains($url, 'getMe')) {
        return ['code' => 200, 'json' => ['ok' => true, 'result' => ['id' => 1, 'username' => 'relay_test_bot']], 'raw' => '', 'error' => ''];
    }
    if (str_contains($url, 'createForumTopic')) {
        return ['code' => 200, 'json' => ['ok' => true, 'result' => ['message_thread_id' => 77]], 'raw' => '', 'error' => ''];
    }
    return ['code' => 200, 'json' => ['ok' => true, 'result' => ['message_id' => ++$messageId]], 'raw' => '', 'error' => ''];
});
Settings::set('telegram.token', '123:test');
Settings::set('vk.token', 'vk-test');
Settings::set('vk.group_id', '1');
Settings::set('telegram.staff_chat', '-100500');
Settings::set('telegram.staff_forum', '1');
Settings::set('telegram.can_topics', '1');
Settings::set('telegram.bot_username', 'relay_test_bot');

$admin = Agents::create('Anna', 'admin', 'anna', 'long-password-1', 42);
$tg = static fn(array $msg) => TelegramBot::handle(['update_id' => random_int(1, PHP_INT_MAX), 'message' => $msg + ['message_id' => random_int(1, 99999), 'date' => time()]]);
$customer = ['id' => 555, 'first_name' => 'Petr', 'username' => 'petr', 'language_code' => 'ru', 'is_bot' => false];

echo "Telegram customer flow\n";
$tg(['from' => $customer, 'chat' => ['id' => 555, 'type' => 'private'], 'text' => '/start']);
check('/start greets with a keyboard', isset(lastBody('sendMessage')['reply_markup']));
$tg(['from' => $customer, 'chat' => ['id' => 555, 'type' => 'private'], 'text' => 'Не приходит код']);
check('no ticket before consent (152-FZ)', (int) DB::val('SELECT COUNT(*) FROM tickets') === 0);
check('consent is requested with a button', str_contains(json_encode(lastBody('sendMessage')['reply_markup'] ?? []), 'consent:yes'));
TelegramBot::handle(['update_id' => 2, 'callback_query' => ['id' => 'cbc', 'from' => $customer, 'message' => ['message_id' => 5, 'chat' => ['id' => 555, 'type' => 'private']], 'data' => 'consent:yes']]);
check('consent is logged with version', (int) DB::val('SELECT COUNT(*) FROM consents WHERE version = ? AND revoked_at IS NULL', [Consent::version()]) === 1);
$ticket = DB::row('SELECT * FROM tickets ORDER BY id DESC LIMIT 1');
check('held message becomes the ticket', $ticket !== null && (int) DB::val('SELECT COUNT(*) FROM messages WHERE ticket_id = ? AND body LIKE ?', [$ticket['id'], '%Не приходит код%']) === 1);
check('first message opens a ticket', $ticket !== null && $ticket['status'] === 'open');
check('staff group gets a forum topic', (int) $ticket['staff_topic_id'] === 77);
$tg(['from' => $customer, 'chat' => ['id' => 555, 'type' => 'private'], 'text' => 'Ещё деталь']);
check('follow-up joins the same ticket', (int) DB::val('SELECT COUNT(*) FROM tickets') === 1 && (int) DB::val('SELECT COUNT(*) FROM messages WHERE ticket_id = ?', [$ticket['id']]) >= 2);

echo "Staff replies from the group\n";
Http::$sent = [];
$tg(['from' => ['id' => 42, 'first_name' => 'Anna', 'is_bot' => false], 'chat' => ['id' => -100500, 'type' => 'supergroup', 'is_forum' => true], 'message_thread_id' => 77, 'is_topic_message' => true, 'text' => 'Проверьте спам']);
$toCustomer = array_filter(sentTo('sendMessage'), static fn($r) => (json_decode($r['body'], true)['chat_id'] ?? null) == 555);
check('topic reply is delivered to the customer', count($toCustomer) === 1);
check('reply is signed with name and number', str_contains((string) (json_decode((string) (reset($toCustomer)['body'] ?? '{}'), true)['text'] ?? ''), '#001'));
check('ticket waits for the customer', Tickets::find((int) $ticket['id'])['status'] === 'pending');
Http::$sent = [];
$tg(['from' => ['id' => 42, 'first_name' => 'Anna', 'is_bot' => false], 'chat' => ['id' => -100500, 'type' => 'supergroup', 'is_forum' => true], 'message_thread_id' => 77, 'is_topic_message' => true, 'text' => '// это внутреннее']);
check('// note stays internal', !array_filter(sentTo('sendMessage'), static fn($r) => (json_decode($r['body'], true)['chat_id'] ?? null) == 555) && (int) DB::val('SELECT is_internal FROM messages ORDER BY id DESC LIMIT 1') === 1);
$stranger = ['id' => 999, 'first_name' => 'X', 'is_bot' => false];
$before = (int) DB::val('SELECT COUNT(*) FROM messages');
$tg(['from' => $stranger, 'chat' => ['id' => -100500, 'type' => 'supergroup', 'is_forum' => true], 'message_thread_id' => 77, 'is_topic_message' => true, 'text' => 'я не сотрудник']);
check('non-staff cannot answer tickets', (int) DB::val('SELECT COUNT(*) FROM messages') === $before);

echo "Templates and staff manager\n";
check('template library is seeded', (int) DB::val('SELECT COUNT(*) FROM macros WHERE steps IS NOT NULL') >= 15);
$hello = Macros::byShortcut('hi');
check('templates have shortcuts', $hello !== null);
Http::$sent = [];
$tg(['from' => ['id' => 42, 'first_name' => 'Anna', 'is_bot' => false], 'chat' => ['id' => -100500, 'type' => 'supergroup', 'is_forum' => true], 'message_thread_id' => 77, 'is_topic_message' => true, 'text' => '!hi']);
$toCustomer = array_filter(sentTo('sendMessage'), static fn($r) => (json_decode($r['body'], true)['chat_id'] ?? null) == 555);
$sentText = (string) (json_decode((string) (reset($toCustomer)['body'] ?? '{}'), true)['text'] ?? '');
check('!shortcut sends the template', $toCustomer && !str_contains($sentText, '{') && str_contains($sentText, 'Petr'));
check('template use is counted', (int) DB::val('SELECT uses FROM macros WHERE id = ?', [$hello['id']]) === 1);
$rendered = Macros::render('{first_name}, {ticket}, {agent_no}', Tickets::find((int) $ticket['id']), Contacts::find((int) $ticket['contact_id']), $admin);
check('template variables render', $rendered === 'Petr, #' . $ticket['public_id'] . ', #001', $rendered);
Http::$sent = [];
$tg(['from' => ['id' => 42, 'first_name' => 'Anna', 'is_bot' => false], 'chat' => ['id' => -100500, 'type' => 'supergroup', 'is_forum' => true], 'text' => '/ask очередь']);
check('staff manager answers in the staff group', str_starts_with((string) (lastBody('sendMessage')['text'] ?? ''), '🧭'));
Http::$sent = [];
$tg(['from' => $customer, 'chat' => ['id' => 555, 'type' => 'private'], 'text' => '/ask очередь']);
$leak = array_filter(sentTo('sendMessage'), static fn($r) => str_contains((string) $r['body'], 'без исполнителя'));
check('staff manager stays out of customer chats', !$leak);

echo "Media\n";
Http::$sent = [];
$tg(['from' => $customer, 'chat' => ['id' => 555, 'type' => 'private'], 'photo' => [['file_id' => 'small', 'width' => 90, 'height' => 90], ['file_id' => 'big', 'width' => 1280, 'height' => 720]], 'caption' => 'скрин']);
check('customer photo is stored on the ticket', str_contains((string) DB::val('SELECT attachments FROM messages ORDER BY id DESC LIMIT 1'), 'big'));
check('photo is relayed to the staff topic', (bool) array_filter(Http::$sent, static fn($r) => preg_match('~/(copyMessage|sendPhoto)~', $r['url']) && str_contains((string) $r['body'], '77')));

echo "Close and rating\n";
Http::$sent = [];
Tickets::close(Tickets::find((int) $ticket['id']), $admin);
check('ticket closed', Tickets::find((int) $ticket['id'])['status'] === 'closed');
check('customer gets rating buttons', (bool) array_filter(sentTo('sendMessage'), static fn($r) => str_contains($r['body'], 'rate:')));
TelegramBot::handle(['update_id' => 1, 'callback_query' => ['id' => 'cb', 'from' => $customer, 'message' => ['message_id' => 1, 'chat' => ['id' => 555, 'type' => 'private']], 'data' => "rate:{$ticket['id']}:5"]]);
check('rating saved', (int) Tickets::find((int) $ticket['id'])['rating'] === 5);

echo "VK\n";
Http::$sent = [];
VkBot::handle(['type' => 'message_new', 'object' => ['message' => ['from_id' => 7, 'peer_id' => 7, 'text' => 'Начать']]]);
check('VK start answers with a keyboard', isset(lastBody('messages.send')['keyboard']));
VkBot::handle(['type' => 'message_new', 'object' => ['message' => ['from_id' => 7, 'peer_id' => 7, 'text' => 'Сломалась кнопка']]]);
check('VK asks for consent first', str_contains((string) (lastBody('messages.send')['keyboard'] ?? ''), 'consent'));
VkBot::handle(['type' => 'message_new', 'object' => ['message' => ['from_id' => 7, 'peer_id' => 7, 'text' => 'Принимаю', 'payload' => '{"cmd":"consent"}']]]);
$vkContact = DB::row("SELECT * FROM contacts WHERE channel = 'vk'");
check('VK contact named from users.get', $vkContact && $vkContact['name'] === 'Ivan VK');
$vkTicket = Tickets::activeFor((int) $vkContact['id']);
check('VK message opens a ticket', $vkTicket !== null);
Http::$sent = [];
Tickets::reply($vkTicket, $admin, 'Чиним', 'panel');
check('panel reply reaches VK', str_contains((string) (lastBody('messages.send')['message'] ?? ''), 'Чиним'));
VkBot::handle(['type' => 'message_new', 'object' => ['message' => ['from_id' => -5, 'peer_id' => -5, 'text' => 'бот']]]);
check('VK ignores communities', (int) DB::val("SELECT COUNT(*) FROM contacts WHERE channel = 'vk'") === 1);

echo "Moderation and access\n";
$contact = Contacts::find((int) $ticket['contact_id']);
Contacts::update((int) $contact['id'], ['banned_until' => date('Y-m-d H:i:s', time() + 3600)]);
$tickets = (int) DB::val('SELECT COUNT(*) FROM tickets');
$tg(['from' => $customer, 'chat' => ['id' => 555, 'type' => 'private'], 'text' => 'спам']);
check('banned customer cannot open tickets', (int) DB::val('SELECT COUNT(*) FROM tickets') === $tickets);
Contacts::update((int) $contact['id'], ['banned_until' => null]);

Http::$sent = [];
$tg(['from' => ['id' => 42, 'first_name' => 'Anna', 'is_bot' => false], 'chat' => ['id' => -100500, 'type' => 'supergroup'], 'reply_to_message' => ['message_id' => 1, 'from' => ['id' => 999, 'first_name' => 'Bad', 'is_bot' => false]], 'text' => '/warn флуд']);
check('/warn is recorded', (int) DB::val("SELECT COUNT(*) FROM moderation WHERE action = 'warn' AND user_id = 999") === 1);

$token = Invites::create('invite', 'agent', null, (int) $admin['id'], 24);
$tg(['from' => ['id' => 321, 'first_name' => 'Oleg', 'is_bot' => false], 'chat' => ['id' => 321, 'type' => 'private'], 'text' => "/start join_$token"]);
$oleg = Agents::byTelegram(321);
check('Telegram invite creates an agent', $oleg !== null && $oleg['role'] === 'agent');
check('invite is single-use', Invites::valid($token, 'invite') === null);

echo "Accounts, consent withdrawal, pages\n";
$link = Invites::create('link', null, (int) $oleg['id'], (int) $oleg['id'], 1);
DB::q('UPDATE agents SET telegram_id = NULL WHERE id = ?', [$oleg['id']]);
$tg(['from' => ['id' => 4321, 'first_name' => 'Oleg', 'is_bot' => false], 'chat' => ['id' => 4321, 'type' => 'private'], 'text' => "/start link_$link"]);
check('link token binds Telegram to the agent', (int) Agents::find((int) $oleg['id'])['telegram_id'] === 4321);
check('agents get sequential numbers', (int) Agents::find((int) $oleg['id'])['number'] === 2 && Agents::tag(Agents::find((int) $oleg['id'])) === '#002');
$svg = \Relay\Domain\Avatar::svg('seed1');
check('avatar is a deterministic SVG', str_starts_with($svg, '<svg') && $svg === \Relay\Domain\Avatar::svg('seed1') && $svg !== \Relay\Domain\Avatar::svg('seed2'));
$tg(['from' => $customer, 'chat' => ['id' => 555, 'type' => 'private'], 'text' => '/revoke']);
$c = Contacts::find((int) $ticket['contact_id']);
check('/revoke withdraws consent', $c['consent_version'] === null && (int) DB::val('SELECT COUNT(*) FROM consents WHERE contact_id = ? AND revoked_at IS NOT NULL', [$c['id']]) === 1);
DB::q('UPDATE consents SET revoked_at = NOW() - INTERVAL 31 DAY WHERE contact_id = ?', [$c['id']]);
Consent::purge();
check('data is erased 30 days after withdrawal', Contacts::find((int) $c['id']) === null && (int) DB::val('SELECT COUNT(*) FROM tickets WHERE contact_id = ?', [$c['id']]) === 0);
foreach (['offer', 'privacy', 'consent'] as $doc) {
    ob_start();
    @\Relay\Http\Legal::show($doc);
    $html = (string) ob_get_clean();
    check("legal page /$doc renders with requisites", str_contains($html, '253813304625') && str_contains($html, '<h1>'));
}
ob_start();
@\Relay\Http\Landing::home();
$html = (string) ob_get_clean();
check('landing links the legal documents', str_contains($html, 'legal/privacy') && str_contains($html, 'data-gl'));
$t = hrtime(true);
for ($i = 0; $i < 200; $i++) {
    Macros::render('{name} {ticket}', Tickets::find((int) $vkTicket['id']), $vkContact, $admin);
}
$ms = (hrtime(true) - $t) / 1e6 / 200;
check(sprintf('template render + ticket lookup is fast (%.2f ms)', $ms), $ms < 5);

echo "\n$passed passed, $failed failed\n";
exit($failed ? 1 : 0);
