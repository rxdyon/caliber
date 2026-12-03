# Gemini relay (Vercel Edge, fra1)

Google не отдаёт Gemini API на российские IP. Этот маленький прокси на Vercel Edge (регион Франкфурт) пересылает запросы бота в `generativelanguage.googleapis.com` без задержки: стриминг, без хранения ключей.

## Развернуть за 2 минуты

1. `npm i -g vercel` → в этой папке `vercel deploy --prod`.
2. В проекте Vercel → Settings → Environment Variables:
   - `RELAY_SECRET` — любая длинная строка (бот шлёт её в `x-relay-secret`);
   - `BOT_ID` — цифры токена Telegram-бота до двоеточия (если нужен и Telegram-ретранслятор).
3. В панели Relay → Настройки → ИИ → «Доступ к Google из РФ»:
   - Адрес relay: `https://<проект>.vercel.app`
   - Секрет relay: то же значение, что `RELAY_SECRET`.
4. Нажмите «Проверить ИИ» и «Прослушать» голос Kore.

Telegram через тот же проект: Настройки → Telegram → Сеть → Bot API адрес `https://<проект>.vercel.app`.
