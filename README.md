# Relay

Omnichannel support desk: **Telegram + VK + website chat** in one queue, a web panel for the team,
an optional AI assistant, and a staff Telegram group where every ticket gets its own topic.
Plain PHP 8.2+ and MariaDB, no framework, no Composer.

Live: https://rxdyon.tech/relay/ · panel: https://rxdyon.tech/relay/panel

> The previous Python/aiogram bot lives in the `legacy-python` branch.

## Layout

```
public/            web root: index.php (front controller), assets/
src/Core/          Config, DB (PDO), Router, Request/Response, Auth, Settings, Log, Http, RateLimit, View
src/Channels/      Telegram Bot API and VK API clients
src/Domain/        Tickets, Contacts, Agents, Invites, Delivery (outbox), StaffDesk, Stats, Moderation
src/Bot/           CustomerBot (channel-agnostic flow), TelegramBot, VkBot, WebChat, Texts, Keyboards
src/AI/            Assistant (any OpenAI-compatible API)
src/Http/          Landing, Panel, Hooks (webhooks), WebApi (site chat widget)
projects/          presets per product: brand, bot scenario, templates, AI knowledge (hypego, relay, _template)
views/             PHP templates (landing, panel)
locales/           landing texts, ru / en
migrations/        SQL, applied by bin/migrate.php
bin/               migrate, create-owner, worker (cron), set-webhook
tests/run.php      integration tests against a real MariaDB (HTTP faked)
deploy/            remote.sh and the nginx snippet used by GitHub Actions
```

## Projects

One engine, many products. Each `projects/<slug>/project.php` describes a project; apply it in Panel → «Проекты» (the previous scenario is kept for rollback). See [projects/README.md](projects/README.md).

## Running locally

```bash
cp config.example.php config.php        # fill db.* and app.url
php bin/migrate.php
php bin/create-owner.php /tmp/owner.txt # prints where the password went
php -S 127.0.0.1:8080 -t public          # with app.url = http://127.0.0.1:8080
```

Tests need an empty database whose name contains `test`:

```bash
RELAY_CONFIG=tests/config.php php tests/run.php
```

## Channels

* **Telegram** — paste the BotFather token in *Settings*; the webhook is registered automatically.
  Add the bot to a group with Topics enabled, make it an admin and send `/bind` there.
  Reply inside a ticket topic to answer the customer; start a message with `//` for an internal note.
  Group commands: `/help /stats /agents /role /close /invite /warn /mute /kick /ban /unban /version`.
* **VK** — Callback API URL `https://<host>/relay/hooks/vk`, API 5.199, event `message_new`;
  put group id, confirmation string, secret and a community token (messages permission) in *Settings*.
* **Website** — the chat widget on the landing page talks to `/api/chat`.

## Deploy

Every push to `main` runs lint + tests, then GitHub Actions rsyncs the repo to the VDS and runs
`deploy/remote.sh`: backup → files → (first run: DB, user, config.php) → migrations → cron →
nginx snippet → health checks with automatic rollback. Only `/var/www/relay` and the `relay`
database are touched. Secrets: `VDS_HOST`, `VDS_USER`, `VDS_PASSWORD`.

Data is in MariaDB database `relay`, available in phpMyAdmin.
