# KasparovTool Telegram Bot (Amvera)

Python Telegram bot with mandatory channel subscription, prepaid query credits, manual payment approval, admin tools, and persistent SQLite storage.

## Included in this starter build

- Channel subscription gate (`CHANNEL_ID`, `CHANNEL_URL`).
- One-credit-per-search accounting with atomic balance updates.
- If the balance is zero, the search does not start and the bot offers top-up.
- Manual top-up requests (`/topup 10`) and admin approval (`/approve REQUEST_ID`).
- Admin commands: `/addcredits`, `/takecredits`, `/pending`, `/users`, `/stats`, `/block`.
- Persistent SQLite database in `/data` on Amvera.
- Public domain DNS/HTTPS diagnostics module.

## Important scope note

The uploaded KasparovTool package contains many different OSINT modules. This Telegram build does **not** expose searches for private individuals, personal phone/email dossiers, face/photo identification, leaked credentials, or unauthorized scanning. The first working module is limited to public domain infrastructure diagnostics. Other safe modules can be added after a module-by-module review of the source and its intended use.

## Local run

1. Install Python 3.12.
2. `pip install -r requirements.txt`
3. Copy `.env.example` to `.env` and fill values.
4. Run `python app.py`.

## Amvera deployment

1. Create a bot with @BotFather and copy its token.
2. Add the bot to your Telegram channel as an administrator (needed for reliable membership checks).
3. Upload this folder to an Amvera project or push it to the project's Git repository.
4. In Amvera environment variables set:
   - `BOT_TOKEN`
   - `CHANNEL_ID` (`@KasparovTool` for the public channel or numeric `-100...` for a private channel)
   - `CHANNEL_URL`
   - `ADMIN_IDS` (`8081759880` is already configured as the admin; comma-separated for multiple admins)
   - `PRICE_PER_QUERY` (default: `4`, i.e. 4 RUB per request)
   - `PAYMENT_DETAILS`
   - `DATABASE_PATH=/data/kasparov_bot.sqlite3`
5. Keep `amvera.yml` in the repository root and deploy.
6. Use `/start` in Telegram. Admins can use `/admin`? The inline admin panel appears automatically for IDs in `ADMIN_IDS`.

## Payment workflow

1. User completes payment using the instructions in `PAYMENT_DETAILS`.
2. User sends `/topup 25`; at 4 RUB per request, the bot displays a total of 100 RUB.
3. Bot notifies all admins.
4. After verifying the payment manually, an admin sends `/approve REQUEST_ID`.
5. Credits are added and the user is notified.

For direct automatic payments, a payment provider integration and its credentials/webhook setup must be added separately.

## Admin commands

- `/addcredits USER_ID AMOUNT`
- `/takecredits USER_ID AMOUNT`
- `/approve REQUEST_ID`
- `/pending`
- `/users`
- `/stats`
- `/block USER_ID`

The bot's SQLite file is stored under `/data`; do not store it in the temporary application directory.


Default configuration in this package: channel `@KasparovTool` (`https://t.me/KasparovTool`) and administrator ID `8081759880`. You can override these with Amvera environment variables.
