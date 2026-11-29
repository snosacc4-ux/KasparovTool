import os
from dataclasses import dataclass
from dotenv import load_dotenv

load_dotenv()


def _env_bool(name: str, default: bool = False) -> bool:
    raw = os.getenv(name)
    if raw is None:
        return default
    return raw.strip().lower() in {"1", "true", "yes", "on"}


@dataclass(frozen=True)
class Config:
    bot_token: str
    channel_id: str
    channel_url: str
    admin_ids: set[int]
    payment_contact: str
    payment_url: str
    support_url: str
    price_per_query: int
    database_path: str
    php_bin: str
    dossier_dir: str
    require_channel: bool
    brand_name: str
    brand_tagline: str


def load_config() -> Config:
    token = os.getenv("BOT_TOKEN", "").strip()
    if not token or token == "PASTE_BOT_TOKEN_HERE":
        raise RuntimeError("Set BOT_TOKEN in environment variables")

    raw_admins = os.getenv("ADMIN_IDS", "8081759880")
    admins = {int(x.strip()) for x in raw_admins.split(",") if x.strip().isdigit()}

    channel_id = os.getenv("CHANNEL_ID", "@KasparovTool").strip()
    channel_url = os.getenv("CHANNEL_URL", "https://t.me/KasparovTool").strip()
    if not channel_id or not channel_url:
        raise RuntimeError("Set CHANNEL_ID and CHANNEL_URL")

    contact = os.getenv("PAYMENT_CONTACT", "kasparovtoolsup").strip().lstrip("@")
    payment_url = os.getenv("PAYMENT_URL", f"https://t.me/{contact}").strip()

    return Config(
        bot_token=token,
        channel_id=channel_id,
        channel_url=channel_url,
        admin_ids=admins,
        payment_contact=contact,
        payment_url=payment_url,
        support_url=os.getenv("SUPPORT_URL", payment_url).strip(),
        price_per_query=max(1, int(os.getenv("PRICE_PER_QUERY", "4"))),
        database_path=os.getenv("DATABASE_PATH", "/data/kasparov_bot.sqlite3"),
        php_bin=os.getenv("PHP_BIN", "").strip(),
        dossier_dir=os.getenv("DOSSIER_DIR", "/data/dossiers").strip(),
        require_channel=_env_bool("REQUIRE_CHANNEL", True),
        brand_name=os.getenv("BRAND_NAME", "KASPAROV TOOL").strip(),
        brand_tagline=os.getenv("BRAND_TAGLINE", "OSINT · открытые источники").strip(),
    )
