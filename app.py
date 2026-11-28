import asyncio
import logging
from aiogram import Bot, Dispatcher, F
from aiogram.filters import Command, CommandStart
from aiogram.types import Message, CallbackQuery, InlineKeyboardMarkup, InlineKeyboardButton
from aiogram.exceptions import TelegramBadRequest
from bot.config import load_config
from bot.db import Database
from bot.engine import run_search

logging.basicConfig(level=logging.INFO, format='%(asctime)s %(levelname)s %(message)s')
config = load_config()
bot = Bot(config.bot_token)
dp = Dispatcher()
db = Database(config.database_path)
waiting_for: dict[int, str] = {}


def is_admin(user_id: int) -> bool:
    return user_id in config.admin_ids


def subscribe_keyboard():
    return InlineKeyboardMarkup(inline_keyboard=[
        [InlineKeyboardButton(text='📢 Подписаться на канал', url=config.channel_url)],
        [InlineKeyboardButton(text='🔄 Проверить подписку', callback_data='check_sub')],
    ])


def main_keyboard(admin=False):
    rows = [
        [InlineKeyboardButton(text='🔎 Проверка домена', callback_data='search:domain')],
        [InlineKeyboardButton(text='💳 Мой баланс', callback_data='balance'),
         InlineKeyboardButton(text='➕ Пополнить', callback_data='topup_help')],
        [InlineKeyboardButton(text='ℹ️ Помощь', callback_data='help')],
    ]
    if admin:
        rows.append([InlineKeyboardButton(text='🛠 Админ-панель', callback_data='admin')])
    return InlineKeyboardMarkup(inline_keyboard=rows)


async def subscribed(user_id: int) -> bool:
    stored_user = await db.get_user(user_id)
    if stored_user and stored_user['is_blocked']:
        return False
    try:
        member = await bot.get_chat_member(config.channel_id, user_id)
        return member.status in ('creator', 'administrator', 'member') or (member.status == 'restricted' and member.is_member)
    except TelegramBadRequest as exc:
        logging.warning('Membership check failed: %s', exc)
        return False


async def require_subscription(message: Message) -> bool:
    if await subscribed(message.from_user.id):
        return True
    await message.answer('🔒 Для доступа к боту подпишись на наш Telegram-канал, затем нажми «Проверить подписку».', reply_markup=subscribe_keyboard())
    return False


async def show_home(target, user_id: int):
    text = ('Добро пожаловать в KasparovTool Bot!\n\n'
            'Доступ к функциям открывается после подписки на канал. Поиск домена стоит 1 запрос.\n'
            'Выбери действие в меню ниже.')
    await target.answer(text, reply_markup=main_keyboard(is_admin(user_id)))


@dp.message(CommandStart())
async def start(message: Message):
    await db.touch_user(message.from_user)
    if not await subscribed(message.from_user.id):
        await message.answer('Привет! Для доступа к боту сначала подпишись на канал.', reply_markup=subscribe_keyboard())
        return
    await show_home(message, message.from_user.id)


@dp.callback_query(F.data == 'check_sub')
async def check_sub(callback: CallbackQuery):
    if await subscribed(callback.from_user.id):
        await callback.answer('Подписка подтверждена!')
        await callback.message.edit_text('✅ Подписка подтверждена. Добро пожаловать!')
        await show_home(callback.message, callback.from_user.id)
    else:
        await callback.answer('Подписка пока не найдена. Подпишись и попробуй снова.', show_alert=True)


@dp.message(Command('balance'))
async def balance_cmd(message: Message):
    if not await require_subscription(message): return
    user = await db.get_user(message.from_user.id)
    await message.answer(f'💳 На твоём балансе: {user["credits"] if user else 0} запрос(ов).')


@dp.callback_query(F.data == 'balance')
async def balance_cb(callback: CallbackQuery):
    if not await subscribed(callback.from_user.id):
        await callback.message.answer('Сначала подпишись на канал.', reply_markup=subscribe_keyboard()); return
    user = await db.get_user(callback.from_user.id)
    await callback.answer()
    await callback.message.answer(f'💳 Баланс: {user["credits"] if user else 0} запрос(ов).')


@dp.callback_query(F.data == 'topup_help')
async def topup_help(callback: CallbackQuery):
    if not await subscribed(callback.from_user.id):
        await callback.message.answer('Сначала подпишись на канал.', reply_markup=subscribe_keyboard()); return
    await callback.answer()
    await callback.message.answer(
        '➕ **Пополнение баланса**\n\n'
        f'{config.payment_details}\n\n'
        f'Цена: **{config.price_per_query} ₽ за 1 запрос**.\n'
        'После оплаты отправь команду в формате:\n`/topup 10`\n'
        'где 10 — количество запросов. Заявка поступит администратору. '
        'Запросы будут начислены после подтверждения оплаты.', parse_mode='Markdown')


@dp.message(Command('topup'))
async def topup_cmd(message: Message):
    if not await require_subscription(message): return
    parts = (message.text or '').split()
    if len(parts) != 2 or not parts[1].isdigit() or not (1 <= int(parts[1]) <= 100000):
        await message.answer(f'Использование: `/topup 10` — заявка на 10 запросов. Цена: {config.price_per_query} ₽ за запрос.', parse_mode='Markdown'); return
    amount = int(parts[1])
    total_price = amount * config.price_per_query
    req_id = await db.create_topup(message.from_user.id, amount)
    await message.answer(f'✅ Заявка #{req_id}: {amount} запросов × {config.price_per_query} ₽ = **{total_price} ₽**.\nОплати по реквизитам и ожидай подтверждения администратором.', parse_mode='Markdown')
    for admin_id in config.admin_ids:
        try:
            await bot.send_message(admin_id, f'💰 Заявка на пополнение #{req_id}\nПользователь: {message.from_user.full_name} (@{message.from_user.username or "нет"})\nID: `{message.from_user.id}`\nЗапросов: {amount}\nК оплате: {total_price} ₽\n\nПосле проверки оплаты: `/approve {req_id}` или начисли вручную `/addcredits {message.from_user.id} {amount}`', parse_mode='Markdown')
        except Exception:
            logging.exception('Cannot notify admin %s', admin_id)


@dp.callback_query(F.data.startswith('search:'))
async def search_start(callback: CallbackQuery):
    if not await subscribed(callback.from_user.id):
        await callback.message.answer('Сначала подпишись на канал.', reply_markup=subscribe_keyboard()); return
    user = await db.get_user(callback.from_user.id)
    if not user or user['credits'] <= 0:
        await callback.answer('Недостаточно запросов', show_alert=True)
        await callback.message.answer('❌ У тебя нет запросов. Чтобы продолжить, пополни баланс командой `/topup 10` или через кнопку «Пополнить».', parse_mode='Markdown')
        return
    module = callback.data.split(':', 1)[1]
    waiting_for[callback.from_user.id] = module
    await callback.answer()
    await callback.message.answer('Отправь домен для технической проверки, например `example.com`. С баланса спишется 1 запрос.', parse_mode='Markdown')


@dp.message(F.text & ~F.text.startswith('/'))
async def receive_search(message: Message):
    module = waiting_for.pop(message.from_user.id, None)
    if not module: return
    if not await require_subscription(message): return
    user = await db.get_user(message.from_user.id)
    if not user or user['credits'] <= 0:
        await message.answer('❌ Запросы закончились. Пополни баланс: `/topup 10`.', parse_mode='Markdown'); return
    ok, balance_after = await db.spend_one(message.from_user.id, f'{module} search')
    if not ok:
        await message.answer('❌ Недостаточно запросов. Пополни баланс: `/topup 10`.'); return
    status = await message.answer('⏳ Выполняю проверку…')
    try:
        result = await run_search(module, message.text)
        await status.edit_text(result[:4000] + f'\n\n💳 Остаток: {balance_after} запрос(ов).')
    except Exception as exc:
        await db.change_credits(message.from_user.id, 1, 'refund: search error')
        logging.exception('Search failed')
        await status.edit_text(f'Не удалось выполнить проверку: {str(exc)[:700]}\nЗапрос возвращён на баланс.')


@dp.callback_query(F.data == 'help')
async def help_cb(callback: CallbackQuery):
    await callback.answer()
    await callback.message.answer('Команды:\n/balance — баланс\n/topup 10 — заявка на покупку 10 запросов\n\nСейчас в Telegram-версии доступна безопасная техническая проверка публичной DNS/HTTPS-информации домена.')


@dp.callback_query(F.data == 'admin')
async def admin_panel(callback: CallbackQuery):
    if not is_admin(callback.from_user.id):
        await callback.answer('Нет доступа', show_alert=True); return
    await callback.answer()
    await callback.message.answer('🛠 Админ-команды:\n/addcredits ID КОЛИЧЕСТВО — начислить\n/takecredits ID КОЛИЧЕСТВО — списать\n/approve ID_ЗАЯВКИ — подтвердить заявку\n/pending — заявки на оплату\n/users — последние пользователи\n/stats — статистика\n/block ID — заблокировать пользователя')


@dp.message(Command('addcredits'))
async def addcredits(message: Message):
    if not is_admin(message.from_user.id): return
    p = (message.text or '').split()
    if len(p) != 3 or not p[1].isdigit() or not p[2].isdigit() or int(p[2]) < 1:
        await message.answer('Формат: /addcredits USER_ID AMOUNT'); return
    ok, bal = await db.change_credits(int(p[1]), int(p[2]), 'admin top-up', message.from_user.id)
    await message.answer(f'Начисление выполнено. Баланс: {bal}' if ok else 'Пользователь не найден.')
    if ok:
        try: await bot.send_message(int(p[1]), f'✅ Тебе начислено {int(p[2])} запросов. Баланс: {bal}.')
        except Exception: pass


@dp.message(Command('takecredits'))
async def takecredits(message: Message):
    if not is_admin(message.from_user.id): return
    p = (message.text or '').split()
    if len(p) != 3 or not p[1].isdigit() or not p[2].isdigit() or int(p[2]) < 1:
        await message.answer('Формат: /takecredits USER_ID AMOUNT'); return
    ok, bal = await db.change_credits(int(p[1]), -int(p[2]), 'admin deduction', message.from_user.id)
    await message.answer(f'Списание выполнено. Баланс: {bal}' if ok else f'Пользователь не найден или недостаточно средств. Текущий баланс: {bal}')


@dp.message(Command('approve'))
async def approve(message: Message):
    if not is_admin(message.from_user.id): return
    p = (message.text or '').split()
    if len(p) != 2 or not p[1].isdigit():
        await message.answer('Формат: /approve REQUEST_ID'); return
    req_id = int(p[1])
    rows = await db.pending_topups()
    req = next((r for r in rows if r['id'] == req_id), None)
    if not req:
        await message.answer('Заявка не найдена или уже обработана.'); return
    ok, bal = await db.change_credits(req['user_id'], req['amount'], f'approved top-up #{req_id}', message.from_user.id)
    if ok:
        await db.close_topup(req_id, 'approved')
        await message.answer(f'Заявка #{req_id} подтверждена. Пользователю начислено {req["amount"]}. Баланс: {bal}.')
        try: await bot.send_message(req['user_id'], f'✅ Оплата подтверждена! Начислено {req["amount"]} запросов. Баланс: {bal}.')
        except Exception: pass


@dp.message(Command('pending'))
async def pending(message: Message):
    if not is_admin(message.from_user.id): return
    rows = await db.pending_topups()
    if not rows: await message.answer('Нет ожидающих заявок.'); return
    await message.answer('\n'.join(f'#{r["id"]}: user {r["user_id"]}, запросов {r["amount"]} — /approve {r["id"]}' for r in rows))


@dp.message(Command('users'))
async def users(message: Message):
    if not is_admin(message.from_user.id): return
    rows = await db.users_page()
    await message.answer('Пользователи:\n' + ('\n'.join(f'{r["user_id"]} @{r["username"] or "-"} — {r["credits"]} запросов' for r in rows) if rows else 'пока нет'))


@dp.message(Command('stats'))
async def stats(message: Message):
    if not is_admin(message.from_user.id): return
    count, credits = await db.stats()
    await message.answer(f'Пользователей: {count}\nВсего запросов на балансах: {credits}')


@dp.message(Command('block'))
async def block(message: Message):
    if not is_admin(message.from_user.id): return
    p = (message.text or '').split()
    if len(p) != 2 or not p[1].isdigit(): await message.answer('Формат: /block USER_ID'); return
    async with __import__('aiosqlite').connect(config.database_path) as conn:
        await conn.execute('UPDATE users SET is_blocked=1 WHERE user_id=?', (int(p[1]),)); await conn.commit()
    await message.answer('Пользователь заблокирован, если такой ID существует.')


async def main():
    await db.init()
    logging.info('Kasparov Telegram bot started')
    await dp.start_polling(bot)

if __name__ == '__main__':
    asyncio.run(main())
