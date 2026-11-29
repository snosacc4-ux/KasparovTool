import aiosqlite
from datetime import datetime, timedelta, timezone
from pathlib import Path

from .plans import Plan


def _now() -> datetime:
    return datetime.now(timezone.utc)


def _iso(value: datetime | None = None) -> str:
    return (value or _now()).isoformat()


class Database:
    def __init__(self, path: str):
        self.path = path

    async def init(self):
        Path(self.path).parent.mkdir(parents=True, exist_ok=True)
        async with aiosqlite.connect(self.path) as db:
            await db.executescript(
                """
                CREATE TABLE IF NOT EXISTS users (
                    user_id INTEGER PRIMARY KEY,
                    username TEXT,
                    first_name TEXT,
                    credits INTEGER NOT NULL DEFAULT 0,
                    created_at TEXT NOT NULL,
                    last_seen TEXT,
                    is_blocked INTEGER NOT NULL DEFAULT 0
                );
                CREATE TABLE IF NOT EXISTS ledger (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    user_id INTEGER NOT NULL,
                    delta INTEGER NOT NULL,
                    reason TEXT NOT NULL,
                    admin_id INTEGER,
                    created_at TEXT NOT NULL
                );
                CREATE TABLE IF NOT EXISTS topup_requests (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    user_id INTEGER NOT NULL,
                    amount INTEGER NOT NULL,
                    status TEXT NOT NULL DEFAULT 'pending',
                    created_at TEXT NOT NULL
                );
                CREATE TABLE IF NOT EXISTS subscriptions (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    user_id INTEGER NOT NULL,
                    plan TEXT NOT NULL,
                    queries_total INTEGER NOT NULL DEFAULT 0,
                    queries_used INTEGER NOT NULL DEFAULT 0,
                    expires_at TEXT,
                    created_at TEXT NOT NULL,
                    created_by INTEGER,
                    is_active INTEGER NOT NULL DEFAULT 1,
                    note TEXT
                );
                """
            )

            # Lightweight migrations for databases created by the first bot version.
            migrations = {
                "users": [
                    ("username", "TEXT"),
                    ("first_name", "TEXT"),
                    ("created_at", "TEXT"),
                    ("last_seen", "TEXT"),
                    ("is_blocked", "INTEGER NOT NULL DEFAULT 0"),
                    ("credits", "INTEGER NOT NULL DEFAULT 0"),
                ],
                "ledger": [
                    ("delta", "INTEGER NOT NULL DEFAULT 0"),
                    ("reason", "TEXT"),
                    ("admin_id", "INTEGER"),
                    ("created_at", "TEXT"),
                ],
                "topup_requests": [
                    ("status", "TEXT NOT NULL DEFAULT 'pending'"),
                    ("created_at", "TEXT"),
                ],
                "subscriptions": [
                    ("queries_total", "INTEGER NOT NULL DEFAULT 0"),
                    ("queries_used", "INTEGER NOT NULL DEFAULT 0"),
                    ("expires_at", "TEXT"),
                    ("created_at", "TEXT"),
                    ("created_by", "INTEGER"),
                    ("is_active", "INTEGER NOT NULL DEFAULT 1"),
                    ("note", "TEXT"),
                ],
            }
            for table, columns in migrations.items():
                cur = await db.execute(f"PRAGMA table_info({table})")
                existing = {row[1] for row in await cur.fetchall()}
                for column, ddl in columns:
                    if column not in existing:
                        await db.execute(f"ALTER TABLE {table} ADD COLUMN {column} {ddl}")
                        existing.add(column)

            # Copy pending requests from the legacy table used by the first version.
            cur = await db.execute(
                "SELECT name FROM sqlite_master WHERE type='table' AND name='topups'"
            )
            if await cur.fetchone():
                cur = await db.execute("SELECT COUNT(*) FROM topup_requests")
                empty = (await cur.fetchone())[0] == 0
                if empty:
                    cur = await db.execute("PRAGMA table_info(topups)")
                    legacy_cols = {row[1] for row in await cur.fetchall()}
                    if {"user_id", "amount"} <= legacy_cols:
                        status_expr = "COALESCE(status,'pending')" if "status" in legacy_cols else "'pending'"
                        created_expr = "COALESCE(created_at, ?)" if "created_at" in legacy_cols else "?"
                        await db.execute(
                            f"""INSERT INTO topup_requests(user_id, amount, status, created_at)
                                SELECT user_id, amount, {status_expr}, {created_expr} FROM topups""",
                            (_iso(),),
                        )

            await db.executescript(
                """
                CREATE INDEX IF NOT EXISTS idx_ledger_user ON ledger(user_id);
                CREATE INDEX IF NOT EXISTS idx_subs_user ON subscriptions(user_id, is_active);
                CREATE INDEX IF NOT EXISTS idx_topups_status ON topup_requests(status);
                """
            )
            await db.commit()

    # ------------------------------------------------------------------ users
    async def touch_user(self, user):
        now = _iso()
        async with aiosqlite.connect(self.path) as db:
            await db.execute(
                """INSERT INTO users(user_id, username, first_name, created_at, last_seen)
                   VALUES(?,?,?,?,?) ON CONFLICT(user_id) DO UPDATE SET
                   username=excluded.username,
                   first_name=excluded.first_name,
                   last_seen=excluded.last_seen""",
                (user.id, user.username or "", user.first_name or "", now, now),
            )
            await db.commit()

    async def get_user(self, user_id: int):
        async with aiosqlite.connect(self.path) as db:
            db.row_factory = aiosqlite.Row
            cur = await db.execute("SELECT * FROM users WHERE user_id=?", (user_id,))
            return await cur.fetchone()

    async def users_page(self, limit: int = 20, offset: int = 0):
        async with aiosqlite.connect(self.path) as db:
            db.row_factory = aiosqlite.Row
            cur = await db.execute(
                """SELECT user_id, username, first_name, credits, is_blocked, last_seen
                   FROM users ORDER BY COALESCE(last_seen, created_at) DESC LIMIT ? OFFSET ?""",
                (limit, offset),
            )
            return await cur.fetchall()

    async def all_user_ids(self, include_blocked: bool = False):
        sql = "SELECT user_id FROM users"
        if not include_blocked:
            sql += " WHERE is_blocked=0"
        async with aiosqlite.connect(self.path) as db:
            cur = await db.execute(sql)
            return [int(row[0]) for row in await cur.fetchall()]

    async def block_user(self, user_id: int, blocked: bool = True):
        async with aiosqlite.connect(self.path) as db:
            await db.execute("UPDATE users SET is_blocked=? WHERE user_id=?", (1 if blocked else 0, user_id))
            await db.commit()

    # ---------------------------------------------------------------- credits
    async def change_credits(self, user_id: int, delta: int, reason: str, admin_id: int | None = None):
        now = _iso()
        async with aiosqlite.connect(self.path) as db:
            await db.execute("BEGIN IMMEDIATE")
            cur = await db.execute("SELECT credits FROM users WHERE user_id=?", (user_id,))
            row = await cur.fetchone()
            if row is None:
                await db.rollback()
                return False, 0
            new_balance = int(row[0]) + delta
            if new_balance < 0:
                await db.rollback()
                return False, int(row[0])
            await db.execute("UPDATE users SET credits=? WHERE user_id=?", (new_balance, user_id))
            await db.execute(
                "INSERT INTO ledger(user_id,delta,reason,admin_id,created_at) VALUES(?,?,?,?,?)",
                (user_id, delta, reason, admin_id, now),
            )
            await db.commit()
            return True, new_balance

    async def spend_one(self, user_id: int, reason: str):
        return await self.change_credits(user_id, -1, reason)

    # ---------------------------------------------------------- subscriptions
    async def grant_subscription(self, user_id: int, plan: Plan, created_by: int | None = None):
        now = _now()
        expires = _iso(now + timedelta(days=plan.days)) if plan.days > 0 else None
        async with aiosqlite.connect(self.path) as db:
            await db.execute("UPDATE subscriptions SET is_active=0 WHERE user_id=?", (user_id,))
            cur = await db.execute(
                """INSERT INTO subscriptions
                   (user_id, plan, queries_total, queries_used, expires_at, created_at, created_by, is_active, note)
                   VALUES(?,?,?,?,?,?,?,?,?)""",
                (
                    user_id,
                    plan.key,
                    plan.queries,
                    0,
                    expires,
                    _iso(now),
                    created_by,
                    1,
                    plan.description,
                ),
            )
            await db.commit()
            return cur.lastrowid

    async def active_subscription(self, user_id: int):
        now = _iso()
        async with aiosqlite.connect(self.path) as db:
            db.row_factory = aiosqlite.Row
            cur = await db.execute(
                """SELECT * FROM subscriptions
                   WHERE user_id=? AND is_active=1
                   ORDER BY id DESC LIMIT 1""",
                (user_id,),
            )
            row = await cur.fetchone()
            if row is None:
                return None
            expired = row["expires_at"] is not None and row["expires_at"] <= now
            exhausted = row["queries_total"] > 0 and row["queries_used"] >= row["queries_total"]
            if expired or exhausted:
                await db.execute("UPDATE subscriptions SET is_active=0 WHERE id=?", (row["id"],))
                await db.commit()
                return None
            return row

    async def revoke_subscription(self, user_id: int):
        async with aiosqlite.connect(self.path) as db:
            cur = await db.execute(
                "UPDATE subscriptions SET is_active=0 WHERE user_id=? AND is_active=1", (user_id,)
            )
            await db.commit()
            return cur.rowcount

    async def consume_access(self, user_id: int, reason: str):
        """Spend one subscription query or one credit. Returns (ok, snapshot)."""
        sub = await self.active_subscription(user_id)
        if sub is not None:
            async with aiosqlite.connect(self.path) as db:
                cur = await db.execute(
                    """UPDATE subscriptions SET queries_used=queries_used+1
                       WHERE id=? AND (queries_total=0 OR queries_used < queries_total)""",
                    (sub["id"],),
                )
                await db.commit()
                if cur.rowcount == 0:
                    return False, await self.access_snapshot(user_id)
            return True, await self.access_snapshot(user_id)

        ok, balance = await self.change_credits(user_id, -1, reason)
        snapshot = await self.access_snapshot(user_id)
        return ok, snapshot

    async def refund_one(self, user_id: int, reason: str = "refund: search error"):
        """Undo one consumed unit after an engine failure."""
        sub = await self.active_subscription(user_id)
        if sub is not None and int(sub["queries_used"]) > 0:
            async with aiosqlite.connect(self.path) as db:
                await db.execute(
                    "UPDATE subscriptions SET queries_used=queries_used-1 WHERE id=?",
                    (sub["id"],),
                )
                await db.commit()
            return
        await self.change_credits(user_id, 1, reason)

    async def access_snapshot(self, user_id: int) -> dict:
        sub = await self.active_subscription(user_id)
        user = await self.get_user(user_id)
        credits = int(user["credits"]) if user else 0
        result = {"credits": credits, "subscription": None, "has_access": credits > 0}
        if sub is not None:
            total = int(sub["queries_total"])
            used = int(sub["queries_used"])
            left = None if total == 0 else max(0, total - used)
            result.update(
                {
                    "subscription": {
                        "plan": sub["plan"],
                        "expires_at": sub["expires_at"],
                        "total": total,
                        "used": used,
                        "left": left,
                        "unlimited": total == 0,
                    },
                    "has_access": True,
                }
            )
        return result

    # ------------------------------------------------------------ top-up flow
    async def create_topup(self, user_id: int, amount: int):
        async with aiosqlite.connect(self.path) as db:
            cur = await db.execute(
                "INSERT INTO topup_requests(user_id,amount,created_at) VALUES(?,?,?)",
                (user_id, amount, _iso()),
            )
            await db.commit()
            return cur.lastrowid

    async def pending_topups(self):
        async with aiosqlite.connect(self.path) as db:
            db.row_factory = aiosqlite.Row
            cur = await db.execute("SELECT * FROM topup_requests WHERE status='pending' ORDER BY id")
            return await cur.fetchall()

    async def get_topup(self, request_id: int):
        async with aiosqlite.connect(self.path) as db:
            db.row_factory = aiosqlite.Row
            cur = await db.execute("SELECT * FROM topup_requests WHERE id=?", (request_id,))
            return await cur.fetchone()

    async def close_topup(self, request_id: int, status: str):
        async with aiosqlite.connect(self.path) as db:
            await db.execute(
                "UPDATE topup_requests SET status=? WHERE id=? AND status='pending'",
                (status, request_id),
            )
            await db.commit()

    # ------------------------------------------------------------------ stats
    async def stats(self):
        now = _iso()
        async with aiosqlite.connect(self.path) as db:
            cur = await db.execute(
                """SELECT COUNT(*), COALESCE(SUM(credits),0) FROM users"""
            )
            users, credits = await cur.fetchone()
            cur = await db.execute(
                """SELECT COUNT(*) FROM subscriptions
                   WHERE is_active=1 AND (expires_at IS NULL OR expires_at > ?)
                   AND (queries_total=0 OR queries_used < queries_total)""",
                (now,),
            )
            subs = (await cur.fetchone())[0]
            cur = await db.execute("SELECT COUNT(*) FROM topup_requests WHERE status='pending'")
            pending = (await cur.fetchone())[0]
            cur = await db.execute("SELECT COUNT(*) FROM users WHERE is_blocked=1")
            blocked = (await cur.fetchone())[0]
        return {
            "users": int(users),
            "credits": int(credits),
            "active_subs": int(subs),
            "pending": int(pending),
            "blocked": int(blocked),
        }
