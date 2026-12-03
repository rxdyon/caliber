<?php
declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';

use Relay\Core\Config;
use Relay\Core\Router;
use Relay\Http\Hooks;
use Relay\Http\Landing;
use Relay\Http\Legal;
use Relay\Http\Me;
use Relay\Http\Panel;
use Relay\Http\WebApi;

header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: strict-origin-when-cross-origin');
header('X-Frame-Options: DENY');

$router = new Router();

$router->get('/', [Landing::class, 'home']);
$router->get('/api/health', [Landing::class, 'health']);
$router->get('/status', [Landing::class, 'status']);
$router->get('/status.json', [Landing::class, 'status']);
$router->get('/metrics', [Landing::class, 'metrics']);
$router->get('/a/{seed}', [Landing::class, 'avatar']);
$router->get('/legal', [Legal::class, 'index']);
$router->get('/legal/{doc}', [Legal::class, 'show']);
$router->post('/api/chat', [WebApi::class, 'send']);
$router->get('/api/chat', [WebApi::class, 'poll']);

$router->get('/me', [Me::class, 'page']);
$router->post('/me/send', [Me::class, 'send']);
$router->post('/me/logout', [Me::class, 'logout']);
$router->post('/me/rate', [Me::class, 'rate']);
$router->post('/me/end', [Me::class, 'end']);
$router->post('/api/me/login', [Me::class, 'login']);
$router->get('/api/me/poll', [Me::class, 'poll']);
$router->get('/api/me/updates', [Me::class, 'updates']);

$router->post('/hooks/telegram', [Hooks::class, 'telegram']);
$router->post('/hooks/vk', [Hooks::class, 'vk']);

$router->get('/panel/login', [Panel::class, 'loginForm']);
$router->post('/panel/login', [Panel::class, 'login']);
$router->post('/panel/logout', [Panel::class, 'logout']);
$router->get('/panel/setup/{token}', [Panel::class, 'setupForm']);
$router->post('/panel/setup/{token}', [Panel::class, 'setup']);
$router->get('/panel/join/{token}', [Panel::class, 'joinForm']);
$router->post('/panel/join/{token}', [Panel::class, 'join']);

$router->get('/panel', [Panel::class, 'dashboard']);
$router->get('/panel/pulse', [Panel::class, 'pulse']);
$router->get('/panel/search', [Panel::class, 'search']);
$router->get('/panel/tickets', [Panel::class, 'tickets']);
$router->get('/panel/queue', [Panel::class, 'queueFragment']);
$router->get('/panel/tickets/{id}', [Panel::class, 'ticket']);
$router->get('/panel/tickets/{id}/poll', [Panel::class, 'ticketPoll']);
$router->post('/panel/tickets/{id}/{action}', [Panel::class, 'ticketAction']);
$router->get('/panel/file/{id}/{index}', [Panel::class, 'file']);
$router->get('/panel/team', [Panel::class, 'team']);
$router->post('/panel/team/invite', [Panel::class, 'teamInvite']);
$router->post('/panel/team/profile', [Panel::class, 'profile']);
$router->post('/panel/team/{id}', [Panel::class, 'teamUpdate']);
$router->get('/panel/settings', [Panel::class, 'settings']);
$router->post('/panel/settings', [Panel::class, 'settingsSave']);
$router->post('/panel/settings/telegram', [Panel::class, 'telegramConnect']);
$router->post('/panel/settings/vk', [Panel::class, 'vkConnect']);
$router->post('/panel/settings/clean', [Panel::class, 'cleanChats']);
$router->post('/panel/settings/ai-test', [Panel::class, 'aiTest']);
$router->post('/panel/settings/voice-test', [Panel::class, 'voiceTest']);
$router->get('/panel/flow', [Panel::class, 'flow']);
$router->post('/panel/flow', [Panel::class, 'flowSave']);
$router->get('/panel/flow/card/{id}', [Panel::class, 'flowCard']);
$router->get('/panel/projects', [Panel::class, 'projects']);
$router->post('/panel/projects/{slug}', [Panel::class, 'projectApply']);
$router->get('/panel/macros', [Panel::class, 'macros']);
$router->post('/panel/macros', [Panel::class, 'macroSave']);
$router->get('/panel/broadcast', [Panel::class, 'broadcastForm']);
$router->post('/panel/broadcast', [Panel::class, 'broadcast']);
$router->get('/panel/audit', [Panel::class, 'audit']);

// Strip the base path (/relay when hosted in a subfolder) before routing.
$path = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$base = rtrim(Config::path(''), '/');
if ($base !== '' && str_starts_with($path, $base)) {
    $path = substr($path, strlen($base)) ?: '/';
}
$router->dispatch($_SERVER['REQUEST_METHOD'] ?? 'GET', $path);
