<?php
declare(strict_types=1);

namespace Relay\Core;

final class View
{
    public static function render(string $tpl, array $vars = []): string
    {
        $file = APP_ROOT . '/views/' . $tpl . '.php';
        extract($vars, EXTR_SKIP);
        ob_start();
        require $file;
        return (string) ob_get_clean();
    }

    /** Renders a panel page inside the shared layout. */
    public static function panel(string $tpl, array $vars = []): string
    {
        $vars['content'] = self::render('panel/' . $tpl, $vars);
        return self::render('panel/layout', $vars);
    }
}

