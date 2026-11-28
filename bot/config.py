import os
from dataclasses import dataclass
from dotenv import load_dotenv

load_dotenv()

@dataclass(frozen=True)
class Config:
    bot_token: str
    channel_id: str
    channel_url: str
    admin_ids: set[int]
    payment_details: str
    price_per_query: int
    database_path: str


def load_config() -> Config:
    token = os.getenv("BOT_TOKEN", "").strip()
    if not token or token == "PASTE_BOT_TOKEN_HERE":
        raise RuntimeError("Set BOT_TOKEN in Amvera environment variables")
    raw_admins = os.getenv("ADMIN_IDS", "8081759880")
    admins = {int(x.strip()) for x in raw_admins.split(",") if x.strip().isdigit()}
    channel_id = os.getenv("CHANNEL_ID", "@KasparovTool").strip()
    channel_url = os.getenv("CHANNEL_URL", "https://t.me/KasparovTool").strip()
    if not channel_id or not channel_url:
        raise RuntimeError("Set CHANNEL_ID and CHANNEL_URL")
    return Config(
        bot_token=token,
        channel_id=channel_id,
        channel_url=channel_url,
        admin_ids=admins,
        payment_details=os.getenv("PAYMENT_DETAILS", "Свяжитесь с администратором для оплаты."),
        price_per_query=max(1, int(os.getenv("PRICE_PER_QUERY", "4"))),
        database_path=os.getenv("DATABASE_PATH", "/data/kasparov_bot.sqlite3"),
    )
