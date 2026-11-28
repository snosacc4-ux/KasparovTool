import aiosqlite
from datetime import datetime, timezone
from pathlib import Path

class Database:
    def __init__(self, path: str):
        self.path = path

    async def init(self):
        Path(self.path).parent.mkdir(parents=True, exist_ok=True)
        async with aiosqlite.connect(self.path) as db:
            await db.executescript('''
            CREATE TABLE IF NOT EXISTS users (
                user_id INTEGER PRIMARY KEY,
                username TEXT,
                first_name TEXT,
                credits INTEGER NOT NULL DEFAULT 0,
                created_at TEXT NOT NULL,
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
            CREATE INDEX IF NOT EXISTS idx_ledger_user ON ledger(user_id);
            ''')
            await db.commit()

    async def touch_user(self, user):
        now = datetime.now(timezone.utc).isoformat()
        async with aiosqlite.connect(self.path) as db:
            await db.execute('''INSERT INTO users(user_id, username, first_name, created_at)
                VALUES(?,?,?,?) ON CONFLICT(user_id) DO UPDATE SET
                username=excluded.username, first_name=excluded.first_name''',
                (user.id, user.username or '', user.first_name or '', now))
            await db.commit()

    async def get_user(self, user_id: int):
        async with aiosqlite.connect(self.path) as db:
            db.row_factory = aiosqlite.Row
            cur = await db.execute('SELECT * FROM users WHERE user_id=?', (user_id,))
            return await cur.fetchone()

    async def change_credits(self, user_id: int, delta: int, reason: str, admin_id: int | None = None):
        now = datetime.now(timezone.utc).isoformat()
        async with aiosqlite.connect(self.path) as db:
            await db.execute('BEGIN IMMEDIATE')
            cur = await db.execute('SELECT credits FROM users WHERE user_id=?', (user_id,))
            row = await cur.fetchone()
            if row is None:
                await db.rollback()
                return False, 0
            new_balance = int(row[0]) + delta
            if new_balance < 0:
                await db.rollback()
                return False, int(row[0])
            await db.execute('UPDATE users SET credits=? WHERE user_id=?', (new_balance, user_id))
            await db.execute('INSERT INTO ledger(user_id,delta,reason,admin_id,created_at) VALUES(?,?,?,?,?)',
                             (user_id, delta, reason, admin_id, now))
            await db.commit()
            return True, new_balance

    async def spend_one(self, user_id: int, reason: str):
        return await self.change_credits(user_id, -1, reason)

    async def create_topup(self, user_id: int, amount: int):
        now = datetime.now(timezone.utc).isoformat()
        async with aiosqlite.connect(self.path) as db:
            cur = await db.execute('INSERT INTO topup_requests(user_id,amount,created_at) VALUES(?,?,?)', (user_id, amount, now))
            await db.commit()
            return cur.lastrowid

    async def pending_topups(self):
        async with aiosqlite.connect(self.path) as db:
            db.row_factory = aiosqlite.Row
            cur = await db.execute("SELECT * FROM topup_requests WHERE status='pending' ORDER BY id")
            return await cur.fetchall()

    async def close_topup(self, request_id: int, status: str):
        async with aiosqlite.connect(self.path) as db:
            await db.execute('UPDATE topup_requests SET status=? WHERE id=? AND status=\'pending\'', (status, request_id))
            await db.commit()

    async def stats(self):
        async with aiosqlite.connect(self.path) as db:
            cur = await db.execute('SELECT COUNT(*), COALESCE(SUM(credits),0) FROM users')
            return await cur.fetchone()

    async def users_page(self, limit=30):
        async with aiosqlite.connect(self.path) as db:
            db.row_factory = aiosqlite.Row
            cur = await db.execute('SELECT user_id,username,first_name,credits FROM users ORDER BY created_at DESC LIMIT ?', (limit,))
            return await cur.fetchall()
