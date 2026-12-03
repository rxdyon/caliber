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
        // the scenario lives in the menu screen; the persistent keyboard keeps only the shortcuts
        $rows = [[['menu', 'primary'], ['support', 'positive']], [['tickets', 'secondary']]];
        if (Assistant::enabled()) {
            $rows[1][] = ['ai', 'secondary'];
        }
        if (!empty($contact['id']) && \Relay\Domain\Tickets::activeFor((int) $contact['id'])) {
            $rows[] = [['end', 'negative']]; // a dialog is in progress: let the customer finish it themselves
        }
        return self::build($contact, $rows);
    }

    public static function ai(array $contact): array
    {
        return self::build($contact, [[['human', 'positive'], ['exit', 'secondary']]]);
    }

    /** Consent request: accept button plus links to the consent document and the privacy policy. */
    public static function consent(array $contact): array
    {
        $l = $contact['lang'];
        $links = \Relay\Domain\Consent::links();
        return match ($contact['channel']) {
            'telegram' => ['telegram' => Telegram::inlineKeyboard([
                [['text' => Texts::get('btn.consent', [], $l), 'callback_data' => 'consent:yes']],
                [['text' => Texts::get('btn.doc_consent', [], $l), 'url' => $links['consent']], ['text' => Texts::get('btn.doc_privacy', [], $l), 'url' => $links['privacy']]],
            ])],
            'vk' => ['vk' => Vk::keyboard([
                [[Texts::get('btn.consent', [], $l), 'positive', 'consent']],
                [[Texts::get('btn.doc_consent', [], $l), 'link', $links['consent']], [Texts::get('btn.doc_privacy', [], $l), 'link', $links['privacy']]],
            ], true)],
            default => [],
        };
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
