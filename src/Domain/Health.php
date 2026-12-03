<?php
declare(strict_types=1);

namespace Relay\Domain;

use Relay\AI\Assistant;
use Relay\AI\Gemini;
use Relay\AI\Voice;
use Relay\Channels\Telegram;
use Relay\Channels\Vk;
use Relay\Core\DB;
use Relay\Core\Kv;
use Relay\Core\Settings;

/**
 * Diagnostics for Panel → Settings: every moving part with a plain-language fix.
 * Each check: ['area', 'label', 'state' => ok|warn|fail|off, 'detail', 'fix'].
 */
final class Health
{
    public static function report(bool $live = true): array
    {
        $out = [];
        $add = static function (string $area, string $label, string $state, string $detail = '', string $fix = '') use (&$out) {
            $out[] = compact('area', 'label', 'state', 'detail', 'fix');
        };
        $beat = static fn(string $n) => Kv::age($n);

        // Telegram
        if (!Telegram::enabled()) {
            $add('telegram', 'Бот Telegram', 'off', 'Токен не задан', 'Вставьте токен от @BotFather ниже.');
        } else {
            $me = $live ? Telegram::call('getMe') : null;
            $ok = !$live || ($me['ok'] ?? false);
            $add('telegram', 'Бот Telegram', $ok ? 'ok' : 'fail', $ok ? '@' . Settings::get('telegram.bot_username', '?') : ($me['description'] ?? 'нет ответа от api.telegram.org'), $ok ? '' : 'Проверьте токен или укажите ретранслятор Telegram API.');
            $mode = (string) Settings::get('telegram.mode', 'polling');
            if ($mode === 'polling') {
                $age = $beat('telegram');
                $add('telegram', 'Приём сообщений (long polling)', $age !== null && $age < 90 ? 'ok' : 'fail',
                    $age === null ? 'демон ни разу не запускался' : 'последний цикл ' . $age . ' с назад',
                    $age !== null && $age < 90 ? '' : 'На сервере: systemctl restart relay-poller@telegram');
            } else {
                $wh = $live ? (Telegram::call('getWebhookInfo')['result'] ?? []) : [];
                $err = (string) ($wh['last_error_message'] ?? '');
                $add('telegram', 'Приём сообщений (вебхук)', $err === '' ? 'ok' : 'fail', $err !== '' ? $err . ', в очереди ' . ($wh['pending_update_count'] ?? 0) : ($wh['url'] ?? ''), $err !== '' ? 'Переключите режим на long polling — он не требует входящих соединений.' : '');
            }
            $chat = StaffDesk::chatId();
            if ($chat === null) {
                $add('telegram', 'Группа команды', 'warn', 'не привязана', 'Добавьте бота в группу администратором и отправьте там /bind.');
            } else {
                $title = (string) Settings::get('telegram.staff_title', (string) $chat);
                $forum = Settings::bool('telegram.staff_forum');
                $topics = Settings::bool('telegram.can_topics', true);
                $add('telegram', 'Группа команды', $forum && !$topics ? 'warn' : 'ok',
                    $title . ' · ' . ($forum ? ($topics ? 'тема на каждый тикет' : 'нет права «Управление темами» — тикеты карточками') : 'карточки + реплаи'),
                    $forum && !$topics ? 'Настройки группы → Администраторы → бот → включите «Управление темами». Проверка — раз в 10 минут или /bind.' : '');
            }
            $unlinked = (int) DB::val('SELECT COUNT(*) FROM agents WHERE is_active = 1 AND telegram_id IS NULL');
            if ($unlinked) {
                $add('telegram', 'Аккаунты сотрудников', 'warn', "без Telegram: $unlinked", 'Команда → «Привязать Telegram»: без привязки сотрудник не может отвечать из группы.');
            }
        }

        // VK
        if (!Vk::enabled()) {
            $add('vk', 'Сообщество ВКонтакте', 'off', 'не подключено', 'Вставьте ключ доступа сообщества и нажмите «Подключить».');
        } else {
            $age = $beat('vk');
            $add('vk', 'Сообщество ВКонтакте', $age !== null && $age < 90 ? 'ok' : 'fail', 'club' . Settings::get('vk.group_id', '?') . ($age !== null ? ' · Long Poll ' . $age . ' с назад' : ' · Long Poll не запущен'), $age !== null && $age < 90 ? '' : 'systemctl restart relay-poller@vk');
        }

        // Background jobs
        $age = $beat('jobs');
        $add('core', 'Фоновые задачи', $age !== null && $age < 30 ? 'ok' : 'warn', $age === null ? 'демон не запущен — задачи выполняются прямо в запросе (медленнее)' : 'активен, ' . (int) DB::val('SELECT COUNT(*) FROM jobs WHERE done_at IS NULL') . ' в очереди', $age !== null && $age < 30 ? '' : 'systemctl restart relay-poller@jobs');
        $age = $beat('worker');
        $add('core', 'Планировщик (SLA, автозакрытие)', $age !== null && $age < 180 ? 'ok' : 'warn', $age === null ? 'cron не запускался' : 'последний запуск ' . $age . ' с назад');
        $stuck = (int) DB::val('SELECT COUNT(*) FROM outbox WHERE sent_at IS NULL AND attempts >= 3');
        if ($stuck) {
            $add('core', 'Недоставленные сообщения', 'warn', "$stuck сообщений не уходят после 3 попыток", 'Обычно клиент заблокировал бота. Подробности — storage/logs.');
        }

        // AI
        if (!Settings::bool('ai.enabled')) {
            $add('ai', 'ИИ-помощник', 'off', 'выключен');
        } elseif (Assistant::providers() === []) {
            $add('ai', 'ИИ-помощник', 'fail', 'нет ключа', 'Добавьте ключ Gemini (aistudio.google.com) или OpenAI-совместимый.');
        } else {
            $down = (int) Kv::get('ai.down_until', '0');
            [$t, $err] = array_pad(explode('|', (string) Kv::get('ai.last_error', ''), 2), 2, '');
            [$okT, $okP] = array_pad(explode('|', (string) Kv::get('ai.last_ok', ''), 2), 2, '');
            $recentErr = $t !== '' && (int) $t > (int) $okT;
            $add('ai', 'ИИ-помощник', $down > time() ? 'fail' : ($recentErr ? 'warn' : 'ok'),
                implode(' → ', Assistant::providers()) . ($okT ? ' · последний успешный ответ ' . date('d.m H:i', (int) $okT) . " ($okP)" : '') . ($recentErr ? ' · ошибка: ' . mb_substr($err, 0, 140) : ''),
                $down > time() ? 'Пауза до ' . date('H:i', $down) . ' после нескольких ошибок подряд. Проверьте ключ кнопкой «Проверить ИИ».' : ($recentErr && stripos($err, 'location') !== false ? 'Google не работает с российских IP: укажите ретранслятор Gemini или прокси.' : ''));
        }
        if (Settings::bool('voice.enabled')) {
            $add('ai', 'Голос ' . Settings::get('voice.name', 'Kore'), Voice::enabled() ? 'ok' : 'fail', Voice::enabled() ? 'движки: ' . implode(' → ', array_map(static fn($e) => Voice::ENGINES[$e], Voice::engines())) . ' · кэш: ' . count(glob(APP_ROOT . '/storage/voice/*.ogg') ?: []) . ' фраз' : (Voice::ffmpeg() ? 'нужен ключ SpeechKit или Gemini' : 'нет ffmpeg на сервере'));
        }

        // Legal
        $op = Consent::operator();
        $add('legal', 'Документы 152-ФЗ', Consent::required() ? 'ok' : 'warn',
            'оператор: ' . $op['short'] . ', ИНН ' . $op['inn'] . ' · версия ' . $op['version'] . ' · согласий: ' . (int) DB::val('SELECT COUNT(*) FROM consents WHERE revoked_at IS NULL'),
            Consent::required() ? '' : 'Запрос согласия выключен — включите его, иначе обработка данных идёт без правового основания.');
        return $out;
    }

    /** Short version for /api/health (no secrets, no live API calls). */
    public static function summary(): array
    {
        $s = [];
        foreach (['telegram', 'vk', 'jobs', 'worker'] as $n) {
            $age = Kv::age($n);
            $s[$n] = $age === null ? null : $age;
        }
        return $s;
    }
}
