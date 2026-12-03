<?php
declare(strict_types=1);

namespace Relay\Http;

use Relay\Core\Response;
use Relay\Core\Settings;
use Relay\Core\View;
use Relay\Domain\Consent;

/** Public legal documents: user agreement (offer), privacy policy, separate consent (152-FZ art. 9). */
final class Legal
{
    public const DOCS = [
        'offer'   => 'Пользовательское соглашение',
        'privacy' => 'Политика обработки персональных данных',
        'consent' => 'Согласие на обработку персональных данных',
    ];

    public static function index(): void
    {
        Response::redirect('legal/offer');
    }

    public static function show(string $doc): void
    {
        if (!isset(self::DOCS[$doc])) {
            Response::error(404);
            return;
        }
        header('Cache-Control: public, max-age=300');
        $vars = [
            'doc'   => $doc,
            'title' => self::DOCS[$doc],
            'op'    => Consent::operator(),
            'brand' => (string) Settings::get('brand.name', 'Relay'),
            'bot'   => ltrim((string) Settings::get('telegram.bot_username', ''), '@'),
            'vk'    => (string) Settings::get('vk.group_id', ''),
            'years' => Consent::RETENTION_YEARS,
            'docs'  => self::DOCS,
        ];
        $vars['body'] = View::render('legal/' . $doc, $vars);
        Response::html(View::render('legal/layout', $vars));
    }
}
