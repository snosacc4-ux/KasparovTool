from __future__ import annotations

import logging
import re

from . import extras, php_bridge
from .catalog import MODULES

log = logging.getLogger(__name__)


def _clean(value: str) -> str:
    return re.sub(r"[\x00-\x1f\x7f]+", " ", value).strip()


def detect_type(value: str) -> str:
    value = value.strip()
    if not value:
        return "fio"
    if re.fullmatch(r"[^@\s]+@[^@\s]+\.[^@\s]+", value):
        return "email"
    if re.fullmatch(r"(\d{1,3}\.){3}\d{1,3}", value) or ":" in value:
        return "ip_domain"
    if re.fullmatch(r"(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}", value.lower().rstrip(".")):
        return "ip_domain"
    compact = re.sub(r"[^A-Z0-9]", "", value.upper())
    if len(compact) == 17 and re.fullmatch(r"[A-HJ-NPR-Z0-9]{17}", compact):
        return "vin"
    digits = re.sub(r"\D", "", value)
    if digits and len(digits) >= 7:
        if value.startswith("+") or digits.startswith("8") or (len(digits) == 11 and digits.startswith("7")):
            return "phone"
        if len(digits) == 10 and digits.startswith("9"):
            return "phone"
        if len(digits) in (10, 12):
            return "inn"
    if re.fullmatch(r"[A-Za-z0-9._-]{2,39}", value.lstrip("@")):
        return "username"
    return "fio"


_DOMAIN_RE = re.compile(
    r"(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}"
)
_USERNAME_RE = re.compile(r"[A-Za-z0-9._-]{2,39}")
_VIN_RE = re.compile(r"[A-HJ-NPR-Z0-9]{17}")


def validate_input(module_key: str, query: str) -> str | None:
    """Return a friendly error message, or None when the value looks usable."""
    value = query.strip()
    if not value:
        return "Отправь значение для проверки."
    if len(value) > 300:
        return "Слишком длинный запрос (максимум 300 символов)."

    if module_key == "phone":
        digits = re.sub(r"\D", "", value)
        if not 7 <= len(digits) <= 15 or not re.fullmatch(r"[+\d\s()\-]+", value):
            return "Похоже, это не номер телефона. Пример: <code>+7 903 123-45-67</code>."
    elif module_key in {"email", "email_leak", "holehe"}:
        if not re.fullmatch(r"[^@\s]+@[^@\s]+\.[^@\s]{2,}", value):
            return "Нужен корректный email. Пример: <code>user@example.com</code>."
    elif module_key in {"vin"}:
        compact = re.sub(r"[^A-Z0-9]", "", value.upper())
        if not _VIN_RE.fullmatch(compact):
            return "VIN должен состоять из 17 символов (латиница и цифры, без I/O/Q)."
    elif module_key in {"inn", "inn_registry"}:
        digits = re.sub(r"\D", "", value)
        if len(digits) not in (10, 12):
            return "ИНН должен содержать 10 или 12 цифр."
    elif module_key in {"username", "social", "github"}:
        if not _USERNAME_RE.fullmatch(value.lstrip("@")):
            return "Ник: 2–39 символов, латиница, цифры, точка, дефис или подчёркивание."
    elif module_key in {"ip_domain", "dns", "domain_intel", "wayback", "scanning", "urlscan"}:
        target = re.sub(r"^https?://", "", value).split("/")[0]
        if not (
            re.fullmatch(r"(\d{1,3}\.){3}\d{1,3}", target)
            or ":" in target
            or _DOMAIN_RE.fullmatch(target.lower().rstrip("."))
        ):
            return "Нужен домен или IP. Пример: <code>example.com</code>."
    elif module_key == "dossier":
        if not _USERNAME_RE.fullmatch(value.lstrip("@")):
            return "Для досье нужен username: 2–39 символов, латиница, цифры, точка, дефис или подчёркивание."
    elif module_key in {"dossier_domain", "dossier_hunter"}:
        if not _DOMAIN_RE.fullmatch(value.lower().rstrip(".")):
            return "Для досье нужен домен. Пример: <code>example.com</code>."
    return None


async def run(module_key: str, query: str, *, operator_id: int = 0, pdf_path: str | None = None) -> dict:
    query = _clean(query)
    if not query:
        raise ValueError("Пустой запрос.")
    if len(query) > 300:
        raise ValueError("Слишком длинный запрос (максимум 300 символов).")

    # Auto-detection: re-route to the most likely module.
    if module_key == "auto":
        detected = detect_type(query)
        log.info("auto-detected %s for %r", detected, query[:40])
        return await run(detected, query, operator_id=operator_id, pdf_path=pdf_path)

    module = MODULES.get(module_key)
    if module is None:
        raise ValueError("Неизвестный модуль.")

    if module.handler == "extra":
        kind = module.extra
        if kind == "crypto":
            result = await extras.crypto_lookup(query)
        elif kind == "github":
            result = await extras.github_lookup(query)
        elif kind == "wayback":
            result = await extras.wayback_lookup(query)
        elif kind == "google_dork":
            result = extras.dork_lookup(query)
        elif kind == "social":
            result = extras.social_links(query)
        else:
            result = extras.manual_lookup(kind, query)
        result.setdefault("query", query)
        if kind == "social":
            result.setdefault("target", query.lstrip("@"))
        return {"result": result, "detected": module_key}

    if module.handler == "dossier":
        options = {"kind": module.dossier_kind or "username", "mode": "full", "operator_id": operator_id}
        if pdf_path:
            options["pdf_path"] = str(pdf_path)
        data = await php_bridge.call(
            {"type": "dossier", "query": query, "options": options},
            timeout=240.0,
        )
        return {"result": data["result"], "pdf": data.get("pdf"), "pdf_error": data.get("pdf_error"), "detected": module_key}

    payload = {"type": module.php_type or module_key, "query": query, "options": {}}
    if module.php_type in {"vehicle", "vin", "license_plate"}:
        payload["options"]["country"] = "auto"
    data = await php_bridge.call(payload, timeout=120.0)
    result = data["result"]
    result.setdefault("query", query)
    if module_key == "username":
        result.setdefault("target", query.lstrip("@"))
    return {"result": result, "detected": module_key}
