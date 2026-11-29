from dataclasses import dataclass


@dataclass(frozen=True)
class Module:
    key: str
    label: str
    emoji: str
    category: str
    prompt: str
    example: str
    handler: str = "php"          # php | extra | dossier
    php_type: str = ""
    dossier_kind: str = ""
    extra: str = ""
    note: str = ""


CATEGORIES: dict[str, tuple[str, str]] = {
    "people": ("👤 Люди", "Телефон, email, ники, ФИО и соцсети"),
    "network": ("🌐 Сеть", "Домены, IP, DNS и архивы"),
    "transport": ("🚗 Транспорт", "VIN, авто и номера"),
    "business": ("🏢 Бизнес", "ИНН, компании и реестры"),
    "crypto": ("🪙 Крипто", "Балансы и транзакции"),
    "osint": ("🕵️ OSINT", "Досье, дорки и ручные источники"),
}

MODULES: dict[str, Module] = {}


def _add(module: Module) -> None:
    MODULES[module.key] = module


# ------------------------------------------------------------------- people
_add(Module("auto", "Универсальный поиск", "⚡", "people",
            "Отправь телефон, email, домен, VIN, ИНН или ник — определю тип автоматически.",
            "+7 903 123-45-67 / example.com / torvalds",
            handler="auto"))
_add(Module("phone", "Телефон", "📱", "people",
            "Отправь номер телефона в международном формате.", "+7 903 123-45-67",
            php_type="phone"))
_add(Module("email", "Email", "✉️", "people",
            "Отправь email-адрес. Проверю MX, SPF, DMARC и публичные следы.", "user@example.com",
            php_type="email"))
_add(Module("username", "Username", "🔎", "people",
            "Отправь ник без @. Проверю публичные профили на десятках площадок.", "torvalds",
            php_type="username"))
_add(Module("fio", "ФИО", "👤", "people",
            "Отправь имя и фамилию. Соберу ссылки на открытые реестры и поисковики.", "Иван Иванов",
            php_type="fio"))
_add(Module("social", "Соцсети", "🌐", "people",
            "Отправь ник. Сформирую прямые ссылки на публичные профили.", "durov",
            handler="extra", extra="social"))
_add(Module("github", "GitHub", "🐙", "people",
            "Отправь GitHub-логин. Покажу профиль и последние репозитории.", "torvalds",
            handler="extra", extra="github"))

# ------------------------------------------------------------------ network
_add(Module("ip_domain", "Домен / IP", "🌍", "network",
            "Отправь домен или IP. Проверю DNS, HTTP, RDAP и публичные следы.", "example.com",
            php_type="ip_domain"))
_add(Module("dns", "DNS", "🧩", "network",
            "Отправь домен. Покажу A, AAAA, MX, NS, TXT, CNAME, SOA и CAA.", "example.com",
            php_type="dns"))
_add(Module("domain_intel", "Домен Intel", "🛰", "network",
            "Отправь домен. Расширенная проверка инфраструктуры и сертификатов.", "example.com",
            php_type="domain_intel"))
_add(Module("wayback", "Wayback", "🕰", "network",
            "Отправь домен или URL. Найду архивные снимки.", "example.com",
            handler="extra", extra="wayback"))
_add(Module("urlscan", "URLScan", "🔬", "network",
            "Отправь URL. Дам ссылки на публичные отчёты о сайте.", "https://example.com",
            handler="extra", extra="urlscan"))
_add(Module("scanning", "Сканирование", "📡", "network",
            "Отправь домен или IP. Открою публичные источники по инфраструктуре.", "example.com",
            handler="extra", extra="scanning"))

# ---------------------------------------------------------------- transport
_add(Module("vin", "VIN", "🚗", "transport",
            "Отправь 17-символьный VIN. Расшифрую спецификации и отзывы NHTSA.", "1HGCM82633A004352",
            php_type="vin"))
_add(Module("vehicle", "Автомобиль", "🚙", "transport",
            "Отправь модель/год или регистрационный формат.", "Toyota Camry 2020",
            php_type="vehicle"))
_add(Module("license_plate", "Автономер", "🔖", "transport",
            "Отправь номер. Проверю формат и публичные источники.", "А123ВС77",
            php_type="license_plate"))

# ----------------------------------------------------------------- business
_add(Module("inn", "ИНН", "🏢", "business",
            "Отправь ИНН (10 или 12 цифр). Соберу ссылки на официальные реестры.", "7707083893",
            php_type="inn"))
_add(Module("company", "Компания", "🏛", "business",
            "Отправь название компании или ИНН.", "ПАО Сбербанк",
            php_type="company"))
_add(Module("inn_registry", "Реестр ИНН", "📚", "business",
            "Отправь ИНН. Проверю публичные реестры и судебные источники.", "7707083893",
            php_type="inn_registry"))

# ------------------------------------------------------------------- crypto
_add(Module("crypto", "Крипто", "🪙", "crypto",
            "Отправь BTC, ETH, LTC или TRX адрес. Покажу баланс и активность.", "bc1q... / 0x...",
            handler="extra", extra="crypto"))

# -------------------------------------------------------------------- osint
_add(Module("dossier", "OSINT-досье", "🗂", "osint",
            "Отправь username. Соберу полное досье с PDF-отчётом.", "torvalds",
            handler="dossier", dossier_kind="username"))
_add(Module("dossier_domain", "Досье домена", "🌐", "osint",
            "Отправь домен. Соберу техническое досье с PDF-отчётом.", "example.com",
            handler="dossier", dossier_kind="domain"))
_add(Module("dossier_hunter", "Досье Hunter", "🎯", "osint",
            "Отправь домен. Досье по домену через Hunter (нужен HUNTER_API_KEY).", "example.com",
            handler="dossier", dossier_kind="hunter"))
_add(Module("google_dork", "Google Dork", "🔍", "osint",
            "Отправь запрос. Сформирую готовые дорк-ссылки.", "Иван Иванов",
            handler="extra", extra="google_dork"))
_add(Module("leak", "Утечки", "🕳", "osint",
            "Отправь email или телефон. Дам ссылки на публичные проверки утечек.", "user@example.com",
            handler="extra", extra="leak"))
_add(Module("email_leak", "Утечки email", "📧", "osint",
            "Отправь email. Дам ссылки на публичные проверки утечек.", "user@example.com",
            handler="extra", extra="email_leak"))
_add(Module("face", "Поиск по лицу", "🙂", "osint",
            "Отправь ссылку на изображение. Дам сервисы визуального поиска.", "https://.../photo.jpg",
            handler="extra", extra="face"))
_add(Module("photo_search", "Поиск по фото", "🖼", "osint",
            "Отправь ссылку на фото. Дам сервисы обратного поиска.", "https://.../photo.jpg",
            handler="extra", extra="photo_search"))
_add(Module("document", "Документы", "📄", "osint",
            "Отправь ФИО или номер документа. Дам официальные реестры.", "Иван Иванов",
            handler="extra", extra="document"))
_add(Module("spokeo", "Spokeo", "🇺🇸", "osint",
            "Отправь имя/email. Дам публичные американские источники.", "John Smith",
            handler="extra", extra="spokeo"))
_add(Module("pro_osint", "Pro OSINT", "🧠", "osint",
            "Отправь запрос. Дам профессиональные открытые источники.", "company name",
            handler="extra", extra="pro_osint"))
_add(Module("darknet", "Даркнет", "🌑", "osint",
            "Отправь запрос. Дам публичные точки входа Tor.", "query",
            handler="extra", extra="darknet"))
_add(Module("holehe", "Holehe", "📨", "osint",
            "Отправь email. Дам ссылку на публичный инструмент проверки регистраций.", "user@example.com",
            handler="extra", extra="holehe"))
_add(Module("spiderfoot", "SpiderFoot", "🕸", "osint",
            "Отправь запрос. Дам ссылку на платформу OSINT-автоматизации.", "query",
            handler="extra", extra="spiderfoot"))
_add(Module("automation", "Автоматизация", "⚙️", "osint",
            "Отправь запрос. Дам ссылки на инструменты автоматизации.", "query",
            handler="extra", extra="automation"))


def modules_for(category: str) -> list[Module]:
    return [m for m in MODULES.values() if m.category == category]
