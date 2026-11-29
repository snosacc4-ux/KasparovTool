"""Small pure-Python modules that complement the PHP OSINT engine."""
from __future__ import annotations

import os
import re
from urllib.parse import quote_plus

import httpx

UA = {"User-Agent": "KasparovTool-Bot/2.0 (+https://t.me/kasparovtoolsup)"}
TIMEOUT = httpx.Timeout(14.0, connect=6.0)


def _record(title: str, source: str, **extra) -> dict:
    item = {"title": title, "source": source, "status": "source_response", "verified": True}
    item.update({k: v for k, v in extra.items() if v not in (None, "")})
    return item


def _result(kind: str, query: str, records: list[dict], warnings: list[str] | None = None) -> dict:
    return {
        "type": kind,
        "query": query,
        "records": records,
        "total_found": len(records),
        "warnings": warnings or [],
    }


# --------------------------------------------------------------------- crypto
def _detect_coin(value: str) -> str:
    value = value.strip()
    if re.fullmatch(r"0x[a-fA-F0-9]{40}", value):
        return "ETH"
    if re.fullmatch(r"T[1-9A-HJ-NP-Za-km-z]{33}", value):
        return "TRX"
    if re.fullmatch(r"(bc1|[13])[a-zA-HJ-NP-Z0-9]{25,62}", value):
        return "BTC"
    if re.fullmatch(r"(ltc1|[LM3])[a-zA-HJ-NP-Z0-9]{25,62}", value):
        return "LTC"
    return ""


async def crypto_lookup(query: str) -> dict:
    address = query.strip()
    coin = _detect_coin(address)
    records: list[dict] = []
    warnings: list[str] = []

    if not coin:
        return _result(
            "crypto",
            query,
            [],
            ["Не удалось определить сеть. Поддерживаются BTC, ETH, LTC и TRX."],
        )

    async with httpx.AsyncClient(timeout=TIMEOUT, headers=UA, follow_redirects=True) as client:
        try:
            if coin == "BTC":
                r = await client.get(f"https://mempool.space/api/address/{address}")
                r.raise_for_status()
                data = r.json()
                stats = data.get("chain_stats", {})
                funded = int(stats.get("funded_txo_sum", 0))
                spent = int(stats.get("spent_txo_sum", 0))
                balance = (funded - spent) / 100_000_000
                records.append(
                    _record(
                        "Баланс BTC",
                        "mempool.space",
                        data={
                            "Адрес": address,
                            "Баланс": f"{balance:.8f} BTC",
                            "Всего получено": f"{funded / 100_000_000:.8f} BTC",
                            "Всего отправлено": f"{spent / 100_000_000:.8f} BTC",
                            "Транзакций": int(stats.get("tx_count", 0)),
                        },
                        url=f"https://mempool.space/address/{address}",
                    )
                )
            elif coin == "ETH":
                r = await client.get(f"https://api.blockcypher.com/v1/eth/main/addrs/{address}/balance")
                if r.status_code == 200:
                    data = r.json()
                    balance = int(data.get("balance", 0)) / 1e18
                    records.append(
                        _record(
                            "Баланс ETH",
                            "BlockCypher",
                            data={
                                "Адрес": address,
                                "Баланс": f"{balance:.6f} ETH",
                                "Всего получено": f"{int(data.get('total_received', 0)) / 1e18:.6f} ETH",
                                "Всего отправлено": f"{int(data.get('total_sent', 0)) / 1e18:.6f} ETH",
                                "Транзакций": int(data.get("n_tx", 0)),
                            },
                            url=f"https://etherscan.io/address/{address}",
                        )
                    )
                else:
                    warnings.append("BlockCypher не вернул данные по ETH.")
            elif coin == "LTC":
                r = await client.get(f"https://api.blockcypher.com/v1/ltc/main/addrs/{address}/balance")
                r.raise_for_status()
                data = r.json()
                balance = int(data.get("balance", 0)) / 1e8
                records.append(
                    _record(
                        "Баланс LTC",
                        "BlockCypher",
                        data={
                            "Адрес": address,
                            "Баланс": f"{balance:.8f} LTC",
                            "Всего получено": f"{int(data.get('total_received', 0)) / 1e8:.8f} LTC",
                            "Всего отправлено": f"{int(data.get('total_sent', 0)) / 1e8:.8f} LTC",
                            "Транзакций": int(data.get("n_tx", 0)),
                        },
                        url=f"https://live.blockcypher.com/ltc/address/{address}/",
                    )
                )
            elif coin == "TRX":
                r = await client.get(f"https://apilist.tronscanapi.com/api/account?address={address}")
                r.raise_for_status()
                data = r.json()
                balance = int(data.get("balance", 0)) / 1e6
                records.append(
                    _record(
                        "Баланс TRX",
                        "Tronscan",
                        data={
                            "Адрес": address,
                            "Баланс": f"{balance:.6f} TRX",
                            "Транзакций": int(data.get("transactions", 0)),
                            "Создан": data.get("date_created", ""),
                        },
                        url=f"https://tronscan.org/#/address/{address}",
                    )
                )
        except Exception as exc:  # network failures are normal for public nodes
            warnings.append(f"{coin}: источник не ответил ({type(exc).__name__}).")

    explorer = {
        "BTC": f"https://mempool.space/address/{address}",
        "ETH": f"https://etherscan.io/address/{address}",
        "LTC": f"https://live.blockcypher.com/ltc/address/{address}/",
        "TRX": f"https://tronscan.org/#/address/{address}",
    }[coin]
    records.append(
        _record(
            f"Проверить {coin} в explorer",
            "Blockchain explorer",
            url=explorer,
            status="manual",
            verified=False,
            description="Публичный обозреватель блокчейна для ручной проверки.",
        )
    )
    return _result("crypto", query, records, warnings)


# --------------------------------------------------------------------- github
async def github_lookup(username: str) -> dict:
    username = username.strip().lstrip("@")
    headers = dict(UA)
    token = os.getenv("GITHUB_TOKEN") or os.getenv("DOSSIER_GITHUB_TOKEN")
    if token:
        headers["Authorization"] = f"Bearer {token}"
    async with httpx.AsyncClient(timeout=TIMEOUT, headers=headers, follow_redirects=True) as client:
        r = await client.get(f"https://api.github.com/users/{username}")
        if r.status_code == 404:
            return _result("github", username, [], ["Профиль GitHub не найден."])
        if r.status_code in (403, 429):
            return _result(
                "github",
                username,
                [],
                ["GitHub временно ограничил запросы. Попробуйте позже или задайте GITHUB_TOKEN."],
            )
        r.raise_for_status()
        user = r.json()
        records = [
            _record(
                "Профиль GitHub",
                "GitHub API",
                data={
                    "Логин": user.get("login"),
                    "Имя": user.get("name") or "—",
                    "Био": user.get("bio") or "—",
                    "Компания": user.get("company") or "—",
                    "Локация": user.get("location") or "—",
                    "Публичных репозиториев": user.get("public_repos"),
                    "Подписчиков": user.get("followers"),
                    "Создан": user.get("created_at", "")[:10],
                },
                url=user.get("html_url"),
            )
        ]
        repos = await client.get(
            f"https://api.github.com/users/{username}/repos?per_page=6&sort=updated"
        )
        if repos.status_code == 200:
            for repo in repos.json()[:6]:
                records.append(
                    _record(
                        repo.get("name", "Репозиторий"),
                        "GitHub · репозиторий",
                        data={
                            "Язык": repo.get("language") or "—",
                            "Звёзд": repo.get("stargazers_count", 0),
                            "Обновлён": (repo.get("updated_at") or "")[:10],
                            "Описание": (repo.get("description") or "—")[:180],
                        },
                        url=repo.get("html_url"),
                    )
                )
    return _result("github", username, records)


# -------------------------------------------------------------------- wayback
async def wayback_lookup(target: str) -> dict:
    target = target.strip().removeprefix("https://").removeprefix("http://").strip("/")
    url = (
        "https://web.archive.org/cdx/search/cdx?"
        f"url={quote_plus(target)}&output=json&limit=15&collapse=urlkey"
        "&fl=timestamp,original,statuscode,mimetype"
    )
    async with httpx.AsyncClient(timeout=TIMEOUT, headers=UA, follow_redirects=True) as client:
        r = await client.get(url)
        if r.status_code == 429:
            return _result(
                "wayback",
                target,
                [],
                ["Wayback Machine временно ограничил запросы. Попробуйте позже."],
            )
        r.raise_for_status()
        try:
            rows = r.json()
        except ValueError:
            return _result("wayback", target, [], ["Wayback Machine вернул неожиданный ответ."])
    if not isinstance(rows, list):
        return _result("wayback", target, [], ["Wayback Machine вернул неожиданный ответ."])
    records: list[dict] = []
    for row in rows[1:]:
        if len(row) < 4:
            continue
        ts, original, status, mime = row[:4]
        stamp = f"{ts[:4]}-{ts[4:6]}-{ts[6:8]}"
        records.append(
            _record(
                f"Снимок {stamp}",
                "Wayback Machine",
                data={"URL": original, "HTTP": status, "Тип": mime},
                url=f"https://web.archive.org/web/{ts}/{original}",
            )
        )
    return _result("wayback", target, records, [] if records else ["Снимков не найдено."])


# ---------------------------------------------------------------------- dorks
def dork_lookup(query: str) -> dict:
    q = query.strip()
    quoted = f'"{q}"'
    links = {
        "Google": f"https://www.google.com/search?q={quote_plus(quoted)}",
        "Яндекс": f"https://yandex.ru/search/?text={quote_plus(quoted)}",
        "Bing": f"https://www.bing.com/search?q={quote_plus(quoted)}",
        "DuckDuckGo": f"https://duckduckgo.com/?q={quote_plus(quoted)}",
        "Google · документы": f"https://www.google.com/search?q={quote_plus(quoted + ' (filetype:pdf OR filetype:doc OR filetype:docx)')}",
        "Google · соцсети": f"https://www.google.com/search?q={quote_plus(quoted + ' (site:vk.com OR site:ok.ru OR site:t.me OR site:instagram.com)')}",
        "Google · без соцсетей": f"https://www.google.com/search?q={quote_plus(quoted + ' -site:vk.com -site:ok.ru -site:instagram.com')}",
    }
    records = [
        _record(name, "Google Dork", url=url, status="manual", verified=False)
        for name, url in links.items()
    ]
    return _result("google_dork", q, records)


# --------------------------------------------------------------------- social
_SOCIAL = [
    ("ВКонтакте", "https://vk.com/{u}"),
    ("Одноклассники", "https://ok.ru/{u}"),
    ("Telegram", "https://t.me/{u}"),
    ("Instagram", "https://instagram.com/{u}"),
    ("Facebook", "https://facebook.com/{u}"),
    ("TikTok", "https://tiktok.com/@{u}"),
    ("X / Twitter", "https://x.com/{u}"),
    ("LinkedIn", "https://linkedin.com/in/{u}"),
    ("YouTube", "https://youtube.com/@{u}"),
    ("GitHub", "https://github.com/{u}"),
    ("Reddit", "https://reddit.com/user/{u}"),
    ("Pinterest", "https://pinterest.com/{u}"),
    ("Twitch", "https://twitch.tv/{u}"),
    ("Steam", "https://steamcommunity.com/id/{u}"),
]


def social_links(username: str) -> dict:
    u = username.strip().lstrip("@")
    records = [
        _record(name, "Публичный профиль", url=template.format(u=u), status="manual", verified=False)
        for name, template in _SOCIAL
    ]
    return _result("social", u, records, ["Ссылки открываются вручную: часть площадок ограничивает автоматические проверки."])


# --------------------------------------------------------------- manual cards
_MANUAL = {
    "leak": [
        ("Have I Been Pwned", "https://haveibeenpwned.com/", "Проверка публичных уведомлений об утечках."),
        ("LeakCheck", "https://leakcheck.io/", "Публичный поиск по известным утечкам."),
        ("DeHashed", "https://dehashed.com/", "Коммерческий поиск по утечкам."),
    ],
    "email_leak": [
        ("Have I Been Pwned", "https://haveibeenpwned.com/", "Проверка email в публичных утечках."),
        ("XposedOrNot", "https://xposedornot.com/", "Публичная проверка домена/email."),
    ],
    "face": [
        ("Yandex Images", "https://yandex.ru/images/", "Поиск по изображению."),
        ("Google Lens", "https://lens.google.com/", "Визуальный поиск."),
        ("PimEyes", "https://pimeyes.com/", "Поиск лиц по открытым изображениям (платно)."),
    ],
    "photo_search": [
        ("Google Lens", "https://lens.google.com/", "Визуальный поиск по фото."),
        ("Yandex Images", "https://yandex.ru/images/", "Поиск похожих изображений."),
        ("TinEye", "https://tineye.com/", "Обратный поиск изображений."),
    ],
    "document": [
        ("Рособрнадзор", "https://obrnadzor.gov.ru/", "Реестр документов об образовании."),
        ("Google · PDF", "https://www.google.com/search?q=filetype%3Apdf", "Поиск открытых PDF-документов."),
    ],
    "spokeo": [
        ("Spokeo", "https://www.spokeo.com/", "Публичные записи США."),
        ("TruePeopleSearch", "https://www.truepeoplesearch.com/", "Публичные записи США."),
    ],
    "pro_osint": [
        ("OCCRP Aleph", "https://aleph.occrp.org/", "Открытые документы и корпоративные записи."),
        ("OpenCorporates", "https://opencorporates.com/", "Реестры компаний мира."),
        ("ICIJ Offshore Leaks", "https://offshoreleaks.icij.org/", "Открытые офшорные данные."),
    ],
    "darknet": [
        ("Ahmia", "https://ahmia.fi/", "Поиск по публичному индексу Tor."),
        ("Tor Project", "https://www.torproject.org/", "Официальный клиент Tor."),
    ],
    "holehe": [
        ("Holehe", "https://github.com/megadose/holehe", "Проверка регистрации email на публичных сайтах."),
    ],
    "spiderfoot": [
        ("SpiderFoot", "https://github.com/smicallef/spiderfoot", "Платформа OSINT-автоматизации."),
    ],
    "automation": [
        ("n8n", "https://n8n.io/", "Автоматизация сценариев OSINT."),
        ("SpiderFoot", "https://github.com/smicallef/spiderfoot", "Автоматизированная разведка."),
    ],
    "urlscan": [
        ("urlscan.io", "https://urlscan.io/", "Публичные отчёты о сайтах."),
        ("VirusTotal", "https://www.virustotal.com/", "Проверка URL и доменов."),
    ],
    "scanning": [
        ("Shodan", "https://www.shodan.io/", "Публичный поиск по хостам."),
        ("Censys", "https://search.censys.io/", "Публичный поиск по инфраструктуре."),
        ("InternetDB", "https://internetdb.shodan.io/", "Открытые порты и уязвимости по IP."),
    ],
}


def manual_lookup(kind: str, query: str) -> dict:
    items = _MANUAL.get(kind, [])
    records = [
        _record(name, "Ручная проверка", url=url, status="manual", verified=False, description=note)
        for name, url, note in items
    ]
    return _result(
        kind,
        query,
        records,
        ["Этот модуль работает как набор проверенных ссылок: автоматический сбор ограничен правилами площадок."],
    )
