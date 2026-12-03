<?php
declare(strict_types=1);

namespace Relay\Domain;

use Relay\Core\Audit;
use Relay\Core\DB;
use Relay\Core\Kv;
use Relay\Core\Settings;

/**
 * Project presets: one engine, many products.
 *
 * Every folder in projects/<slug>/ holds a project.php that returns a plain array (see projects/README.md):
 * brand, links, servers, ticket categories, the bot scenario, staff templates and AI knowledge.
 * Applying a preset writes them into the database; after that everything stays editable in the panel.
 * Secrets never live in a preset — tokens stay in Settings on the server.
 */
final class Projects
{
    /** Ticket categories are fixed keys in the database; a project only renames them. */
    public const CATEGORY_KEYS = ['question', 'payment', 'account', 'bug', 'idea', 'complaint'];

    /** Non-secret settings a preset may set. */
    private const SETTINGS = ['brand.name', 'brand.partner', 'support.hours', 'legal.site', 'legal.email', 'legal.telegram', 'legal.city', 'ai.knowledge'];

    private static ?array $list = null;
    private static array $current = [];

    public static function dir(): string
    {
        return dirname(__DIR__, 2) . '/projects';
    }

    /** @return array<string, array> slug → preset */
    public static function all(): array
    {
        if (self::$list !== null) {
            return self::$list;
        }
        self::$list = [];
        foreach (glob(self::dir() . '/*/project.php') ?: [] as $file) {
            $slug = basename(dirname($file));
            if ($slug[0] === '_' || !preg_match('~^[a-z0-9-]{2,32}$~', $slug)) {
                continue; // _template and friends are examples, not projects
            }
            $p = require $file;
            if (is_array($p)) {
                self::$list[$slug] = self::normalize($slug, $p);
            }
        }
        uasort(self::$list, static fn($a, $b) => [$a['order'], $a['name']] <=> [$b['order'], $b['name']]);
        return self::$list;
    }

    public static function get(string $slug): ?array
    {
        return self::all()[$slug] ?? null;
    }

    public static function slug(): string
    {
        return (string) Settings::get('project', '');
    }

    /** The applied preset, or a neutral one. */
    public static function current(): array
    {
        $slug = self::slug();
        return self::$current[$slug] ??= self::get($slug) ?? self::normalize('', ['name' => (string) Settings::get('brand.name', 'Relay')]);
    }

    /** @return array<string, array{0: string, 1: string, 2: string}> key → [emoji, label, hint] */
    public static function categories(): array
    {
        $base = [
            'question'  => ['💬', 'Вопрос', 'Как что-то работает'],
            'payment'   => ['💳', 'Оплата', 'Списания, возвраты, чеки'],
            'account'   => ['🔐', 'Аккаунт', 'Вход, доступ, данные'],
            'bug'       => ['🐞', 'Ошибка', 'Что-то сломалось'],
            'idea'      => ['💡', 'Идея', 'Предложение или отзыв'],
            'complaint' => ['📢', 'Жалоба', 'Что-то пошло не так'],
        ];
        foreach (self::current()['categories'] as $k => $c) {
            if (isset($base[$k])) {
                $base[$k] = [$c[0] ?? $base[$k][0], $c[1] ?? $base[$k][1], $c[2] ?? $base[$k][2]];
            }
        }
        return $base;
    }

    /** Extra knowledge for the AI: facts, links and rules of the current project. */
    public static function knowledge(): string
    {
        $p = self::current();
        if ($p['slug'] === '') {
            return '';
        }
        $lines = ["Проект: {$p['name']}" . ($p['tagline'] ? " — {$p['tagline']}" : '')];
        foreach ($p['servers'] as $s) {
            $lines[] = "Сервер «{$s['name']}»: {$s['address']}" . (!empty($s['note']) ? " ({$s['note']})" : '');
        }
        foreach ($p['links'] as $l) {
            $lines[] = "{$l['label']}: {$l['url']}";
        }
        if ($p['knowledge'] !== '') {
            $lines[] = '';
            $lines[] = $p['knowledge'];
        }
        return implode("\n", $lines);
    }

    /** What applying would change, for the confirmation screen. */
    public static function preview(string $slug): array
    {
        $p = self::get($slug);
        if (!$p) {
            return [];
        }
        $count = static function (array $nodes) use (&$count): int {
            return array_sum(array_map(static fn($n) => 1 + $count($n['children'] ?? []), $nodes));
        };
        $new = 0;
        foreach ($p['macros'] as $m) {
            $new += DB::val('SELECT 1 FROM macros WHERE shortcut = ?', [$m['shortcut']]) ? 0 : 1;
        }
        return [
            'screens'  => $p['flow'] === ['builtin'] ? -1 : ($p['flow'] ? $count([$p['flow']]) : 0),
            'macros'   => count($p['macros']),
            'new'      => $new,
            'settings' => array_keys($p['settings']),
        ];
    }

    /**
     * Applies a preset. $parts: flow | macros | settings. The previous scenario is kept for one-click rollback.
     * @return array{flow: int, macros: int, settings: int}
     */
    public static function apply(string $slug, array $parts = ['flow', 'macros', 'settings'], ?array $by = null): array
    {
        $p = self::get($slug);
        if (!$p) {
            throw new \InvalidArgumentException("Unknown project: $slug");
        }
        $done = ['flow' => 0, 'macros' => 0, 'settings' => 0];
        if (in_array('flow', $parts, true) && $p['flow']) {
            self::backup();
            DB::q('DELETE FROM flow_nodes');
            if ($p['flow'] === ['builtin']) {
                Flow::seed(); // the engine's own universal scenario
                $done['flow'] = (int) DB::val('SELECT COUNT(*) FROM flow_nodes');
            } else {
                $done['flow'] = self::plant($p['flow']);
            }
        }
        if (in_array('macros', $parts, true)) {
            foreach ($p['macros'] as $i => $m) {
                if (DB::val('SELECT 1 FROM macros WHERE shortcut = ?', [$m['shortcut']])) {
                    continue;
                }
                $mid = Macros::save(null, $m);
                DB::q('UPDATE macros SET sort = ? WHERE id = ?', [500 + $i * 10, $mid]);
                $done['macros']++;
            }
        }
        if (in_array('settings', $parts, true)) {
            foreach ($p['settings'] as $k => $v) {
                Settings::set($k, (string) $v);
                $done['settings']++;
            }
        }
        Settings::set('project', $slug);
        self::$current = [];
        Flow::flush();
        \Relay\Core\Jobs::push('voice_warm', [], 2);
        \Relay\Core\Jobs::push('cards_warm', [], 3);
        Audit::log($by ? (int) $by['id'] : null, 'project.apply', $slug . ' ' . json_encode($done));
        return $done;
    }

    /** Puts back the scenario that was live before the last apply. */
    public static function rollback(?array $by = null): bool
    {
        $json = Kv::get('flow.backup', '');
        $tree = $json !== '' ? json_decode($json, true) : null;
        if (!is_array($tree) || !$tree) {
            return false;
        }
        DB::q('DELETE FROM flow_nodes');
        self::plant($tree[0]);
        Kv::delete('flow.backup');
        Flow::flush();
        Audit::log($by ? (int) $by['id'] : null, 'project.rollback');
        return true;
    }

    public static function canRollback(): bool
    {
        return Kv::get('flow.backup', '') !== '';
    }

    private static function backup(): void
    {
        $strip = static function (array $nodes) use (&$strip): array {
            return array_map(static fn($n) => array_intersect_key($n, array_flip(['slug', 'kind', 'emoji', 'title', 'title_en', 'body', 'body_en', 'category', 'target', 'tone', 'is_active']))
                + ['children' => $strip($n['children'] ?? [])], $nodes);
        };
        $tree = $strip(Flow::tree());
        $tree && Kv::set('flow.backup', json_encode($tree, JSON_UNESCAPED_UNICODE));
    }

    /** Inserts a node tree; the top node becomes the root screen. Returns the number of screens. */
    private static function plant(array $node, ?int $parent = null, int $sort = 0): int
    {
        $row = [
            'parent_id' => $parent,
            'slug'      => $parent === null ? 'root' : null,
            'kind'      => isset(Flow::KINDS[$node['kind'] ?? '']) ? $node['kind'] : ($parent === null ? 'menu' : 'answer'),
            'emoji'     => mb_substr((string) ($node['emoji'] ?? ''), 0, 8),
            'title'     => mb_substr((string) ($node['title'] ?? 'Без названия'), 0, 80),
            'title_en'  => isset($node['title_en']) ? mb_substr((string) $node['title_en'], 0, 80) : null,
            'body'      => $node['body'] ?? null,
            'body_en'   => $node['body_en'] ?? null,
            'category'  => in_array($node['category'] ?? '', self::CATEGORY_KEYS, true) ? $node['category'] : null,
            'target'    => $node['target'] ?? null,
            'tone'      => in_array($node['tone'] ?? '', Flow::TONES, true) ? $node['tone'] : 'violet',
            'is_active' => (int) ($node['is_active'] ?? 1),
            'sort'      => $sort,
        ];
        if ($row['kind'] === 'ticket' && $row['category'] === null) {
            $row['category'] = 'question';
        }
        $id = (int) DB::insert('flow_nodes', $row);
        $n = 1;
        foreach (array_values($node['children'] ?? []) as $i => $child) {
            $n += self::plant($child, $id, ($i + 1) * 10);
        }
        return $n;
    }

    private static function normalize(string $slug, array $p): array
    {
        $settings = array_intersect_key((array) ($p['settings'] ?? []), array_flip(self::SETTINGS));
        if (!empty($p['name']) && !isset($settings['brand.name'])) {
            $settings['brand.name'] = $p['name'];
        }
        return [
            'slug'       => $slug,
            'name'       => (string) ($p['name'] ?? $slug),
            'tagline'    => (string) ($p['tagline'] ?? ''),
            'kind'       => (string) ($p['kind'] ?? 'product'),
            'order'      => (int) ($p['order'] ?? 100),
            'palette'    => array_values(array_filter((array) ($p['palette'] ?? []), static fn($c) => is_string($c) && preg_match('~^#[0-9a-f]{6}$~i', $c))),
            'logo'       => (string) ($p['logo'] ?? ''),
            'links'      => array_values(array_filter((array) ($p['links'] ?? []), static fn($l) => !empty($l['url']) && preg_match('~^https?://~', (string) $l['url']))),
            'servers'    => array_values((array) ($p['servers'] ?? [])),
            'categories' => array_intersect_key((array) ($p['categories'] ?? []), array_flip(self::CATEGORY_KEYS)),
            'flow'       => ($p['flow'] ?? null) === 'builtin' ? ['builtin'] : (is_array($p['flow'] ?? null) ? $p['flow'] : null),
            'macros'     => array_values(array_filter((array) ($p['macros'] ?? []), static fn($m) => !empty($m['shortcut']) && !empty($m['body']))),
            'knowledge'  => trim((string) ($p['knowledge'] ?? '')),
            'settings'   => $settings,
            'notes'      => (array) ($p['notes'] ?? []),
        ];
    }

    /** Inline CSS for customer-facing pages: the project's gradient instead of the default one. */
    public static function style(): string
    {
        $c = self::current()['palette'];
        if (count($c) < 2) {
            return '';
        }
        $c = array_pad($c, 4, end($c));
        return "<style>:root{--g1:{$c[0]};--g2:{$c[1]};--g3:{$c[2]};--g4:{$c[3]};--grad:linear-gradient(110deg,{$c[0]},{$c[1]} 32%,{$c[2]} 64%,{$c[3]})}</style>";
    }
}
