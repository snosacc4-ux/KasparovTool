import asyncio
import json
import logging
import os
import re
import secrets
from pathlib import Path

from aiogram import Bot, Dispatcher, F
from aiogram.exceptions import TelegramBadRequest, TelegramForbiddenError
from aiogram.filters import Command, CommandStart, StateFilter
from aiogram.fsm.context import FSMContext
from aiogram.fsm.state import State, StatesGroup
from aiogram.fsm.storage.memory import MemoryStorage
from aiogram.types import (
    BotCommand,
    CallbackQuery,
    FSInputFile,
    Message,
)

from bot import formatting as fmt
from bot import php_bridge
from bot.catalog import CATEGORIES, MODULES
from bot.config import load_config
from bot.db import Database
from bot.engine import run as run_engine, validate_input
from bot.keyboards import (
    account_keyboard,
    admin_menu,
    admin_plans_keyboard,
    admin_topups_keyboard,
    admin_users_keyboard,
    buy_keyboard,
    categories_menu,
    category_menu,
    main_menu,
    result_keyboard,
    search_keyboard,
    subscribe_keyboard,
)
from bot.plans import PLANS, get_plan

logging.basicConfig(level=logging.INFO, format="%(asctime)s %(levelname)s %(name)s %(message)s")
log = logging.getLogger("kasparov-bot")

config = load_config()
bot = Bot(config.bot_token)
dp = Dispatcher(storage=MemoryStorage())
db = Database(config.database_path)

DOSSIER_DIR = Path(config.dossier_dir)
DOSSIER_DIR.mkdir(parents=True, exist_ok=True)
os.environ.setdefault("DOSSIER_DIR", str(DOSSIER_DIR))

CHANNEL_CACHE: dict[int, bool] = {}


class Search(StatesGroup):
    waiting = State()


class Admin(StatesGroup):
    grant_user = State()
    revoke_user = State()
    broadcast = State()


# ------------------------------------------------------------------ helpers
def is_admin(user_id: int) -> bool:
    return user_id in config.admin_ids


def header() -> str:
    return fmt.brand(config.brand_name, config.brand_tagline)


def access_line(snapshot: dict) -> str:
    sub = snapshot.get("subscription")
    if sub:
        if sub.get("unlimited"):
            left = "без лимита"
        else:
            left = f"{sub.get('left', 0)} из {sub.get('total', 0)}"
        until = fmt.human_date(sub.get("expires_at")) if sub.get("expires_at") else "без срока"
        return f"💎 Подписка · осталось <b>{left}</b> · до <b>{until}</b>"
    if snapshot.get("credits", 0) > 0:
        return f"🎟 Запросы: <b>{snapshot['credits']}</b>"
    return "❌ Нет активного доступа"


async def subscribed(user_id: int) -> bool:
    if not config.require_channel:
        return True
    user = await db.get_user(user_id)
    if user and user["is_blocked"]:
        return False
    if user_id in CHANNEL_CACHE:
        return CHANNEL_CACHE[user_id]
    try:
        member = await bot.get_chat_member(config.channel_id, user_id)
        ok = member.status in ("creator", "administrator", "member") or (
            member.status == "restricted" and getattr(member, "is_member", False)
        )
    except TelegramBadRequest as exc:
        log.warning("Membership check failed: %s", exc)
        ok = False
    except Exception as exc:  # network / API hiccup: fail closed but keep the bot alive
        log.warning("Membership check error: %s", exc)
        ok = False
    CHANNEL_CACHE[user_id] = ok
    return ok


async def guard_message(message: Message) -> bool:
    await db.touch_user(message.from_user)
    if await subscribed(message.from_user.id):
        return True
    await message.answer(
        "🔒 <b>Доступ по подписке на канал</b>\n\n"
        "Подпишись на наш канал и нажми «Проверить подписку».",
        reply_markup=subscribe_keyboard(config.channel_url),
        parse_mode="HTML",
    )
    return False


async def guard_callback(callback: CallbackQuery) -> bool:
    await db.touch_user(callback.from_user)
    if await subscribed(callback.from_user.id):
        return True
    await callback.answer("Сначала подпишись на канал", show_alert=True)
    try:
        await callback.message.answer(
            "🔒 Подпишись на канал, чтобы пользоваться ботом.",
            reply_markup=subscribe_keyboard(config.channel_url),
            parse_mode="HTML",
        )
    except TelegramBadRequest:
        pass
    return False


async def send_home(target, user_id: int, edit: bool = False):
    snapshot = await db.access_snapshot(user_id)
    user = await db.get_user(user_id)
    name = (user["first_name"] if user else "") or "друг"
    text = (
        f"{header()}\n"
        f"👋 Привет, <b>{fmt.esc(name)}</b>!\n\n"
        f"{access_line(snapshot)}\n\n"
        "Выбери раздел — внутри кнопки всех проверок.\n"
        "Результаты приходят красивым отчётом, а досье можно скачать в PDF."
    )
    markup = main_menu(is_admin(user_id))
    if edit and isinstance(target, Message):
        try:
            await target.edit_text(text, reply_markup=markup, parse_mode="HTML")
            return
        except TelegramBadRequest:
            pass
    await target.answer(text, reply_markup=markup, parse_mode="HTML")


async def show_buy(target, edit: bool = False):
    lines = [
        f"{header()}",
        "🛒 <b>Покупка доступа</b>",
        "",
        "Доступ открывает все проверки и OSINT-досье.",
        "",
        "<b>Тарифы</b>",
    ]
    for key in ("trial", "day", "week", "month", "queries_50", "queries_200"):
        plan = PLANS[key]
        lines.append(f"{plan.emoji} <b>{fmt.esc(plan.label)}</b> — {fmt.esc(plan.description)}")
    lines += [
        "",
        f"💰 Актуальные цены и оплата — у <b>@{fmt.esc(config.payment_contact)}</b>.",
        "После оплаты администратор выдаст подписку в боте.",
    ]
    text = "\n".join(lines)
    markup = buy_keyboard(config.payment_url, config.payment_contact)
    if edit and isinstance(target, Message):
        try:
            await target.edit_text(text, reply_markup=markup, parse_mode="HTML")
            return
        except TelegramBadRequest:
            pass
    await target.answer(text, reply_markup=markup, parse_mode="HTML")


async def show_account(target, user_id: int, edit: bool = False):
    snapshot = await db.access_snapshot(user_id)
    sub = snapshot.get("subscription")
    lines = [header(), "💳 <b>Мой доступ</b>", ""]
    if sub:
        plan = PLANS.get(sub.get("plan", ""))
        plan_name = f"{plan.emoji} {plan.label}" if plan else sub.get("plan", "—")
        lines.append(f"💎 <b>Подписка:</b> {fmt.esc(plan_name)}")
        if sub.get("unlimited"):
            lines.append("• Лимит: <b>без лимита</b>")
        else:
            lines.append(f"• Осталось: <b>{sub.get('left', 0)}</b> из {sub.get('total', 0)}")
        lines.append(
            "• Действует до: <b>"
            + (fmt.human_date(sub.get("expires_at")) if sub.get("expires_at") else "без срока")
            + "</b>"
        )
    else:
        lines.append("💎 <b>Подписка:</b> нет активной")
    lines.append(f"🎟 <b>Баланс запросов:</b> {snapshot.get('credits', 0)}")
    lines.append("")
    lines.append("Продлить или купить доступ — кнопка ниже.")
    text = "\n".join(lines)
    markup = account_keyboard(config.payment_url, config.payment_contact)
    if edit and isinstance(target, Message):
        try:
            await target.edit_text(text, reply_markup=markup, parse_mode="HTML")
            return
        except TelegramBadRequest:
            pass
    await target.answer(text, reply_markup=markup, parse_mode="HTML")


async def show_help(target, user_id: int, edit: bool = False):
    text = (
        f"{header()}\n"
        "ℹ️ <b>Помощь</b>\n\n"
        "Бот проверяет <b>открытые источники</b>: публичные профили, DNS, домены, "
        "реестры, VIN и блокчейн.\n\n"
        "<b>Разделы</b>\n"
        "• 👤 Люди — телефон, email, ники, ФИО, соцсети\n"
        "• 🌐 Сеть — домены, IP, DNS, архивы\n"
        "• 🚗 Транспорт — VIN, авто, номера\n"
        "• 🏢 Бизнес — ИНН и компании\n"
        "• 🪙 Крипто — балансы и транзакции\n"
        "• 🕵️ OSINT — досье, дорки, ручные источники\n\n"
        "<b>Команды</b>\n"
        "/menu — главное меню\n"
        "/account — мой доступ\n"
        "/buy — покупка\n"
        "/id — мой Telegram ID\n\n"
        "<i>Используй бот только для проверки своих данных и целей, "
        "на которые есть разрешение.</i>"
    )
    markup = main_menu(is_admin(user_id))
    if edit and isinstance(target, Message):
        try:
            await target.edit_text(text, reply_markup=markup, parse_mode="HTML")
            return
        except TelegramBadRequest:
            pass
    await target.answer(text, reply_markup=markup, parse_mode="HTML")


# -------------------------------------------------------------------- start
@dp.message(CommandStart())
async def start(message: Message, state: FSMContext):
    await state.clear()
    await db.touch_user(message.from_user)
    if not await subscribed(message.from_user.id):
        await message.answer(
            "👋 <b>Добро пожаловать в KasparovTool!</b>\n\n"
            "Для доступа подпишись на наш канал.",
            reply_markup=subscribe_keyboard(config.channel_url),
            parse_mode="HTML",
        )
        return
    await send_home(message, message.from_user.id)


@dp.message(Command("menu"))
async def menu_cmd(message: Message, state: FSMContext):
    await state.clear()
    await db.touch_user(message.from_user)
    if not await guard_message(message):
        return
    await send_home(message, message.from_user.id)


@dp.message(Command("id"))
async def id_cmd(message: Message):
    await message.answer(f"🆔 Твой Telegram ID: <code>{message.from_user.id}</code>", parse_mode="HTML")


@dp.callback_query(F.data == "check_sub")
async def check_sub(callback: CallbackQuery):
    CHANNEL_CACHE.pop(callback.from_user.id, None)
    if await subscribed(callback.from_user.id):
        await callback.answer("Подписка подтверждена!")
        await send_home(callback.message, callback.from_user.id, edit=True)
    else:
        await callback.answer("Подписка пока не найдена. Подпишись и попробуй снова.", show_alert=True)


# --------------------------------------------------------------------- menu
@dp.callback_query(F.data == "menu")
async def menu_cb(callback: CallbackQuery, state: FSMContext):
    await state.clear()
    if not await guard_callback(callback):
        return
    await callback.answer()
    await send_home(callback.message, callback.from_user.id, edit=True)


@dp.callback_query(F.data == "cats")
async def cats_cb(callback: CallbackQuery):
    if not await guard_callback(callback):
        return
    await callback.answer()
    lines = [header(), "🗂 <b>Разделы проверок</b>", ""]
    for key, (label, desc) in CATEGORIES.items():
        lines.append(f"<b>{fmt.esc(label)}</b> — {fmt.esc(desc)}")
    try:
        await callback.message.edit_text(
            "\n".join(lines), reply_markup=categories_menu(), parse_mode="HTML"
        )
    except TelegramBadRequest:
        await callback.message.answer("\n".join(lines), reply_markup=categories_menu(), parse_mode="HTML")


@dp.callback_query(F.data.startswith("cat:"))
async def cat_cb(callback: CallbackQuery):
    if not await guard_callback(callback):
        return
    key = callback.data.split(":", 1)[1]
    if key not in CATEGORIES:
        await callback.answer("Раздел не найден", show_alert=True)
        return
    label, desc = CATEGORIES[key]
    await callback.answer()
    text = f"{header()}\n<b>{fmt.esc(label)}</b>\n<i>{fmt.esc(desc)}</i>\n\nВыбери проверку:"
    try:
        await callback.message.edit_text(text, reply_markup=category_menu(key), parse_mode="HTML")
    except TelegramBadRequest:
        await callback.message.answer(text, reply_markup=category_menu(key), parse_mode="HTML")


@dp.callback_query(F.data.startswith("mod:"))
async def mod_cb(callback: CallbackQuery, state: FSMContext):
    if not await guard_callback(callback):
        return
    key = callback.data.split(":", 1)[1]
    module = MODULES.get(key)
    if module is None:
        await callback.answer("Модуль не найден", show_alert=True)
        return
    snapshot = await db.access_snapshot(callback.from_user.id)
    if not snapshot.get("has_access") and not is_admin(callback.from_user.id):
        await callback.answer("Нет активного доступа", show_alert=True)
        await show_buy(callback.message)
        return
    await state.set_state(Search.waiting)
    await state.update_data(module_key=key)
    await callback.answer()
    text = (
        f"{header()}\n"
        f"<b>{module.emoji} {fmt.esc(module.label)}</b>\n\n"
        f"{fmt.esc(module.prompt)}\n\n"
        f"Пример: <code>{fmt.esc(module.example)}</code>\n"
        "Стоимость: <b>1 запрос</b> или входит в подписку."
    )
    try:
        await callback.message.edit_text(text, reply_markup=search_keyboard(key), parse_mode="HTML")
    except TelegramBadRequest:
        await callback.message.answer(text, reply_markup=search_keyboard(key), parse_mode="HTML")


@dp.callback_query(F.data.startswith("again:"))
async def again_cb(callback: CallbackQuery, state: FSMContext):
    key = callback.data.split(":", 1)[1]
    if not await guard_callback(callback):
        return
    module = MODULES.get(key)
    if module is None:
        await callback.answer("Модуль не найден", show_alert=True)
        return
    await state.set_state(Search.waiting)
    await state.update_data(module_key=key)
    await callback.answer()
    text = (
        f"{header()}\n"
        f"<b>{module.emoji} {fmt.esc(module.label)}</b>\n\n"
        f"{fmt.esc(module.prompt)}\n\n"
        f"Пример: <code>{fmt.esc(module.example)}</code>"
    )
    try:
        await callback.message.edit_text(text, reply_markup=search_keyboard(key), parse_mode="HTML")
    except TelegramBadRequest:
        await callback.message.answer(text, reply_markup=search_keyboard(key), parse_mode="HTML")


@dp.callback_query(F.data == "cancel")
async def cancel_cb(callback: CallbackQuery, state: FSMContext):
    await state.clear()
    await callback.answer("Отменено")
    await send_home(callback.message, callback.from_user.id, edit=True)


# -------------------------------------------------------------------- buy/account
@dp.callback_query(F.data == "buy")
async def buy_cb(callback: CallbackQuery):
    if not await guard_callback(callback):
        return
    await callback.answer()
    await show_buy(callback.message, edit=True)


@dp.callback_query(F.data == "account")
async def account_cb(callback: CallbackQuery):
    if not await guard_callback(callback):
        return
    await callback.answer()
    await show_account(callback.message, callback.from_user.id, edit=True)


@dp.callback_query(F.data == "help")
async def help_cb(callback: CallbackQuery):
    await callback.answer()
    await show_help(callback.message, callback.from_user.id, edit=True)


@dp.message(Command("buy"))
async def buy_cmd(message: Message, state: FSMContext):
    await state.clear()
    if not await guard_message(message):
        return
    await show_buy(message)


@dp.message(Command("account", "balance"))
async def account_cmd(message: Message, state: FSMContext):
    await state.clear()
    if not await guard_message(message):
        return
    await show_account(message, message.from_user.id)


@dp.message(Command("help"))
async def help_cmd(message: Message, state: FSMContext):
    await state.clear()
    await show_help(message, message.from_user.id)


@dp.message(Command("cancel"))
async def cancel_cmd(message: Message, state: FSMContext):
    await state.clear()
    await message.answer(
        "✅ Действие отменено.",
        reply_markup=main_menu(is_admin(message.from_user.id)),
        parse_mode="HTML",
    )


@dp.message(Command("topup"))
async def topup_cmd(message: Message, state: FSMContext):
    await state.clear()
    if not await guard_message(message):
        return
    await message.answer(
        f"💬 Покупка запросов и подписок — напрямую у <b>@{fmt.esc(config.payment_contact)}</b>.",
        reply_markup=buy_keyboard(config.payment_url, config.payment_contact),
        parse_mode="HTML",
    )


# ------------------------------------------------------------------- search
@dp.message(StateFilter(Search.waiting), F.text, ~F.text.startswith("/"))
async def search_input(message: Message, state: FSMContext):
    data = await state.get_data()
    module_key = data.get("module_key")
    module = MODULES.get(module_key or "")
    if module is None:
        await state.clear()
        await message.answer("Сессия поиска истекла. Открой меню заново.", reply_markup=main_menu(is_admin(message.from_user.id)))
        return

    if not await guard_message(message):
        return

    problem = validate_input(module_key, message.text or "")
    if problem:
        await message.answer(f"⚠️ {problem}", parse_mode="HTML")
        return

    charged = not is_admin(message.from_user.id)
    if charged:
        ok, snapshot = await db.consume_access(message.from_user.id, f"search:{module_key}")
        if not ok:
            await state.clear()
            await message.answer(
                "❌ <b>Запросы закончились</b>\n\n"
                f"Купи доступ у <b>@{fmt.esc(config.payment_contact)}</b>.",
                reply_markup=buy_keyboard(config.payment_url, config.payment_contact),
                parse_mode="HTML",
            )
            return

    status = await message.answer("⏳ <b>Выполняю проверку…</b>\n<i>Это может занять до 30 секунд.</i>", parse_mode="HTML")
    token = secrets.token_hex(16)
    pdf_path = str(DOSSIER_DIR / f"{token}.pdf") if module.handler == "dossier" else None

    try:
        payload = await run_engine(
            module_key,
            message.text,
            operator_id=message.from_user.id,
            pdf_path=pdf_path,
        )
        result = payload["result"]
        result.setdefault("query", message.text)
        render_key = payload.get("detected") or module_key
        text = fmt.format_result(render_key, result)
        if module.handler == "dossier":
            json_path = DOSSIER_DIR / f"{token}.json"
            json_path.write_text(json.dumps(result, ensure_ascii=False, indent=2), encoding="utf-8")
            if payload.get("pdf"):
                pdf_path = payload["pdf"]["path"]
            markup = result_keyboard(render_key, token=token, dossier=True)
        else:
            json_path = None
            username = result.get("target") if render_key == "username" else None
            markup = result_keyboard(render_key, username=username)

        await status.edit_text(text, reply_markup=markup, parse_mode="HTML")

        # Full JSON is attached when the Telegram message was shortened.
        if json_path is not None and json_path.is_file():
            try:
                await message.answer_document(
                    FSInputFile(str(json_path), filename=f"dossier-{token}.json"),
                    caption="🗂 Полный JSON-отчёт",
                )
            except Exception:
                log.exception("Cannot send dossier JSON")
        elif len(text) >= fmt.MAX_LEN:
            report = DOSSIER_DIR / f"{token}.json"
            report.write_text(json.dumps(result, ensure_ascii=False, indent=2), encoding="utf-8")
            try:
                await message.answer_document(
                    FSInputFile(str(report), filename=f"report-{module_key}-{token[:8]}.json"),
                    caption="🗂 Полный отчёт в JSON",
                )
            except Exception:
                log.exception("Cannot send report JSON")
    except Exception as exc:
        log.exception("Search failed for %s", module_key)
        if charged:
            await db.refund_one(message.from_user.id)
        await status.edit_text(
            "❌ <b>Не удалось выполнить проверку</b>\n\n"
            f"{fmt.esc(str(exc)[:600])}\n\n"
            + ("Запрос возвращён на баланс." if charged else "Попробуйте ещё раз."),
            parse_mode="HTML",
        )
    finally:
        await state.clear()


@dp.message(StateFilter(Search.waiting), F.text.is_(None))
async def search_nontext(message: Message):
    await message.answer("⚠️ Отправь запрос текстом или нажми «❌ Отмена».")


# ------------------------------------------------------------- dossier files
@dp.callback_query(F.data.startswith("dos:pdf:"))
async def dossier_pdf_cb(callback: CallbackQuery):
    if not await guard_callback(callback):
        return
    token = callback.data.split(":", 2)[2]
    if not re.fullmatch(r"[a-f0-9]{8,64}", token):
        await callback.answer("Некорректная ссылка на файл.", show_alert=True)
        return
    path = DOSSIER_DIR / f"{token}.pdf"
    if not path.is_file():
        await callback.answer("PDF ещё не готов. Собери досье заново.", show_alert=True)
        return
    await callback.answer("Отправляю PDF…")
    await callback.message.answer_document(
        FSInputFile(str(path), filename=f"osint-dossier-{token[:8]}.pdf"),
        caption="📄 <b>OSINT-досье</b>\n<i>Готовый PDF-отчёт.</i>",
        parse_mode="HTML",
    )


@dp.callback_query(F.data.startswith("dos:json:"))
async def dossier_json_cb(callback: CallbackQuery):
    if not await guard_callback(callback):
        return
    token = callback.data.split(":", 2)[2]
    if not re.fullmatch(r"[a-f0-9]{8,64}", token):
        await callback.answer("Некорректная ссылка на файл.", show_alert=True)
        return
    path = DOSSIER_DIR / f"{token}.json"
    if not path.is_file():
        await callback.answer("JSON не найден.", show_alert=True)
        return
    await callback.answer("Отправляю JSON…")
    await callback.message.answer_document(
        FSInputFile(str(path), filename=f"dossier-{token[:8]}.json"),
        caption="🗂 Полный JSON-отчёт",
    )


@dp.callback_query(F.data.startswith("dos:build:"))
async def dossier_build_cb(callback: CallbackQuery, state: FSMContext):
    if not await guard_callback(callback):
        return
    username = callback.data.split(":", 2)[2]
    problem = validate_input("dossier", username)
    if problem:
        await callback.answer(problem[:180], show_alert=True)
        return
    snapshot = await db.access_snapshot(callback.from_user.id)
    charged = not is_admin(callback.from_user.id)
    if not snapshot.get("has_access") and charged:
        await callback.answer("Нет активного доступа", show_alert=True)
        return
    if charged:
        ok, _ = await db.consume_access(callback.from_user.id, "dossier:build")
        if not ok:
            await callback.answer("Запросы закончились", show_alert=True)
            return
    await callback.answer("Собираю PDF-досье…")
    status = await callback.message.answer(
        "⏳ <b>Собираю PDF-досье…</b>\n<i>Проверяю десятки площадок.</i>",
        parse_mode="HTML",
    )
    token = secrets.token_hex(16)
    pdf_path = str(DOSSIER_DIR / f"{token}.pdf")
    try:
        payload = await run_engine(
            "dossier",
            username,
            operator_id=callback.from_user.id,
            pdf_path=pdf_path,
        )
        result = payload["result"]
        result.setdefault("query", username)
        pdf_path = payload.get("pdf", {}).get("path") or str(DOSSIER_DIR / f"{token}.pdf")
        json_path = DOSSIER_DIR / f"{token}.json"
        json_path.write_text(json.dumps(result, ensure_ascii=False, indent=2), encoding="utf-8")
        text = fmt.format_result("dossier", result)
        await status.edit_text(
            text,
            reply_markup=result_keyboard("dossier", token=token, dossier=True),
            parse_mode="HTML",
        )
        if Path(pdf_path).is_file():
            await callback.message.answer_document(
                FSInputFile(pdf_path, filename=f"osint-dossier-{username}.pdf"),
                caption=f"📄 <b>Досье @{fmt.esc(username)}</b>",
                parse_mode="HTML",
            )
        else:
            await callback.message.answer("⚠️ PDF не создан: " + fmt.esc(str(payload.get("pdf_error") or "неизвестная ошибка")))
    except Exception as exc:
        log.exception("Dossier build failed")
        if charged:
            await db.refund_one(callback.from_user.id)
        await status.edit_text(f"❌ Не удалось собрать досье: {fmt.esc(str(exc)[:500])}", parse_mode="HTML")


# -------------------------------------------------------------------- admin
@dp.message(Command("admin"))
async def admin_cmd(message: Message, state: FSMContext):
    await state.clear()
    if not is_admin(message.from_user.id):
        return
    await message.answer(await admin_text(), reply_markup=admin_menu(), parse_mode="HTML")


async def admin_text() -> str:
    stats = await db.stats()
    return (
        f"{header()}\n"
        "🛠 <b>Админ-панель</b>\n\n"
        f"👥 Пользователей: <b>{stats['users']}</b>\n"
        f"💎 Активных подписок: <b>{stats['active_subs']}</b>\n"
        f"🎟 Запросов на балансах: <b>{stats['credits']}</b>\n"
        f"💰 Заявок на оплату: <b>{stats['pending']}</b>\n"
        f"🚫 Заблокировано: <b>{stats['blocked']}</b>\n\n"
        "Выбери действие:"
    )


@dp.callback_query(F.data == "admin")
async def admin_cb(callback: CallbackQuery, state: FSMContext):
    if not is_admin(callback.from_user.id):
        await callback.answer("Нет доступа", show_alert=True)
        return
    await state.clear()
    await callback.answer()
    try:
        await callback.message.edit_text(await admin_text(), reply_markup=admin_menu(), parse_mode="HTML")
    except TelegramBadRequest:
        await callback.message.answer(await admin_text(), reply_markup=admin_menu(), parse_mode="HTML")


@dp.callback_query(F.data.startswith("adm:users:"))
async def admin_users_cb(callback: CallbackQuery):
    if not is_admin(callback.from_user.id):
        await callback.answer("Нет доступа", show_alert=True)
        return
    page = int(callback.data.split(":")[2] or 0)
    users = await db.users_page(limit=8, offset=page * 8)
    if not users and page > 0:
        page = 0
        users = await db.users_page(limit=8, offset=0)
    lines = [header(), f"👥 <b>Пользователи · стр. {page + 1}</b>", ""]
    if not users:
        lines.append("Пока нет пользователей.")
    else:
        lines.append("Нажми на пользователя, чтобы выдать подписку.")
    await callback.answer()
    try:
        await callback.message.edit_text(
            "\n".join(lines),
            reply_markup=admin_users_keyboard(users, page),
            parse_mode="HTML",
        )
    except TelegramBadRequest:
        await callback.message.answer(
            "\n".join(lines),
            reply_markup=admin_users_keyboard(users, page),
            parse_mode="HTML",
        )


@dp.callback_query(F.data == "adm:grant")
async def admin_grant_cb(callback: CallbackQuery):
    if not is_admin(callback.from_user.id):
        await callback.answer("Нет доступа", show_alert=True)
        return
    users = await db.users_page(limit=8, offset=0)
    await callback.answer()
    lines = [
        header(),
        "🎫 <b>Выдать подписку</b>",
        "",
        "Выбери пользователя из списка или введи ID вручную.",
    ]
    try:
        await callback.message.edit_text(
            "\n".join(lines),
            reply_markup=admin_users_keyboard(users, 0),
            parse_mode="HTML",
        )
    except TelegramBadRequest:
        await callback.message.answer(
            "\n".join(lines),
            reply_markup=admin_users_keyboard(users, 0),
            parse_mode="HTML",
        )


@dp.callback_query(F.data == "adm:grant_manual")
async def admin_grant_manual_cb(callback: CallbackQuery, state: FSMContext):
    if not is_admin(callback.from_user.id):
        await callback.answer("Нет доступа", show_alert=True)
        return
    await state.set_state(Admin.grant_user)
    await callback.answer()
    await callback.message.answer(
        "🔢 Отправь Telegram ID пользователя, которому нужно выдать подписку.\n"
        "Пользователь может узнать ID командой /id.",
        reply_markup=search_keyboard("admin"),
        parse_mode="HTML",
    )


@dp.callback_query(F.data.startswith("adm:user:"))
async def admin_user_cb(callback: CallbackQuery):
    if not is_admin(callback.from_user.id):
        await callback.answer("Нет доступа", show_alert=True)
        return
    user_id = int(callback.data.split(":")[2])
    user = await db.get_user(user_id)
    name = (user["first_name"] if user else "") or (user["username"] if user else "") or str(user_id)
    await callback.answer()
    text = (
        f"{header()}\n"
        f"🎫 <b>Подписка для {fmt.esc(name)}</b>\n"
        f"ID: <code>{user_id}</code>\n\n"
        "Выбери тариф. Новая подписка заменит текущую активную.\n"
    )
    try:
        await callback.message.edit_text(text, reply_markup=admin_plans_keyboard(user_id), parse_mode="HTML")
    except TelegramBadRequest:
        await callback.message.answer(text, reply_markup=admin_plans_keyboard(user_id), parse_mode="HTML")


@dp.callback_query(F.data.startswith("adm:plan:"))
async def admin_plan_cb(callback: CallbackQuery):
    if not is_admin(callback.from_user.id):
        await callback.answer("Нет доступа", show_alert=True)
        return
    _, _, plan_key, raw_user_id = callback.data.split(":")
    user_id = int(raw_user_id)
    plan = get_plan(plan_key)
    if plan is None:
        await callback.answer("Тариф не найден", show_alert=True)
        return
    user = await db.get_user(user_id)
    if user is None:
        await callback.answer("Пользователь не найден", show_alert=True)
        return
    await db.grant_subscription(user_id, plan, created_by=callback.from_user.id)
    await callback.answer("Подписка выдана")
    try:
        await bot.send_message(
            user_id,
            f"🎉 <b>Подписка активирована!</b>\n\n"
            f"Тариф: <b>{fmt.esc(plan.label)}</b>\n"
            f"{fmt.esc(plan.description)}\n\n"
            "Открой /menu и выбирай проверку.",
            parse_mode="HTML",
        )
    except TelegramForbiddenError:
        pass
    except Exception:
        log.exception("Cannot notify user %s", user_id)
    text = (
        f"{header()}\n"
        "✅ <b>Подписка выдана</b>\n\n"
        f"Пользователь: <code>{user_id}</code>\n"
        f"Тариф: <b>{fmt.esc(plan.label)}</b>\n"
        f"{fmt.esc(plan.description)}"
    )
    try:
        await callback.message.edit_text(text, reply_markup=admin_menu(), parse_mode="HTML")
    except TelegramBadRequest:
        await callback.message.answer(text, reply_markup=admin_menu(), parse_mode="HTML")


@dp.callback_query(F.data == "adm:revoke")
async def admin_revoke_cb(callback: CallbackQuery, state: FSMContext):
    if not is_admin(callback.from_user.id):
        await callback.answer("Нет доступа", show_alert=True)
        return
    await state.set_state(Admin.revoke_user)
    await callback.answer()
    await callback.message.answer(
        "❌ Отправь Telegram ID пользователя, у которого нужно снять подписку.",
        reply_markup=search_keyboard("admin"),
        parse_mode="HTML",
    )


@dp.message(StateFilter(Admin.grant_user), F.text)
async def admin_grant_input(message: Message, state: FSMContext):
    if not is_admin(message.from_user.id):
        return
    raw = (message.text or "").strip()
    if not raw.isdigit():
        await message.answer("ID должен состоять из цифр. Попробуй ещё раз.")
        return
    user_id = int(raw)
    user = await db.get_user(user_id)
    if user is None:
        await message.answer("Пользователь не найден. Он должен хотя бы раз открыть бота (/start).")
        return
    await state.clear()
    name = user["first_name"] or user["username"] or str(user_id)
    await message.answer(
        f"🎫 <b>Подписка для {fmt.esc(name)}</b>\nID: <code>{user_id}</code>\n\n"
        "Выбери тариф. Новая подписка заменит текущую активную.",
        reply_markup=admin_plans_keyboard(user_id),
        parse_mode="HTML",
    )


@dp.message(StateFilter(Admin.revoke_user), F.text)
async def admin_revoke_input(message: Message, state: FSMContext):
    if not is_admin(message.from_user.id):
        return
    raw = (message.text or "").strip()
    if not raw.isdigit():
        await message.answer("ID должен состоять из цифр. Попробуй ещё раз.")
        return
    user_id = int(raw)
    await db.revoke_subscription(user_id)
    await state.clear()
    try:
        await bot.send_message(user_id, "ℹ️ Твоя подписка была снята администратором.")
    except Exception:
        pass
    await message.answer(
        f"✅ Подписка пользователя <code>{user_id}</code> снята.",
        reply_markup=admin_menu(),
        parse_mode="HTML",
    )


@dp.callback_query(F.data == "adm:topups")
async def admin_topups_cb(callback: CallbackQuery):
    await _render_topups(callback, answer=True)


async def _render_topups(callback: CallbackQuery, answer: bool = True):
    if not is_admin(callback.from_user.id):
        if answer:
            await callback.answer("Нет доступа", show_alert=True)
        return
    rows = await db.pending_topups()
    lines = [header(), f"💰 <b>Заявки на оплату ({len(rows)})</b>", ""]
    if not rows:
        lines.append("Ожидающих заявок нет.")
    else:
        for req in rows:
            lines.append(f"#{req['id']} · user <code>{req['user_id']}</code> · {req['amount']} запросов")
    if answer:
        await callback.answer()
    try:
        await callback.message.edit_text(
            "\n".join(lines), reply_markup=admin_topups_keyboard(rows), parse_mode="HTML"
        )
    except TelegramBadRequest:
        await callback.message.answer(
            "\n".join(lines), reply_markup=admin_topups_keyboard(rows), parse_mode="HTML"
        )


@dp.callback_query(F.data.startswith("adm:approve:"))
async def admin_approve_cb(callback: CallbackQuery):
    if not is_admin(callback.from_user.id):
        await callback.answer("Нет доступа", show_alert=True)
        return
    req_id = int(callback.data.split(":")[2])
    req = await db.get_topup(req_id)
    if not req or req["status"] != "pending":
        await callback.answer("Заявка не найдена или уже обработана", show_alert=True)
        return
    ok, balance = await db.change_credits(
        req["user_id"], req["amount"], f"approved top-up #{req_id}", callback.from_user.id
    )
    if not ok:
        await callback.answer("Пользователь не найден", show_alert=True)
        return
    await db.close_topup(req_id, "approved")
    try:
        await bot.send_message(
            req["user_id"],
            f"✅ <b>Оплата подтверждена!</b>\nНачислено <b>{req['amount']}</b> запросов.\nБаланс: <b>{balance}</b>.",
            parse_mode="HTML",
        )
    except Exception:
        pass
    await callback.answer("Подтверждено")
    await _render_topups(callback, answer=False)


@dp.callback_query(F.data.startswith("adm:reject:"))
async def admin_reject_cb(callback: CallbackQuery):
    if not is_admin(callback.from_user.id):
        await callback.answer("Нет доступа", show_alert=True)
        return
    req_id = int(callback.data.split(":")[2])
    await db.close_topup(req_id, "rejected")
    await callback.answer("Отклонено")
    await _render_topups(callback, answer=False)


@dp.callback_query(F.data == "adm:stats")
async def admin_stats_cb(callback: CallbackQuery):
    if not is_admin(callback.from_user.id):
        await callback.answer("Нет доступа", show_alert=True)
        return
    await callback.answer()
    try:
        await callback.message.edit_text(await admin_text(), reply_markup=admin_menu(), parse_mode="HTML")
    except TelegramBadRequest:
        await callback.message.answer(await admin_text(), reply_markup=admin_menu(), parse_mode="HTML")


@dp.callback_query(F.data == "adm:broadcast")
async def admin_broadcast_cb(callback: CallbackQuery, state: FSMContext):
    if not is_admin(callback.from_user.id):
        await callback.answer("Нет доступа", show_alert=True)
        return
    await state.set_state(Admin.broadcast)
    await callback.answer()
    await callback.message.answer(
        "📢 Отправь текст рассылки. Он уйдёт всем пользователям бота.",
        reply_markup=search_keyboard("admin"),
        parse_mode="HTML",
    )


@dp.message(StateFilter(Admin.broadcast), F.text)
async def admin_broadcast_input(message: Message, state: FSMContext):
    if not is_admin(message.from_user.id):
        return
    text = message.html_text or fmt.esc(message.text or "")
    await state.clear()
    users = await db.all_user_ids()
    sent = 0
    failed = 0
    progress = await message.answer(f"📢 Рассылка… 0/{len(users)}")
    for index, user_id in enumerate(users, start=1):
        try:
            await bot.send_message(user_id, text, parse_mode="HTML")
            sent += 1
        except Exception:
            failed += 1
        if index % 25 == 0:
            try:
                await progress.edit_text(f"📢 Рассылка… {index}/{len(users)}")
            except TelegramBadRequest:
                pass
        await asyncio.sleep(0.05)
    await progress.edit_text(
        f"✅ <b>Рассылка завершена</b>\nОтправлено: <b>{sent}</b>\nОшибок: <b>{failed}</b>",
        parse_mode="HTML",
    )


# --------------------------------------------------------- legacy admin cmds
@dp.message(Command("grant"))
async def grant_cmd(message: Message):
    if not is_admin(message.from_user.id):
        return
    parts = (message.text or "").split()
    if len(parts) != 3 or not parts[1].isdigit():
        await message.answer("Формат: /grant USER_ID PLAN\nТарифы: trial, day, week, month, queries_50, queries_200")
        return
    plan = get_plan(parts[2])
    if plan is None:
        await message.answer("Неизвестный тариф. Доступны: trial, day, week, month, queries_50, queries_200")
        return
    user_id = int(parts[1])
    if await db.get_user(user_id) is None:
        await message.answer("Пользователь не найден.")
        return
    await db.grant_subscription(user_id, plan, created_by=message.from_user.id)
    try:
        await bot.send_message(
            user_id,
            f"🎉 Подписка активирована: <b>{fmt.esc(plan.label)}</b> ({fmt.esc(plan.description)}).",
            parse_mode="HTML",
        )
    except Exception:
        pass
    await message.answer(f"✅ Выдано: user {user_id}, тариф {plan.key}.")


@dp.message(Command("revoke"))
async def revoke_cmd(message: Message):
    if not is_admin(message.from_user.id):
        return
    parts = (message.text or "").split()
    if len(parts) != 2 or not parts[1].isdigit():
        await message.answer("Формат: /revoke USER_ID")
        return
    count = await db.revoke_subscription(int(parts[1]))
    await message.answer(f"Снято активных подписок: {count}.")


@dp.message(Command("addcredits"))
async def addcredits(message: Message):
    if not is_admin(message.from_user.id):
        return
    p = (message.text or "").split()
    if len(p) != 3 or not p[1].isdigit() or not p[2].isdigit() or int(p[2]) < 1:
        await message.answer("Формат: /addcredits USER_ID AMOUNT")
        return
    ok, bal = await db.change_credits(int(p[1]), int(p[2]), "admin top-up", message.from_user.id)
    await message.answer(f"Начисление выполнено. Баланс: {bal}" if ok else "Пользователь не найден.")
    if ok:
        try:
            await bot.send_message(int(p[1]), f"✅ Тебе начислено {int(p[2])} запросов. Баланс: {bal}.")
        except Exception:
            pass


@dp.message(Command("takecredits"))
async def takecredits(message: Message):
    if not is_admin(message.from_user.id):
        return
    p = (message.text or "").split()
    if len(p) != 3 or not p[1].isdigit() or not p[2].isdigit() or int(p[2]) < 1:
        await message.answer("Формат: /takecredits USER_ID AMOUNT")
        return
    ok, bal = await db.change_credits(int(p[1]), -int(p[2]), "admin deduction", message.from_user.id)
    await message.answer(
        f"Списание выполнено. Баланс: {bal}" if ok else f"Недостаточно средств. Баланс: {bal}"
    )


@dp.message(Command("approve"))
async def approve_cmd(message: Message):
    if not is_admin(message.from_user.id):
        return
    p = (message.text or "").split()
    if len(p) != 2 or not p[1].isdigit():
        await message.answer("Формат: /approve REQUEST_ID")
        return
    req = await db.get_topup(int(p[1]))
    if not req or req["status"] != "pending":
        await message.answer("Заявка не найдена или уже обработана.")
        return
    ok, bal = await db.change_credits(
        req["user_id"], req["amount"], f"approved top-up #{req['id']}", message.from_user.id
    )
    if ok:
        await db.close_topup(req["id"], "approved")
        await message.answer(f"Заявка #{req['id']} подтверждена. Баланс: {bal}.")
        try:
            await bot.send_message(
                req["user_id"],
                f"✅ Оплата подтверждена! Начислено {req['amount']} запросов. Баланс: {bal}.",
            )
        except Exception:
            pass


@dp.message(Command("pending"))
async def pending_cmd(message: Message):
    if not is_admin(message.from_user.id):
        return
    rows = await db.pending_topups()
    if not rows:
        await message.answer("Нет ожидающих заявок.")
        return
    await message.answer(
        "\n".join(f"#{r['id']}: user {r['user_id']}, {r['amount']} запросов" for r in rows)
    )


@dp.message(Command("users"))
async def users_cmd(message: Message):
    if not is_admin(message.from_user.id):
        return
    rows = await db.users_page(limit=30)
    if not rows:
        await message.answer("Пользователей пока нет.")
        return
    await message.answer(
        "Пользователи:\n"
        + "\n".join(
            f"{r['user_id']} @{r['username'] or '-'} — {r['credits']} запросов"
            for r in rows
        )
    )


@dp.message(Command("stats"))
async def stats_cmd(message: Message):
    if not is_admin(message.from_user.id):
        return
    stats = await db.stats()
    await message.answer(
        f"👥 Пользователей: {stats['users']}\n"
        f"💎 Активных подписок: {stats['active_subs']}\n"
        f"🎟 Запросов на балансах: {stats['credits']}\n"
        f"💰 Заявок: {stats['pending']}\n"
        f"🚫 Заблокировано: {stats['blocked']}"
    )


@dp.message(Command("block"))
async def block_cmd(message: Message):
    if not is_admin(message.from_user.id):
        return
    p = (message.text or "").split()
    if len(p) != 2 or not p[1].isdigit():
        await message.answer("Формат: /block USER_ID")
        return
    await db.block_user(int(p[1]), True)
    await message.answer("Пользователь заблокирован.")


@dp.message(Command("unblock"))
async def unblock_cmd(message: Message):
    if not is_admin(message.from_user.id):
        return
    p = (message.text or "").split()
    if len(p) != 2 or not p[1].isdigit():
        await message.answer("Формат: /unblock USER_ID")
        return
    await db.block_user(int(p[1]), False)
    await message.answer("Пользователь разблокирован.")


# ---------------------------------------------------------------------- main
async def set_commands():
    await bot.set_my_commands(
        [
            BotCommand(command="start", description="Главное меню"),
            BotCommand(command="menu", description="Разделы проверок"),
            BotCommand(command="account", description="Мой доступ"),
            BotCommand(command="buy", description="Купить подписку"),
            BotCommand(command="help", description="Помощь"),
        ]
    )


async def main():
    await db.init()
    await set_commands()
    log.info("Kasparov Telegram bot started; php bridge available=%s", php_bridge.available())
    await dp.start_polling(bot)


if __name__ == "__main__":
    asyncio.run(main())
