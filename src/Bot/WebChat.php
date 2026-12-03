<?php
declare(strict_types=1);

namespace Relay\Bot;

/** Collects bot notes for the web widget; the API returns them in the same response. */
final class WebChat
{
    private static array $notes = [];

    public static function systemNote(array $contact, string $html): void
    {
        self::$notes[] = trim(strip_tags($html, '<b>'));
    }

    public static function drain(): array
    {
        $n = self::$notes;
        self::$notes = [];
        return $n;
    }
}
