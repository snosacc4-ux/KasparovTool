from __future__ import annotations

import html
from datetime import datetime, timezone

MAX_LEN = 3900

STATUS_LABELS = {
    "confirmed": "✅ подтверждено",
    "probable": "🟡 вероятно",
    "not_found": "⚪ не найдено",
    "unchecked": "⛔ не удалось проверить",
    "error": "❌ ошибка",
    "manual": "🔗 ручная проверка",
    "manual_check": "🔗 ручная проверка",
    "source_response": "📡 ответ источника",
    "source_reported": "📡 источник сообщает",
    "retrieved": "📡 получено",
    "found": "✅ найдено",
    "verified": "✅ подтверждено",
    "not_checked": "⛔ не проверено",
    "no_data": "⚪ нет данных",
    "derived": "🧮 расчёт",
    "ready": "🔗 ссылка",
    "possible": "🟡 возможно",
    "unknown": "❔ неизвестно",
    "unverified": "🟡 не подтверждено",
    "unavailable": "⛔ недоступно",
    "external_lookup": "🔗 внешний поиск",
}

CATEGORY_LABELS = {
    "confirmed": "✅ Подтверждено",
    "probable": "🟡 Вероятно",
    "not_found": "⚪ Не найдено",
    "unchecked": "⛔ Не удалось проверить",
}


def category_counts(categories) -> list[tuple[str, int]]:
    if not isinstance(categories, dict):
        return []
    out: list[tuple[str, int]] = []
    for key, value in categories.items():
        if isinstance(value, list):
            count = len(value)
        elif isinstance(value, dict):
            records = value.get("records")
            count = len(records) if isinstance(records, list) else int(value.get("count", 0) or 0)
        else:
            try:
                count = int(value)
            except (TypeError, ValueError):
                continue
        out.append((CATEGORY_LABELS.get(str(key), str(key)), count))
    return out


def esc(value) -> str:
    return html.escape(str(value if value is not None else ""), quote=False)


def esc_url(value) -> str:
    return html.escape(str(value or ""), quote=True)


def clip(value, limit: int = 120) -> str:
    text = str(value if value is not None else "").replace("\n", " ").strip()
    return text if len(text) <= limit else text[: limit - 1] + "…"


def badge(status: str) -> str:
    return STATUS_LABELS.get(str(status).lower(), f"• {esc(status)}")


def brand(name: str, tagline: str) -> str:
    return f"<b>⚡ {esc(name)}</b>\n<i>{esc(tagline)}</i>\n━━━━━━━━━━━━━━━━━━"


def section(title: str) -> str:
    return f"\n<b>{esc(title)}</b>\n──────────────"


def kv_lines(data: dict, limit: int = 8) -> list[str]:
    lines = []
    for key, value in data.items():
        if value in (None, "", [], {}):
            continue
        if isinstance(value, (dict, list)):
            value = ", ".join(str(x) for x in value) if isinstance(value, list) else str(value)
        lines.append(f"• <b>{esc(key)}:</b> {esc(clip(value, 160))}")
        if len(lines) >= limit:
            break
    return lines


def record_block(record: dict, index: int | None = None) -> str:
    title = record.get("title") or record.get("platform") or record.get("source") or "Запись"
    source = record.get("source") or record.get("platform") or ""
    status = record.get("status") or ""
    url = record.get("url") or record.get("source_url") or ""
    data = record.get("data") if isinstance(record.get("data"), dict) else {}
    fields = record.get("fields") if isinstance(record.get("fields"), dict) else {}
    # Some PHP records put localized fields at the top level.
    extra = {
        k: v
        for k, v in record.items()
        if k
        not in {
            "title", "source", "status", "url", "source_url", "data", "icon",
            "verified", "evidence_level", "search_link", "platform", "platform_id",
            "category", "group", "http_code", "checked_at", "checked_at_local",
            "confidence", "evidence", "avatar", "bio", "website", "location",
            "created_at", "followers", "fields", "note", "username", "display_name",
            "from_cache", "method", "description",
        }
        and not isinstance(v, (dict, list))
    }
    merged = {**extra, **fields, **data}
    head = f"<b>{index}. {esc(title)}</b>" if index is not None else f"<b>{esc(title)}</b>"
    meta = []
    if source:
        meta.append(esc(clip(source, 60)))
    if status:
        meta.append(badge(status))
    lines = [head]
    if meta:
        lines.append(" · ".join(meta))
    evidence = record.get("evidence")
    if evidence and record.get("status") in {"confirmed", "probable"}:
        lines.append(f"<i>{esc(clip(evidence, 150))}</i>")
    description = record.get("description")
    if description:
        lines.append(f"<i>{esc(clip(description, 180))}</i>")
    lines.extend(kv_lines(merged, 5))
    if url.startswith("http"):
        lines.append(f'<a href="{esc_url(url)}">Открыть источник →</a>')
    return "\n".join(lines)


def render_records(records: list[dict], limit: int = 8, start: int = 1) -> str:
    if not records:
        return "\n<i>Записей нет.</i>"
    blocks = []
    for i, record in enumerate(records[:limit], start=start):
        if isinstance(record, dict):
            blocks.append(record_block(record, i))
    if len(records) > limit:
        blocks.append(f"\n<i>… и ещё {len(records) - limit} записей в полном отчёте.</i>")
    return "\n\n".join(blocks)


def warnings_block(warnings) -> str:
    if not warnings:
        return ""
    if isinstance(warnings, str):
        warnings = [warnings]
    items = [esc(clip(w, 220)) for w in warnings if w]
    if not items:
        return ""
    return "\n\n<b>⚠️ Примечания</b>\n" + "\n".join(f"• {w}" for w in items[:4])


def _summary_line(result: dict) -> str:
    total = result.get("total_found")
    if total is None:
        records = result.get("records")
        total = len(records) if isinstance(records, list) else 0
    return f"📊 Найдено записей: <b>{total}</b>"


def format_phone(result: dict) -> str:
    lines = ["<b>📱 Телефон</b>"]
    formatted = result.get("formatted") or result.get("query")
    lines.append(f"<b>{esc(formatted)}</b>")
    if result.get("valid") is False:
        lines.append("❌ Формат не распознан.")
    for label, key in (
        ("Страна", "country"),
        ("Регион", "region"),
        ("Город", "city"),
        ("Оператор", "operator_brand"),
        ("Тип линии", "line_type"),
        ("Диапазон DEF", "def_range"),
    ):
        if result.get(key):
            lines.append(f"• <b>{label}:</b> {esc(result[key])}")
    if result.get("note"):
        lines.append(f"\n<i>{esc(clip(result['note'], 240))}</i>")
    records = result.get("records") or []
    if records:
        lines.append(section("Источники и проверки"))
        lines.append(render_records(records, 6))
    lines.append(warnings_block(result.get("warnings")))
    return "\n".join(x for x in lines if x)


def format_domain(result: dict) -> str:
    target = result.get("domain") or result.get("query")
    lines = [f"<b>🌍 {esc(target)}</b>", _summary_line(result)]
    records = result.get("records") or []
    if records:
        lines.append(render_records(records, 10))
    lines.append(warnings_block(result.get("warnings")))
    return "\n".join(x for x in lines if x)


def format_dns(result: dict) -> str:
    target = result.get("domain") or result.get("query")
    lines = [f"<b>🧩 DNS · {esc(target)}</b>", _summary_line(result)]
    records = result.get("records") or []
    if records:
        lines.append(render_records(records, 8))
    lines.append(warnings_block(result.get("warnings")))
    return "\n".join(x for x in lines if x)


def format_email(result: dict) -> str:
    email = result.get("email") or result.get("query")
    lines = [f"<b>✉️ {esc(email)}</b>"]
    smtp = result.get("smtp_domain") or {}
    if smtp:
        lines.append(section("Почтовый домен"))
        for label, key in (
            ("Провайдер", "provider"),
            ("MX активен", "mx_active"),
            ("SPF", "spf_status"),
            ("DMARC", "dmarc_status"),
        ):
            if smtp.get(key) not in (None, ""):
                value = smtp[key]
                if isinstance(value, bool):
                    value = "да" if value else "нет"
                lines.append(f"• <b>{label}:</b> {esc(value)}")
        servers = smtp.get("mx_servers") or []
        if servers:
            hosts = ", ".join(str(s.get("host", s)) if isinstance(s, dict) else str(s) for s in servers[:5])
            lines.append(f"• <b>MX:</b> <code>{esc(clip(hosts, 180))}</code>")
    records = result.get("records") or []
    if records:
        lines.append(section("Публичные следы"))
        lines.append(render_records(records, 8))
    lines.append(warnings_block(result.get("warnings")))
    return "\n".join(x for x in lines if x)


def format_vehicle(result: dict) -> str:
    title = result.get("title") or result.get("query")
    lines = [f"<b>🚗 {esc(title)}</b>", _summary_line(result)]
    records = result.get("records") or []
    if records:
        lines.append(render_records(records, 8))
    lines.append(warnings_block(result.get("warnings")))
    return "\n".join(x for x in lines if x)


def format_business(result: dict) -> str:
    title = result.get("inn") or result.get("query")
    lines = [f"<b>🏢 {esc(title)}</b>", _summary_line(result)]
    records = result.get("records") or []
    if records:
        lines.append(render_records(records, 10))
    lines.append(warnings_block(result.get("warnings")))
    return "\n".join(x for x in lines if x)


def format_username(result: dict) -> str:
    target = result.get("target") or result.get("query")
    summary = result.get("summary") or {}
    lines = [f"<b>🔎 @{esc(target)}</b>"]
    if summary:
        lines.append(
            f"✅ {summary.get('confirmed', 0)} · 🟡 {summary.get('probable', 0)} · "
            f"⚪ {summary.get('not_found', 0)} · ⛔ {summary.get('unchecked', 0)}"
        )
    categories = result.get("categories") or {}
    counts = category_counts(categories)
    if counts:
        lines.append(section("Категории"))
        for label, count in counts:
            lines.append(f"• <b>{esc(label)}:</b> {count}")
    records = result.get("records") or []
    found = [r for r in records if isinstance(r, dict) and r.get("status") in {"confirmed", "probable"}]
    if found:
        lines.append(section("Найденные профили"))
        lines.append(render_records(found, 8))
    similar = result.get("similar") or result.get("similar_profiles") or []
    if similar:
        lines.append(section(f"Похожие профили ({len(similar)})"))
        lines.append(render_records(similar[:6], 6))
    lines.append(warnings_block(result.get("warnings") or result.get("notes")))
    return "\n".join(x for x in lines if x)


def format_dossier(result: dict) -> str:
    kind = result.get("kind", "username")
    target = result.get("target") or result.get("query")
    summary = result.get("summary") or {}
    icon = {"username": "🗂", "domain": "🌐", "hunter": "🎯"}.get(kind, "🗂")
    lines = [f"<b>{icon} Досье · {esc(target)}</b>"]
    lines.append(f"<i>ID: {esc(result.get('id', '—'))}</i>")
    if summary:
        lines.append(
            f"✅ {summary.get('confirmed', 0)} · 🟡 {summary.get('probable', 0)} · "
            f"⚪ {summary.get('not_found', 0)} · ⛔ {summary.get('unchecked', 0)}"
        )
        lines.append(
            f"📊 Всего: <b>{summary.get('total', 0)}</b> · источников: <b>{summary.get('sources', 0)}</b>"
        )
    categories = result.get("categories") or {}
    counts = category_counts(categories)
    if counts:
        lines.append(section("Категории"))
        for label, count in counts:
            lines.append(f"• <b>{esc(label)}:</b> {count}")
    records = result.get("records") or []
    found = [r for r in records if isinstance(r, dict) and r.get("status") in {"confirmed", "probable"}]
    if found:
        lines.append(section("Подтверждено и вероятно"))
        lines.append(render_records(found, 6))
    similar = result.get("similar_profiles") or result.get("similar") or []
    if similar:
        lines.append(section(f"Похожие профили ({len(similar)})"))
        lines.append(render_records(similar[:3], 3))
    comparison = result.get("comparison") or {}
    if isinstance(comparison, dict) and comparison.get("groups"):
        lines.append(section("Сравнение профилей"))
        groups = comparison["groups"]
        lines.append(f"• Групп совпадений: <b>{len(groups)}</b>")
        for group in groups[:2]:
            if isinstance(group, dict):
                lines.append(f"• {esc(clip(group.get('label') or group.get('key') or 'Группа', 80))}")
    notes = result.get("notes") or []
    if notes:
        lines.append(warnings_block(notes))
    return "\n".join(x for x in lines if x)


def format_generic(result: dict, title: str) -> str:
    lines = [f"<b>{esc(title)}</b>", _summary_line(result)]
    records = result.get("records") or []
    if records:
        lines.append(render_records(records, 10))
    lines.append(warnings_block(result.get("warnings")))
    return "\n".join(x for x in lines if x)


def format_result(module_key: str, result: dict) -> str:
    if module_key == "phone":
        text = format_phone(result)
    elif module_key in {"ip_domain", "domain_intel"}:
        text = format_domain(result)
    elif module_key == "dns":
        text = format_dns(result)
    elif module_key == "email":
        text = format_email(result)
    elif module_key in {"vin", "vehicle", "license_plate"}:
        text = format_vehicle(result)
    elif module_key in {"inn", "company", "inn_registry"}:
        text = format_business(result)
    elif module_key == "username":
        text = format_username(result)
    elif module_key.startswith("dossier"):
        text = format_dossier(result)
    else:
        labels = {
            "crypto": "🪙 Крипто",
            "github": "🐙 GitHub",
            "wayback": "🕰 Wayback",
            "google_dork": "🔍 Google Dork",
            "social": "🌐 Соцсети",
            "leak": "🕳 Утечки",
            "email_leak": "📧 Утечки email",
            "face": "🙂 Поиск по лицу",
            "photo_search": "🖼 Поиск по фото",
            "document": "📄 Документы",
            "spokeo": "🇺🇸 Spokeo",
            "pro_osint": "🧠 Pro OSINT",
            "darknet": "🌑 Даркнет",
            "holehe": "📨 Holehe",
            "spiderfoot": "🕸 SpiderFoot",
            "automation": "⚙️ Автоматизация",
            "urlscan": "🔬 URLScan",
            "scanning": "📡 Сканирование",
        }
        text = format_generic(result, labels.get(module_key, "🕵️ Результат"))
    return truncate(text)


def truncate(text: str, limit: int = MAX_LEN) -> str:
    if len(text) <= limit:
        return text
    cut = text[:limit]
    # Prefer a line boundary so we do not cut a card in the middle.
    if "\n" in cut:
        candidate = cut[: cut.rfind("\n")]
        if len(candidate) >= limit * 0.6:
            cut = candidate
    # Drop a partially written tag at the very end.
    last_open = cut.rfind("<")
    last_close = cut.rfind(">")
    if last_open > last_close:
        cut = cut[:last_open]
    # Close tags that were opened but not closed.
    for tag in ("b", "i", "code", "a", "pre"):
        if cut.count(f"<{tag}") > cut.count(f"</{tag}>"):
            cut += f"</{tag}>"
    return cut + "\n\n<i>… сообщение сокращено. Полный отчёт доступен в файле.</i>"


def human_date(iso: str | None) -> str:
    if not iso:
        return "—"
    try:
        dt = datetime.fromisoformat(iso.replace("Z", "+00:00"))
        if dt.tzinfo is None:
            dt = dt.replace(tzinfo=timezone.utc)
        return dt.astimezone().strftime("%d.%m.%Y %H:%M")
    except Exception:
        return iso[:16]
