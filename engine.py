"""Safe public-domain diagnostics adapter for the Telegram interface.

The original package contains a broad OSINT toolkit. This bot adapter intentionally
exposes only non-invasive domain infrastructure checks, not searches for private
individual data, leaked credentials, face recognition, or unauthorized scanning.
"""
import ipaddress
import socket
import httpx
import dns.asyncresolver

async def domain_report(value: str) -> str:
    host = value.strip().lower().removeprefix('https://').removeprefix('http://').split('/')[0].split(':')[0].strip('.')
    if not host or len(host) > 253 or ' ' in host:
        raise ValueError('Укажи корректное доменное имя, например example.com')
    try:
        ipaddress.ip_address(host)
        raise ValueError('Для этого раздела укажи домен, а не IP-адрес.')
    except ValueError as exc:
        if str(exc).startswith('Для этого'): raise
    if '.' not in host:
        raise ValueError('Укажи полное доменное имя, например example.com')

    lines = [f'🌐 Проверка домена: {host}', '']
    resolver = dns.asyncresolver.Resolver()
    for record in ('A', 'AAAA', 'MX', 'NS', 'TXT'):
        try:
            answers = await resolver.resolve(host, record, lifetime=5)
            vals = [str(x) for x in answers]
            lines.append(f'{record}: ' + '; '.join(vals[:8]))
        except Exception:
            lines.append(f'{record}: нет данных / запрос не выполнен')
    try:
        async with httpx.AsyncClient(follow_redirects=True, timeout=8, headers={'User-Agent':'KasparovBot/1.0'}) as client:
            response = await client.get('https://' + host)
            lines += ['', f'HTTPS: HTTP {response.status_code}', f'Финальный URL: {str(response.url)[:250]}']
            server = response.headers.get('server')
            if server: lines.append(f'Server: {server[:120]}')
            lines.append(f'Content-Type: {response.headers.get("content-type", "не указан")[:120]}')
    except Exception as e:
        lines += ['', f'HTTPS: не удалось получить ответ ({type(e).__name__})']
    lines += ['', 'Примечание: это техническая проверка публичной инфраструктуры домена, а не установление личности владельца.']
    return '\n'.join(lines)

async def run_search(module: str, query: str) -> str:
    if module != 'domain':
        raise ValueError('Этот модуль пока не подключён к Telegram-версии.')
    return await domain_report(query)
