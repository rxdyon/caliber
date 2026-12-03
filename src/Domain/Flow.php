<?php
declare(strict_types=1);

namespace Relay\Domain;

use Relay\Core\DB;

/**
 * Multi-level bot scenario: a tree of screens edited in the panel.
 *
 *   menu   — a screen with buttons to child nodes
 *   answer — ready answer (self-service) with «Помогло» / «Написать оператору»
 *   ticket — asks for a description, the next message becomes a ticket of `category`
 *   ai     — switches the chat to the AI assistant
 *   link   — URL button
 *   action — built-in: tickets | terms | lang | human
 *
 * Each node counts views / «helped» / escalations, so the team sees which answers work.
 */
final class Flow
{
    public const KINDS = ['menu' => 'Меню', 'answer' => 'Готовый ответ', 'ticket' => 'Форма → тикет', 'ai' => 'ИИ-помощник', 'link' => 'Ссылка', 'action' => 'Действие'];
    public const ACTIONS = ['tickets' => 'Мои обращения', 'terms' => 'Документы', 'lang' => 'Сменить язык', 'human' => 'Позвать оператора'];
    public const CATEGORIES = ['question' => 'Вопрос', 'payment' => 'Оплата', 'account' => 'Аккаунт', 'bug' => 'Ошибка', 'idea' => 'Идея', 'complaint' => 'Жалоба'];
    public const TONES = ['violet', 'green', 'sky', 'amber', 'rose', 'mint'];

    private static array $cache = [];

    public static function flush(): void
    {
        self::$cache = [];
    }

    /** Ticket categories with the current project's names. */
    public static function categories(): array
    {
        return array_map(static fn($c) => $c[1], Projects::categories());
    }

    public static function root(): array
    {
        $root = DB::row("SELECT * FROM flow_nodes WHERE slug = 'root'");
        if (!$root) {
            self::seed();
            $root = DB::row("SELECT * FROM flow_nodes WHERE slug = 'root'");
        }
        return $root;
    }

    public static function find(int $id): ?array
    {
        return self::$cache[$id] ??= DB::row('SELECT * FROM flow_nodes WHERE id = ?', [$id]);
    }

    public static function children(int $id, bool $all = false): array
    {
        return DB::all('SELECT * FROM flow_nodes WHERE parent_id = ?' . ($all ? '' : ' AND is_active = 1') . ' ORDER BY sort, id', [$id]);
    }

    /** Ancestors from the root down to the node (inclusive). */
    public static function trail(array $node): array
    {
        $out = [$node];
        $guard = 0;
        while ($node['parent_id'] && $guard++ < 12) {
            $node = self::find((int) $node['parent_id']);
            if (!$node) {
                break;
            }
            array_unshift($out, $node);
        }
        return $out;
    }

    public static function title(array $n, string $lang = 'ru'): string
    {
        return $lang === 'en' && !empty($n['title_en']) ? (string) $n['title_en'] : (string) $n['title'];
    }

    public static function body(array $n, string $lang = 'ru'): string
    {
        return (string) ($lang === 'en' && !empty($n['body_en']) ? $n['body_en'] : ($n['body'] ?? ''));
    }

    public static function label(array $n, string $lang = 'ru'): string
    {
        return trim(($n['emoji'] !== '' ? $n['emoji'] . ' ' : '') . self::title($n, $lang));
    }

    /** "Оплата › Возврат" — for ticket subjects and the staff card. */
    public static function pathText(array $node, string $lang = 'ru'): string
    {
        $t = array_slice(self::trail($node), 1);
        return implode(' › ', array_map(static fn($n) => self::title($n, $lang), $t));
    }

    public static function hit(int $id, string $field): void
    {
        if (in_array($field, ['views', 'helped', 'escalated'], true)) {
            DB::q("UPDATE flow_nodes SET $field = $field + 1 WHERE id = ?", [$id]);
        }
    }

    /** Whole tree for the panel editor. */
    public static function tree(): array
    {
        self::root();
        $rows = DB::all('SELECT * FROM flow_nodes ORDER BY sort, id');
        $by = [];
        foreach ($rows as $r) {
            $by[(int) ($r['parent_id'] ?? 0)][] = $r;
        }
        $build = static function (int $parent) use (&$build, $by): array {
            return array_map(static fn($r) => $r + ['children' => $build((int) $r['id'])], $by[$parent] ?? []);
        };
        return $build(0);
    }

    public static function save(array $in, ?int $id = null): int
    {
        $data = [
            'kind'      => isset(self::KINDS[$in['kind'] ?? '']) ? $in['kind'] : 'menu',
            'emoji'     => mb_substr(trim((string) ($in['emoji'] ?? '')), 0, 8),
            'title'     => mb_substr(trim((string) ($in['title'] ?? '')), 0, 80) ?: 'Без названия',
            'title_en'  => mb_substr(trim((string) ($in['title_en'] ?? '')), 0, 80) ?: null,
            'body'      => trim((string) ($in['body'] ?? '')) ?: null,
            'body_en'   => trim((string) ($in['body_en'] ?? '')) ?: null,
            'category'  => isset(self::categories()[$in['category'] ?? '']) ? $in['category'] : null,
            'target'    => trim((string) ($in['target'] ?? '')) ?: null,
            'tone'      => in_array($in['tone'] ?? '', self::TONES, true) ? $in['tone'] : 'violet',
            'is_active' => !empty($in['is_active']) ? 1 : 0,
        ];
        if ($data['kind'] === 'link' && $data['target'] !== null && !preg_match('~^https?://~i', $data['target'])) {
            $data['target'] = null;
        }
        if ($data['kind'] === 'answer' && $data['body']) {
            \Relay\Core\Jobs::push('voice_warm', [], 2);
        }
        \Relay\Core\Jobs::push('cards_warm', [], 3); // the new card is animated before anyone opens it
        if ($id) {
            $sets = implode(', ', array_map(static fn($k) => "$k = ?", array_keys($data)));
            DB::q("UPDATE flow_nodes SET $sets WHERE id = ?", [...array_values($data), $id]);
            self::$cache = [];
            return $id;
        }
        $parent = (int) ($in['parent_id'] ?? 0) ?: (int) self::root()['id'];
        $data['parent_id'] = $parent;
        $data['sort'] = (int) DB::val('SELECT COALESCE(MAX(sort), 0) + 10 FROM flow_nodes WHERE parent_id = ?', [$parent]);
        return (int) DB::insert('flow_nodes', $data);
    }

    public static function move(int $id, int $dir): void
    {
        $n = self::find($id);
        if (!$n || !$n['parent_id']) {
            return;
        }
        $sib = self::children((int) $n['parent_id'], true);
        $ids = array_map(static fn($r) => (int) $r['id'], $sib);
        $i = array_search($id, $ids, true);
        $j = $i + ($dir < 0 ? -1 : 1);
        if ($i === false || !isset($ids[$j])) {
            return;
        }
        [$ids[$i], $ids[$j]] = [$ids[$j], $ids[$i]];
        foreach ($ids as $k => $nid) {
            DB::q('UPDATE flow_nodes SET sort = ? WHERE id = ?', [($k + 1) * 10, $nid]);
        }
        self::$cache = [];
    }

    public static function delete(int $id): void
    {
        DB::q("DELETE FROM flow_nodes WHERE id = ? AND (slug IS NULL OR slug <> 'root')", [$id]);
        self::$cache = [];
    }

    /** Default scenario: a sensible support tree the owner can edit. */
    public static function seed(): void
    {
        if (DB::val("SELECT id FROM flow_nodes WHERE slug = 'root'")) {
            return;
        }
        $root = (int) DB::insert('flow_nodes', [
            'slug' => 'root', 'kind' => 'menu', 'emoji' => '🏠', 'title' => 'Чем можем помочь?', 'title_en' => 'How can we help?', 'tone' => 'violet', 'sort' => 0,
            'body' => 'Выберите тему — подскажем сразу или передадим специалисту. Можно и просто написать вопрос сообщением.',
            'body_en' => 'Pick a topic — we will help right away or pass it to a specialist. You can also just type your question.',
        ]);
        $add = static function (int $parent, array $n, int $sort) {
            return (int) DB::insert('flow_nodes', $n + ['parent_id' => $parent, 'sort' => $sort, 'tone' => $n['tone'] ?? 'violet']);
        };
        $pay = $add($root, ['kind' => 'menu', 'emoji' => '💳', 'title' => 'Оплата и подписка', 'title_en' => 'Billing', 'tone' => 'green', 'body' => 'Что случилось с оплатой?', 'body_en' => 'What happened with the payment?'], 10);
        $add($pay, ['kind' => 'answer', 'emoji' => '⏳', 'title' => 'Оплатил, но доступа нет', 'title_en' => 'Paid but no access', 'category' => 'payment', 'tone' => 'green',
            'body' => "Обычно доступ открывается в течение 5 минут после оплаты.\n\n1) Обновите страницу или перезапустите приложение\n2) Проверьте, что вошли в тот же аккаунт, с которого платили\n3) Найдите письмо с чеком — в нём номер заказа\n\nЕсли через 15 минут доступа нет — нажмите «Написать оператору» и приложите чек.",
            'body_en' => "Access usually opens within 5 minutes after payment.\n\n1) Refresh the page or restart the app\n2) Make sure you are signed in to the account you paid from\n3) Find the receipt email — it has the order number\n\nStill nothing after 15 minutes? Tap «Contact an agent» and attach the receipt."], 10);
        $add($pay, ['kind' => 'answer', 'emoji' => '💰', 'title' => 'Вернуть деньги', 'title_en' => 'Refund', 'category' => 'payment', 'tone' => 'green',
            'body' => "Вернём деньги по заявлению — обычно за 3–10 рабочих дней, на ту же карту.\n\nНажмите «Написать оператору» и укажите:\n• почту или ID аккаунта\n• дату и сумму оплаты\n• причину возврата",
            'body_en' => "We refund on request, usually within 3–10 business days, to the same card.\n\nTap «Contact an agent» and include:\n• account email or ID\n• payment date and amount\n• reason"], 20);
        $add($pay, ['kind' => 'ticket', 'emoji' => '🧾', 'title' => 'Нужен чек или документы', 'title_en' => 'Receipt or documents', 'category' => 'payment', 'tone' => 'green',
            'body' => 'Напишите почту аккаунта и какие документы нужны — пришлём сюда же.', 'body_en' => 'Send your account email and which documents you need — we will reply here.'], 30);
        $add($pay, ['kind' => 'ticket', 'emoji' => '💬', 'title' => 'Другой вопрос об оплате', 'title_en' => 'Other billing question', 'category' => 'payment', 'tone' => 'green',
            'body' => 'Опишите вопрос одним сообщением — можно со скриншотом.', 'body_en' => 'Describe the question in one message — a screenshot helps.'], 40);

        $acc = $add($root, ['kind' => 'menu', 'emoji' => '🔐', 'title' => 'Аккаунт и вход', 'title_en' => 'Account & sign-in', 'tone' => 'sky', 'body' => 'Что нужно сделать с аккаунтом?', 'body_en' => 'What do you need to do with the account?'], 20);
        $add($acc, ['kind' => 'answer', 'emoji' => '🔑', 'title' => 'Не могу войти', 'title_en' => "Can't sign in", 'category' => 'account', 'tone' => 'sky',
            'body' => "1) Нажмите «Забыли пароль?» и проверьте папку «Спам»\n2) Проверьте раскладку и Caps Lock\n3) Если входили через Telegram или VK — используйте тот же способ\n\nНе получилось — напишите оператору, укажите почту или телефон аккаунта.",
            'body_en' => "1) Use «Forgot password?» and check the spam folder\n2) Check the keyboard layout and Caps Lock\n3) If you signed up with Telegram or VK, use the same method\n\nStill stuck? Contact an agent with your account email or phone."], 10);
        $add($acc, ['kind' => 'ticket', 'emoji' => '✉', 'title' => 'Сменить почту или телефон', 'title_en' => 'Change email or phone', 'category' => 'account', 'tone' => 'sky',
            'body' => 'Напишите текущую и новую почту (или телефон). Из соображений безопасности оператор может попросить подтверждение.', 'body_en' => 'Send the current and the new email (or phone). An agent may ask for confirmation.'], 20);
        $add($acc, ['kind' => 'answer', 'emoji' => '🗑', 'title' => 'Удалить аккаунт и данные', 'title_en' => 'Delete account & data', 'category' => 'account', 'tone' => 'rose',
            'body' => "Удалим аккаунт и персональные данные в течение 30 дней (152-ФЗ).\n\n• Отозвать согласие на обработку данных в поддержке — команда /revoke\n• Удалить сам аккаунт — нажмите «Написать оператору» и подтвердите почту",
            'body_en' => "We delete the account and personal data within 30 days.\n\n• Withdraw consent for support data — /revoke\n• Delete the account — tap «Contact an agent» and confirm your email"], 30);

        $tech = $add($root, ['kind' => 'menu', 'emoji' => '⚙', 'title' => 'Техническая проблема', 'title_en' => 'Technical issue', 'tone' => 'amber', 'body' => 'Что не работает?', 'body_en' => 'What is not working?'], 30);
        $add($tech, ['kind' => 'answer', 'emoji' => '🖥', 'title' => 'Не открывается сайт или приложение', 'title_en' => "Site or app won't open", 'category' => 'bug', 'tone' => 'amber',
            'body' => "Быстрая проверка:\n1) Обновите приложение до последней версии\n2) Очистите кэш или откройте сайт в режиме инкогнито\n3) Выключите VPN и блокировщики рекламы\n4) Попробуйте другую сеть (Wi-Fi ↔ мобильный)\n\nНе помогло — напишите оператору: устройство, версия, что видите на экране.",
            'body_en' => "Quick check:\n1) Update the app\n2) Clear the cache or try a private window\n3) Turn off VPN and ad blockers\n4) Try another network\n\nDidn't help? Contact an agent: device, version, what you see."], 10);
        $add($tech, ['kind' => 'ticket', 'emoji' => '🚨', 'title' => 'Сообщить об ошибке', 'title_en' => 'Report a bug', 'category' => 'bug', 'tone' => 'amber',
            'body' => 'Что делали, что ожидали и что получилось? Скриншот или запись экрана очень помогут.', 'body_en' => 'What did you do, what did you expect and what happened? A screenshot helps a lot.'], 20);

        $add($root, ['kind' => 'ticket', 'emoji' => '💡', 'title' => 'Идея или предложение', 'title_en' => 'Idea or suggestion', 'category' => 'idea', 'tone' => 'mint',
            'body' => 'Расскажите, что улучшить, — каждую идею читает команда продукта.', 'body_en' => 'Tell us what to improve — the product team reads every idea.'], 40);
        $add($root, ['kind' => 'ticket', 'emoji' => '📢', 'title' => 'Жалоба', 'title_en' => 'Complaint', 'category' => 'complaint', 'tone' => 'rose',
            'body' => 'Опишите ситуацию. Жалобу увидит руководитель поддержки.', 'body_en' => 'Describe what happened. The head of support will see it.'], 50);
        $add($root, ['kind' => 'ai', 'emoji' => '🤖', 'title' => 'Спросить ИИ', 'title_en' => 'Ask AI', 'tone' => 'violet'], 60);
        $add($root, ['kind' => 'ticket', 'emoji' => '💬', 'title' => 'Написать оператору', 'title_en' => 'Contact an agent', 'category' => 'question', 'tone' => 'violet',
            'body' => 'Опишите вопрос одним сообщением — можно с фото или скриншотом. Ответит живой человек.', 'body_en' => 'Describe your question in one message — photos welcome. A human will reply.'], 70);
        $add($root, ['kind' => 'action', 'emoji' => '📂', 'title' => 'Мои обращения', 'title_en' => 'My requests', 'target' => 'tickets'], 80);
        $add($root, ['kind' => 'action', 'emoji' => '📄', 'title' => 'Документы', 'title_en' => 'Documents', 'target' => 'terms'], 90);
        $add($root, ['kind' => 'action', 'emoji' => '🌐', 'title' => 'English', 'title_en' => 'Русский', 'target' => 'lang'], 100);
    }
}
