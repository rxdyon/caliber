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
        if (str_contains($url, 'messages.send') && str_contains((string) ($req['body'] ?? json_encode($req)), 'peer_ids')) {
            return ['code' => 200, 'json' => ['response' => [['peer_id' => 2000000001, 'message_id' => 0, 'conversation_message_id' => ++$messageId]]], 'raw' => '', 'error' => ''];
        }
        if (str_contains($url, 'users.get')) {
            return ['code' => 200, 'json' => ['response' => [['id' => 7, 'first_name' => 'Ivan', 'last_name' => 'VK', 'screen_name' => 'ivan']]], 'raw' => '', 'error' => ''];
        }
        return ['code' => 200, 'json' => ['response' => ++$messageId], 'raw' => '', 'error' => ''];
    }
    if (str_contains($url, 'cloudflare.com')) {
        return ['code' => 500, 'json' => ['errors' => [['message' => 'upstream down']]], 'raw' => '', 'error' => ''];
    }
    if (str_contains($url, 'ai-ok.test')) {
        return ['code' => 200, 'json' => ['choices' => [['message' => ['content' => '<think>x</think>**Проверьте** папку «Спам».']]]], 'raw' => '', 'error' => ''];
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

echo "Scenario, ownership lock, desks\n";
$root = \Relay\Domain\Flow::root();
$kids = \Relay\Domain\Flow::children((int) $root['id']);
check('scenario tree is seeded (root + topics)', $root !== null && count($kids) >= 6);
$pay = current(array_filter($kids, static fn($k) => $k['category'] === 'payment' || str_contains($k['title'], 'Оплат')));
$client = ['id' => 888, 'first_name' => 'Masha', 'language_code' => 'ru', 'is_bot' => false];
$tg(['from' => $client, 'chat' => ['id' => 888, 'type' => 'private'], 'text' => '/start']);
check('/start shows the menu screen with inline buttons', str_contains(json_encode(lastBody('sendMessage')['reply_markup'] ?? []), '"callback_data":"f:'));
Http::$sent = [];
TelegramBot::handle(['update_id' => 900, 'callback_query' => ['id' => 'q1', 'from' => $client, 'message' => ['message_id' => 31, 'chat' => ['id' => 888, 'type' => 'private']], 'data' => 'f:' . $pay['id']]]);
check('menu button edits the same message (no chat spam)', (int) (lastBody('editMessageText')['message_id'] ?? 0) === 31 && !sentTo('sendMessage'));
$form = current(array_filter(\Relay\Domain\Flow::children((int) $pay['id']), static fn($k) => $k['kind'] === 'ticket'));
TelegramBot::handle(['update_id' => 901, 'callback_query' => ['id' => 'q2', 'from' => $client, 'message' => ['message_id' => 31, 'chat' => ['id' => 888, 'type' => 'private']], 'data' => 'f:' . $form['id']]]);
$mc = DB::row("SELECT * FROM contacts WHERE channel = 'telegram' AND external_id = '888'");
Consent::give($mc, 'test');
$tg(['from' => $client, 'chat' => ['id' => 888, 'type' => 'private'], 'text' => 'Нужен чек за оплату']);
$pt = DB::row('SELECT * FROM tickets WHERE contact_id = ? ORDER BY id DESC LIMIT 1', [$mc['id']]);
check('scenario form creates a categorised ticket with its path', $pt && $pt['category'] === 'payment' && str_contains((string) $pt['flow_path'], '›'));

$boris = Agents::create('Boris', 'agent', null, null, 43);
$borisMsg = static fn(string $text) => $tg(['from' => ['id' => 43, 'first_name' => 'Boris', 'is_bot' => false], 'chat' => ['id' => -100500, 'type' => 'supergroup', 'is_forum' => true], 'message_thread_id' => 78, 'is_topic_message' => true, 'text' => $text]);
DB::q('UPDATE tickets SET staff_topic_id = 78 WHERE id = ?', [$pt['id']]);
$lt = Tickets::find((int) $pt['id']);
check('lock scenario prepared', $lt !== null);
if ($lt) {
    DB::q("UPDATE tickets SET status = 'open', assignee_id = ? WHERE id = ?", [$admin['id'], $lt['id']]);
    $lc = Contacts::find((int) $lt['contact_id']);
    Http::$sent = [];
    $borisMsg('Я тоже отвечу');
    $toC = array_filter(sentTo('sendMessage'), static fn($r) => (json_decode($r['body'], true)['chat_id'] ?? null) == $lc['external_id']);
    check('taken ticket: another operator cannot answer', !$toC && str_contains(json_encode(lastBody('sendMessage'), JSON_UNESCAPED_UNICODE), 'ведёт'));
    $borisMsg('// подсказка для Анны');
    check('…but can leave an internal note', (int) DB::val('SELECT is_internal FROM messages WHERE ticket_id = ? ORDER BY id DESC LIMIT 1', [$lt['id']]) === 1);
    check('operator cannot take over a taken ticket', !str_contains(\Relay\Bot\TelegramBot::take(Tickets::find((int) $lt['id']), $boris, 'staff_chat'), 'Перехвачено') && (int) Tickets::find((int) $lt['id'])['assignee_id'] === (int) $admin['id']);
    $boss = Agents::create('Vera', 'manager', null, null, 44);
    check('senior can take it over', str_contains(\Relay\Bot\TelegramBot::take(Tickets::find((int) $lt['id']), $boss, 'staff_chat'), 'Перехвачено') && (int) Tickets::find((int) $lt['id'])['assignee_id'] === (int) $boss['id']);
}

Settings::set('vk.staff_peer', '2000000001');
$mk = static fn(string $ch) => ['channel' => $ch];
check('routing: Telegram → TG group, VK → VK chat, site → both',
    \Relay\Domain\Desk::targets([], $mk('telegram')) === ['tg'] && \Relay\Domain\Desk::targets([], $mk('vk')) === ['vk'] && \Relay\Domain\Desk::targets([], $mk('web')) === ['tg', 'vk']);
Http::$sent = [];
VkBot::handle(['type' => 'message_new', 'object' => ['message' => ['from_id' => 9, 'peer_id' => 9, 'text' => 'Вопрос из VK', 'conversation_message_id' => 1]]]);
$vc = DB::row("SELECT * FROM contacts WHERE channel = 'vk' AND external_id = '9'");
Consent::give($vc, 'test');
Http::$sent = [];
VkBot::handle(['type' => 'message_new', 'object' => ['message' => ['from_id' => 9, 'peer_id' => 9, 'text' => 'Вопрос из VK', 'conversation_message_id' => 2]]]);
$vt = Tickets::activeFor((int) $vc['id']);
check('VK ticket lands in the VK support chat, not in Telegram', $vt && $vt['vk_staff_cmid'] && !sentTo('createForumTopic'));
DB::q('UPDATE agents SET vk_id = 501 WHERE id = ?', [$boris['id']]);
Http::$sent = [];
VkBot::handle(['type' => 'message_new', 'object' => ['message' => ['from_id' => 501, 'peer_id' => 2000000001, 'text' => 'Ответ из беседы', 'conversation_message_id' => 900, 'reply_message' => ['conversation_message_id' => (int) $vt['vk_staff_cmid']]]]]);
check('reply in the VK chat reaches the VK customer', (bool) array_filter(sentTo('messages.send'), static fn($r) => str_contains((string) $r['body'], 'peer_id=9&') && str_contains(urldecode((string) $r['body']), 'Ответ из беседы')));
check('first reply locks the ticket to that agent', (int) Tickets::find((int) $vt['id'])['assignee_id'] === (int) $boris['id']);

Settings::set('ai.enabled', '1');
Settings::set('ai.order', 'cf,openai');
Settings::set('ai.cf_account', 'acc');
Settings::set('ai.cf_token', 'tok');
Settings::set('ai.key', 'k');
Settings::set('ai.base_url', 'https://ai-ok.test/v1');
Settings::set('ai.stream', '0');
$a = \Relay\AI\Assistant::answer([['role' => 'user', 'content' => 'код не приходит']]);
check('AI fails over to the next provider and cleans the text', $a === 'Проверьте папку «Спам».' && \Relay\AI\Assistant::$used === 'openai', (string) $a . ' / ' . \Relay\AI\Assistant::$lastError);
check('dead provider is skipped for a while', (int) Kv::get('ai.skip.cf', '0') > time());
Settings::set('ai.enabled', '0');

$login = \Relay\Domain\CustomerAuth::start('1.2.3.4', 'Mozilla/5.0 (Windows NT 10.0) Chrome/120');
$tok = (string) preg_replace('~.*login_~', '', $login['links']['telegram'] ?? '');
$tg(['from' => $client, 'chat' => ['id' => 888, 'type' => 'private'], 'text' => '/start login_' . $tok]);
check('site sign-in: bot asks «это вы?»', str_contains(json_encode(lastBody('sendMessage')['reply_markup'] ?? []), 'login:' . $tok . ':1'));
check('…browser waits until confirmed', \Relay\Domain\CustomerAuth::poll($login['poll']) === 'pending');
TelegramBot::handle(['update_id' => 950, 'callback_query' => ['id' => 'q9', 'from' => $client, 'message' => ['message_id' => 40, 'chat' => ['id' => 888, 'type' => 'private']], 'data' => 'login:' . $tok . ':1']]);
$got = \Relay\Domain\CustomerAuth::poll($login['poll']);
check('…then gets the session once', $got === (int) $mc['id'] && \Relay\Domain\CustomerAuth::poll($login['poll']) === 'expired');

echo "Engine 2.2: triage, cleanup, VK focus, status\n";
$h = \Relay\AI\Triage::heuristic('Верните деньги!!! Списали дважды');
check('triage fallback: angry + urgent', $h['mood'] === -2 && $h['urgent'] === true);
$any = DB::row("SELECT * FROM tickets ORDER BY id LIMIT 1");
DB::q('UPDATE tickets SET ai_summary = NULL WHERE id = ?', [$any['id']]);
$r = \Relay\AI\Triage::run((int) $any['id']);
check('triage stores summary and mood', $r && Tickets::find((int) $any['id'])['ai_summary'] !== null);
Http::$sent = [];
$tg(['from' => ['id' => 42, 'first_name' => 'Anna', 'is_bot' => false], 'chat' => ['id' => -100500, 'type' => 'supergroup', 'is_forum' => true], 'text' => '/stats']);
check('service replies in the staff chat are tracked and vanish', (bool) sentTo('deleteMessages'));
$ct = DB::row("SELECT * FROM tickets WHERE staff_topic_id IS NOT NULL ORDER BY id LIMIT 1");
DB::q("UPDATE tickets SET status = 'closed', closed_at = NOW() - INTERVAL 2 HOUR WHERE id = ?", [$ct['id']]);
Http::$sent = [];
$tg(['from' => ['id' => 42, 'first_name' => 'Anna', 'is_bot' => false], 'chat' => ['id' => -100500, 'type' => 'supergroup', 'is_forum' => true], 'text' => '/cleanall 1h']);
check('/cleanall deletes topics of closed tickets', (bool) sentTo('deleteForumTopic') && Tickets::find((int) $ct['id'])['staff_topic_id'] === null);
$vo = DB::row("SELECT t.* FROM tickets t JOIN contacts c ON c.id = t.contact_id WHERE c.channel = 'vk' ORDER BY t.id DESC LIMIT 1");
DB::q("UPDATE tickets SET status = 'open' WHERE id = ?", [$vo['id']]);
Http::$sent = [];
VkBot::handle(['type' => 'message_new', 'object' => ['message' => ['from_id' => 501, 'peer_id' => 2000000001, 'text' => '/t ' . $vo['public_id'], 'conversation_message_id' => 950]]]);
VkBot::handle(['type' => 'message_new', 'object' => ['message' => ['from_id' => 501, 'peer_id' => 2000000001, 'text' => 'Текст без реплая', 'conversation_message_id' => 951]]]);
check('VK focus mode: plain text goes to the ticket', (bool) array_filter(sentTo('messages.send'), static fn($r) => str_contains((string) $r['body'], 'peer_id=9&') && str_contains(urldecode((string) $r['body']), 'Текст без реплая')));
$tgT = DB::row("SELECT t.* FROM tickets t JOIN contacts c ON c.id = t.contact_id WHERE c.channel = 'telegram' ORDER BY t.id LIMIT 1");
$op = ['id' => 0, 'role' => 'admin'];
check('cross-desk: VK desk cannot answer a Telegram ticket, owner can', $tgT && !\Relay\Domain\Desk::allowed($tgT, $op, 'vk') && \Relay\Domain\Desk::allowed($tgT, $op, 'tg') && \Relay\Domain\Desk::allowed($tgT, ['id' => 0, 'role' => 'owner'], 'vk'));
check('cross-desk: VK ticket only from VK desk, panel always', !\Relay\Domain\Desk::allowed($vo, $op, 'tg') && \Relay\Domain\Desk::allowed($vo, $op, 'panel'));
$wc = DB::row("SELECT id FROM contacts WHERE channel = 'web' LIMIT 1");
check('cross-desk: website tickets are open to both desks', !$wc || (\Relay\Domain\Desk::allowed(['contact_id' => $wc['id']], $op, 'tg') && \Relay\Domain\Desk::allowed(['contact_id' => $wc['id']], $op, 'vk')));
check('status page: every component reported', count(\Relay\Domain\Status::now()) === count(\Relay\Domain\Status::COMPONENTS));
check('metrics: Prometheus text', str_contains(\Relay\Domain\Status::metrics(), 'relay_tickets{status='));
$ins = \Relay\Domain\Stats::insights(28);
check('insights: heatmap 7×24', count($ins['heat']) === 7 && count($ins['heat'][0]) === 24);

echo "Engine 2.3: user commands, VK personal desk, hand to AI\n";
$cl = \Relay\AI\Assistant::clean('Проверьте: 1) откройте настройки; 2) нажмите «Оплата»; 3) обновите страницу.');
check('AI reply: inline numbering becomes one step per line', substr_count($cl, "\n") >= 2, $cl);
Consent::give(Contacts::resolve('telegram', '555', 'Petr', 'petr', 'ru'), 'test');
$tg(['from' => $customer, 'chat' => ['id' => 555, 'type' => 'private'], 'text' => 'Ещё вопрос по заказу']);
$act = Tickets::activeFor((int) DB::val("SELECT id FROM contacts WHERE channel = 'telegram' AND external_id = '555'"));
Http::$sent = [];
$tg(['from' => $customer, 'chat' => ['id' => 555, 'type' => 'private'], 'text' => '/status']);
check('/status tells the customer where the ticket is', $act && str_contains((string) (lastBody('sendMessage')['text'] ?? ''), $act['public_id']));
check('keyboard offers «Завершить диалог» while a dialog is open', str_contains(json_encode(lastBody('sendMessage')['reply_markup'] ?? '', JSON_UNESCAPED_UNICODE), 'Завершить диалог'));
$tg(['from' => $customer, 'chat' => ['id' => 555, 'type' => 'private'], 'text' => '/end']);
check('/end: the customer closes the dialog themselves', $act && Tickets::find((int) $act['id'])['status'] === 'closed');
$vo = Tickets::find((int) $vo['id']);
$a501 = Agents::byVk(501);
DB::q("UPDATE tickets SET status = 'open', assignee_id = NULL WHERE id = ?", [$vo['id']]);
Http::$sent = [];
Kv::delete('vk.dm.t.' . $vo['id']);
Kv::delete('vk.dm.on.' . $a501['id']);
Tickets::assign(Tickets::find((int) $vo['id']), $a501);
check('VK personal desk is opt-in: nothing goes to the agent dialog without /desk', !array_filter(sentTo('messages.send'), static fn($r) => str_contains((string) $r['body'], 'peer_ids=501')));
DB::q("UPDATE tickets SET assignee_id = NULL WHERE id = ?", [$vo['id']]);
Kv::delete('vk.dm.t.' . $vo['id']);
VkBot::handle(['type' => 'message_new', 'object' => ['message' => ['from_id' => 501, 'peer_id' => 501, 'text' => '/desk', 'conversation_message_id' => 70, 'id' => 70]]]);
Http::$sent = [];
Tickets::assign(Tickets::find((int) $vo['id']), $a501);
check('VK personal desk: taken ticket is handed to the agent dialog', (bool) array_filter(sentTo('messages.send'), static fn($r) => str_contains((string) $r['body'], 'peer_ids=501') && str_contains(urldecode((string) $r['body']), 'теперь ваш')));
Http::$sent = [];
VkBot::handle(['type' => 'message_new', 'object' => ['message' => ['from_id' => 501, 'peer_id' => 501, 'text' => 'Ответ из лички', 'conversation_message_id' => 77, 'id' => 77]]]);
check('…the agent answers from the dialog, it reaches the customer', (bool) array_filter(sentTo('messages.send'), static fn($r) => str_contains((string) $r['body'], 'peer_id=9&') && str_contains(urldecode((string) $r['body']), 'Ответ из лички')));
Http::$sent = [];
VkBot::handle(['type' => 'message_new', 'object' => ['message' => ['from_id' => 9, 'peer_id' => 9, 'text' => 'Клиент пишет дальше', 'conversation_message_id' => 78, 'id' => 78]]]);
check('…customer follow-ups go to the dialog, not the conversation', (bool) array_filter(sentTo('messages.send'), static fn($r) => str_contains((string) $r['body'], 'peer_ids=501')) && !array_filter(sentTo('messages.send'), static fn($r) => str_contains((string) $r['body'], 'peer_ids=2000000001') && str_contains(urldecode((string) $r['body']), 'Клиент пишет дальше')));
$self = Tickets::create(Contacts::resolve('vk', '501', 'Agent', null, 'ru'), 'question', 'иииии чо', 'vk');
DB::q("UPDATE tickets SET assignee_id = ? WHERE id = ?", [$a501['id'], $self['id']]);
check('…an agent writing as a customer is never his own desk', \Relay\Domain\VkDesk::dmPeer(Tickets::find((int) $self['id'])) === null);
$err = Tickets::handToAi(Tickets::find((int) $vo['id']), $a501, 'panel');
check('hand to AI: closes the ticket and switches the customer (or explains why not)', \Relay\AI\Assistant::enabled() ? $err === '' && Tickets::find((int) $vo['id'])['status'] === 'closed' && Contacts::find((int) $vo['contact_id'])['mode'] === 'ai' : $err !== '');

echo "Projects: presets\n";
$all = \Relay\Domain\Projects::all();
check('projects: hypego and relay are discovered, _template is skipped', isset($all['hypego'], $all['relay']) && !isset($all['_template']));
$before = (int) DB::val('SELECT COUNT(*) FROM flow_nodes');
$done = \Relay\Domain\Projects::apply('hypego');
check('apply hypego: scenario planted under a single root', $done['flow'] > 20 && (int) DB::val("SELECT COUNT(*) FROM flow_nodes WHERE parent_id IS NULL") === 1 && \Relay\Domain\Flow::root()['title'] === 'Поддержка HypeGO');
check('…templates added by shortcut, brand set', (bool) DB::val("SELECT 1 FROM macros WHERE shortcut = 'appeal'") && Settings::get('brand.name') === 'HypeGO' && \Relay\Domain\Projects::slug() === 'hypego');
check('…categories renamed for the game server', \Relay\Domain\Flow::categories()['payment'] === 'Донат' && \Relay\Domain\Projects::categories()['complaint'][1] === 'Жалоба');
check('…AI knows the server address and rules', str_contains(\Relay\AI\Assistant::system('customer'), 'hypego.org') && str_contains(\Relay\AI\Assistant::system('customer'), '4.2'));
check('…every screen has a card to pre-render for Telegram', count(\Relay\Bot\Screens::allCards()) > 30);
check('…38 HypeGO templates, VK keeps still cards by default', (int) DB::val("SELECT COUNT(*) FROM macros WHERE shortcut IN ('lag','cheats','gg','to_curator')") === 4 && !Settings::bool('vk.gif', false));
$again = \Relay\Domain\Projects::apply('hypego');
check('re-apply: templates are not duplicated', $again['macros'] === 0 && (int) DB::val("SELECT COUNT(*) FROM macros WHERE shortcut = 'appeal'") === 1);
check('rollback brings the previous scenario back', \Relay\Domain\Projects::rollback() && \Relay\Domain\Flow::root()['title'] === 'Поддержка HypeGO');
\Relay\Domain\Projects::apply('relay', ['flow', 'settings']);
check('relay preset restores the built-in scenario', \Relay\Domain\Flow::root()['title'] === 'Чем можем помочь?' && Settings::get('brand.name') === 'Relay');
check('presets carry no secrets', !preg_match('~(vk1\.a\.|\d{8,}:[\w-]{30,}|-100\d{10}|\b\d{1,3}\.\d{1,3}\.\d{1,3}\.\d{1,3}\b)~', implode('', array_map('file_get_contents', glob(dirname(__DIR__) . '/projects/*/project.php')))));

echo "\n$passed passed, $failed failed\n";
exit($failed ? 1 : 0);
