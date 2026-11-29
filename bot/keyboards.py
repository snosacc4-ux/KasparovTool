from __future__ import annotations

from aiogram.types import InlineKeyboardButton, InlineKeyboardMarkup

from .catalog import CATEGORIES, modules_for
from .plans import PLAN_ORDER, PLANS


def _btn(text: str, data: str) -> InlineKeyboardButton:
    return InlineKeyboardButton(text=text, callback_data=data)


def _url(text: str, url: str) -> InlineKeyboardButton:
    return InlineKeyboardButton(text=text, url=url)


def main_menu(admin: bool = False) -> InlineKeyboardMarkup:
    rows = [
        [_btn("⚡ Быстрый поиск", "mod:auto")],
        [_btn("👤 Люди", "cat:people"), _btn("🌐 Сеть", "cat:network")],
        [_btn("🚗 Транспорт", "cat:transport"), _btn("🏢 Бизнес", "cat:business")],
        [_btn("🪙 Крипто", "cat:crypto"), _btn("🕵️ OSINT", "cat:osint")],
        [_btn("💳 Мой доступ", "account"), _btn("🛒 Купить", "buy")],
        [_btn("ℹ️ Помощь", "help")],
    ]
    if admin:
        rows.append([_btn("🛠 Админ-панель", "admin")])
    return InlineKeyboardMarkup(inline_keyboard=rows)


def categories_menu() -> InlineKeyboardMarkup:
    rows = []
    items = list(CATEGORIES.items())
    for i in range(0, len(items), 2):
        row = []
        for key, (label, _desc) in items[i : i + 2]:
            row.append(_btn(label, f"cat:{key}"))
        rows.append(row)
    rows.append([_btn("🏠 Главное меню", "menu")])
    return InlineKeyboardMarkup(inline_keyboard=rows)


def category_menu(category: str) -> InlineKeyboardMarkup:
    modules = modules_for(category)
    rows = []
    for i in range(0, len(modules), 2):
        row = []
        for module in modules[i : i + 2]:
            row.append(_btn(f"{module.emoji} {module.label}", f"mod:{module.key}"))
        rows.append(row)
    rows.append([_btn("⬅️ Назад", "cats"), _btn("🏠 Меню", "menu")])
    return InlineKeyboardMarkup(inline_keyboard=rows)


def search_keyboard(module_key: str) -> InlineKeyboardMarkup:
    return InlineKeyboardMarkup(
        inline_keyboard=[
            [_btn("❌ Отмена", "cancel")],
            [_btn("🏠 Меню", "menu")],
        ]
    )


def result_keyboard(
    module_key: str,
    token: str | None = None,
    dossier: bool = False,
    username: str | None = None,
) -> InlineKeyboardMarkup:
    rows = []
    if dossier and token:
        rows.append(
            [
                _btn("📄 PDF-досье", f"dos:pdf:{token}"),
                _btn("🗂 JSON", f"dos:json:{token}"),
            ]
        )
    if module_key == "username" and username:
        rows.append([_btn("📄 Собрать PDF-досье", f"dos:build:{username}")])
    rows.append([_btn("🔁 Ещё раз", f"again:{module_key}"), _btn("🏠 Меню", "menu")])
    return InlineKeyboardMarkup(inline_keyboard=rows)


def buy_keyboard(payment_url: str, contact: str) -> InlineKeyboardMarkup:
    return InlineKeyboardMarkup(
        inline_keyboard=[
            [_url(f"💬 Написать @{contact}", payment_url)],
            [_btn("🎫 Проверить доступ", "account"), _btn("🏠 Меню", "menu")],
        ]
    )


def account_keyboard(payment_url: str, contact: str) -> InlineKeyboardMarkup:
    return InlineKeyboardMarkup(
        inline_keyboard=[
            [_btn("🛒 Купить / продлить", "buy")],
            [_url(f"💬 Поддержка @{contact}", payment_url)],
            [_btn("🏠 Меню", "menu")],
        ]
    )


def subscribe_keyboard(channel_url: str) -> InlineKeyboardMarkup:
    return InlineKeyboardMarkup(
        inline_keyboard=[
            [_url("📢 Подписаться на канал", channel_url)],
            [_btn("🔄 Проверить подписку", "check_sub")],
        ]
    )


# --------------------------------------------------------------------- admin
def admin_menu() -> InlineKeyboardMarkup:
    return InlineKeyboardMarkup(
        inline_keyboard=[
            [_btn("🎫 Выдать подписку", "adm:grant"), _btn("❌ Снять подписку", "adm:revoke")],
            [_btn("💰 Заявки на оплату", "adm:topups"), _btn("👥 Пользователи", "adm:users:0")],
            [_btn("📊 Статистика", "adm:stats"), _btn("📢 Рассылка", "adm:broadcast")],
            [_btn("🏠 Меню", "menu")],
        ]
    )


def admin_users_keyboard(users, page: int) -> InlineKeyboardMarkup:
    rows = []
    for user in users:
        name = user["first_name"] or user["username"] or str(user["user_id"])
        name = name if len(name) <= 34 else name[:33] + "…"
        rows.append([_btn(f"👤 {name} · {user['user_id']}", f"adm:user:{user['user_id']}")])
    nav = []
    if page > 0:
        nav.append(_btn("⬅️", f"adm:users:{page - 1}"))
    nav.append(_btn("🔢 Ввести ID", "adm:grant_manual"))
    nav.append(_btn("➡️", f"adm:users:{page + 1}"))
    rows.append(nav)
    rows.append([_btn("⬅️ Админ-меню", "admin")])
    return InlineKeyboardMarkup(inline_keyboard=rows)


def admin_plans_keyboard(user_id: int) -> InlineKeyboardMarkup:
    rows = []
    for i in range(0, len(PLAN_ORDER), 2):
        row = []
        for key in PLAN_ORDER[i : i + 2]:
            plan = PLANS[key]
            row.append(_btn(f"{plan.emoji} {plan.description}", f"adm:plan:{key}:{user_id}"))
        rows.append(row)
    rows.append([_btn("⬅️ Назад", "adm:grant"), _btn("🏠 Админ-меню", "admin")])
    return InlineKeyboardMarkup(inline_keyboard=rows)


def admin_topups_keyboard(rows_data) -> InlineKeyboardMarkup:
    rows = []
    for req in list(rows_data)[:8]:
        rows.append(
            [
                _btn(f"✅ #{req['id']} · {req['amount']} запр.", f"adm:approve:{req['id']}"),
                _btn("❌", f"adm:reject:{req['id']}"),
            ]
        )
    rows.append([_btn("🔄 Обновить", "adm:topups"), _btn("⬅️ Админ-меню", "admin")])
    return InlineKeyboardMarkup(inline_keyboard=rows)


def back_keyboard(target: str = "menu", label: str = "🏠 Меню") -> InlineKeyboardMarkup:
    return InlineKeyboardMarkup(inline_keyboard=[[_btn(label, target)]])
