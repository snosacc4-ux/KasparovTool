import asyncio
import json
import logging
import os
import shutil
import stat
import sys
from pathlib import Path

log = logging.getLogger(__name__)

ROOT = Path(__file__).resolve().parent.parent
PHP_DIR = ROOT / "php"
BRIDGE = PHP_DIR / "bridge.php"
CACERT = PHP_DIR / "cacert.pem"


class BridgeError(RuntimeError):
    pass


def _candidate_binaries() -> list[Path]:
    env_bin = os.getenv("PHP_BIN", "").strip()
    candidates: list[Path] = []
    if env_bin:
        candidates.append(Path(env_bin))
    if sys.platform == "win32":
        candidates.append(PHP_DIR / "php.exe")
        # Local development fallback: the portable Windows build shipped with the tool.
        for base in (
            Path.home() / "Desktop" / "KasparovTool_Portable_v3_BuildKit_RGB" / "dist",
            Path.home() / "Downloads" / "KasparovTool_Portable_v3_BuildKit_RGB" / "dist",
        ):
            candidates.append(base / "runtime" / "php" / "php.exe")
    else:
        candidates.append(PHP_DIR / "php")
    found = shutil.which("php")
    if found:
        candidates.append(Path(found))
    return candidates


def php_binary() -> Path:
    for candidate in _candidate_binaries():
        if candidate.is_file():
            return candidate
    raise BridgeError(
        "PHP runtime not found. Put the static PHP binary at php/php or set PHP_BIN."
    )


def _ensure_executable(path: Path) -> None:
    if os.name == "nt":
        return
    try:
        mode = path.stat().st_mode
        path.chmod(mode | stat.S_IXUSR | stat.S_IXGRP | stat.S_IXOTH)
    except OSError:
        log.warning("Could not chmod PHP binary %s", path)


def _command() -> list[str]:
    binary = php_binary()
    _ensure_executable(binary)
    cmd = [
        str(binary),
        "-d",
        "memory_limit=512M",
        "-d",
        "max_execution_time=240",
        "-d",
        "default_socket_timeout=20",
        "-d",
        f"curl.cainfo={CACERT}",
        "-d",
        f"openssl.cafile={CACERT}",
    ]
    # The portable Windows build ships extensions as separate DLLs.
    if sys.platform == "win32" and (binary.parent / "ext").is_dir():
        cmd.extend(["-d", f"extension_dir={binary.parent / 'ext'}"])
        for ext in ("curl", "mbstring", "openssl", "sqlite3", "pdo_sqlite", "fileinfo"):
            cmd.extend(["-d", f"extension={ext}"])
    cmd.append(str(BRIDGE))
    return cmd


async def call(payload: dict, timeout: float = 90.0) -> dict:
    """Run one bridge request and return the decoded JSON envelope."""
    if not BRIDGE.is_file():
        raise BridgeError("php/bridge.php is missing")

    cmd = _command()
    env = os.environ.copy()
    dossier_dir = env.get("DOSSIER_DIR", "").strip()
    if dossier_dir:
        # Keep PHP-side dossier storage on the persistent volume as well.
        env["DOSSIER_STORAGE_DIR"] = dossier_dir
    proc = await asyncio.create_subprocess_exec(
        *cmd,
        stdin=asyncio.subprocess.PIPE,
        stdout=asyncio.subprocess.PIPE,
        stderr=asyncio.subprocess.PIPE,
        cwd=str(PHP_DIR),
        env=env,
    )
    raw = json.dumps(payload, ensure_ascii=False).encode("utf-8")
    try:
        stdout, stderr = await asyncio.wait_for(proc.communicate(raw), timeout=timeout)
    except asyncio.TimeoutError:
        proc.kill()
        await proc.wait()
        raise BridgeError("Превышено время выполнения запроса. Попробуйте позже.") from None

    text = stdout.decode("utf-8", "replace").strip()
    err = stderr.decode("utf-8", "replace").strip()
    if err:
        log.debug("PHP stderr: %s", err[-2000:])
    if not text:
        raise BridgeError(f"PHP не вернул ответ. {err[-300:] if err else ''}".strip())
    try:
        data = json.loads(text)
    except json.JSONDecodeError as exc:
        raise BridgeError(f"Некорректный ответ PHP: {text[:300]}") from exc
    if not isinstance(data, dict):
        raise BridgeError("Некорректный ответ PHP.")
    if not data.get("ok"):
        raise BridgeError(str(data.get("error") or "Не удалось выполнить запрос."))
    return data


def available() -> bool:
    try:
        php_binary()
        return BRIDGE.is_file()
    except BridgeError:
        return False
