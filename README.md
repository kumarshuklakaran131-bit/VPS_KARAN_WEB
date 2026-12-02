# FileShare Pro + Bot Hosting

PHP + SQLite file sharing site with admin panel and Telegram/any bot hosting (admin only).

## Render environment variables
- `ADMIN_USERNAME` - admin ka username
- `ADMIN_PASSWORD` - admin ka password
- `ADMIN_EMAIL` - (optional)
- `PORT` - `80`

## Render disk
- Mount path: `/data` (database, uploads, bots sab yahin rehte hain)

## Bot hosting
- Admin login karke navbar me "🤖 Bots" kholo.
- Single file (.py / .js, max 1 MB) ya public GitHub repo se deploy karo.
- Telegram token `BOT_TOKEN=...` env vars me dalo.
- Sample bot: `samples/telegram_bot.py` (+ `samples/requirements.txt`).
