<?php
declare(strict_types=1);

namespace Relay\Bot;

use Relay\AI\Assistant;
use Relay\Channels\Telegram;
use Relay\Channels\Vk;

/** Channel-specific keyboards built from the same button keys. */
final class Keyboards
{
    public static function main(array $contact): array
    {
        $l = $contact['lang'];
        $rows = [[['support', 'primary']]];
        if (Assistant::enabled()) {
            $rows[0][] = ['ai', 'secondary'];
        }
        $rows[] = [['bug', 'secondary'], ['complaint', 'secondary']];
        $rows[] = [['tickets', 'secondary'], ['lang', 'secondary']];
        return self::build($contact, $rows);
    }

    public static function ai(array $contact): array
    {
        return self::build($contact, [[['human', 'positive'], ['exit', 'secondary']]]);
    }

    public static function cancel(array $contact): array
    {
        return self::build($contact, [[['cancel', 'negative']]]);
    }

    private static function build(array $contact, array $rows): array
    {
        $l = $contact['lang'];
        $label = static fn(string $key) => Texts::get('btn.' . $key, [], $l);
        return match ($contact['channel']) {
            'telegram' => ['telegram' => Telegram::replyKeyboard(array_map(static fn($r) => array_map(static fn($b) => $label($b[0]), $r), $rows))],
            'vk'       => ['vk' => Vk::keyboard(array_map(static fn($r) => array_map(static fn($b) => [$label($b[0]), $b[1], $b[0]], $r), $rows))],
            default    => [],
        };
    }
}
