from dataclasses import dataclass


@dataclass(frozen=True)
class Plan:
    key: str
    label: str
    emoji: str
    days: int
    queries: int
    description: str

    @property
    def unlimited(self) -> bool:
        return self.days > 0 and self.queries == 0


PLANS: dict[str, Plan] = {
    "trial": Plan(
        key="trial",
        label="Пробная",
        emoji="🎁",
        days=1,
        queries=10,
        description="1 день · 10 запросов",
    ),
    "day": Plan(
        key="day",
        label="1 день",
        emoji="⚡",
        days=1,
        queries=0,
        description="1 день · без лимита",
    ),
    "week": Plan(
        key="week",
        label="7 дней",
        emoji="🔥",
        days=7,
        queries=0,
        description="7 дней · без лимита",
    ),
    "month": Plan(
        key="month",
        label="30 дней",
        emoji="💎",
        days=30,
        queries=0,
        description="30 дней · без лимита",
    ),
    "queries_50": Plan(
        key="queries_50",
        label="50 запросов",
        emoji="📦",
        days=0,
        queries=50,
        description="50 запросов · без срока",
    ),
    "queries_200": Plan(
        key="queries_200",
        label="200 запросов",
        emoji="📦",
        days=0,
        queries=200,
        description="200 запросов · без срока",
    ),
}

PLAN_ORDER = ["trial", "day", "week", "month", "queries_50", "queries_200"]


def get_plan(key: str) -> Plan | None:
    return PLANS.get(key)
