<?php
/**
 * KasparovTool -> Telegram bridge.
 *
 * Reads one JSON request from STDIN and prints one JSON response to STDOUT.
 * No license/auth layer: access control lives in the Telegram bot.
 */
declare(strict_types=1);

ini_set('display_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL & ~E_DEPRECATED & ~E_NOTICE & ~E_WARNING);
set_time_limit(240);

$ROOT = __DIR__;
require_once $ROOT . '/osint_sources.php';

function bridge_out(array $data): void {
    fwrite(STDOUT, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
}

function bridge_fail(string $message, int $code = 1): void {
    bridge_out(['ok' => false, 'error' => $message, 'code' => $code]);
    exit($code);
}

function bridge_clean(string $value): string {
    $value = trim($value);
    $value = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value) ?? $value;
    return trim($value);
}

function bridge_detect_type(string $value): string {
    $value = trim($value);
    if ($value === '') return 'auto';
    if (filter_var($value, FILTER_VALIDATE_EMAIL)) return 'email';
    if (filter_var($value, FILTER_VALIDATE_IP)) return 'ip_intel';
    $domain = strtolower(rtrim($value, '.'));
    if (preg_match('/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $domain)) return 'ip_domain';

    $digits = preg_replace('/\D/', '', $value);
    $compact = strtoupper(preg_replace('/[^A-Z0-9]/', '', $value) ?? '');

    if (strlen($compact) === 17 && preg_match('/^[A-HJ-NPR-Z0-9]{17}$/', $compact)) return 'vin';
    if (preg_match('/^[A-Z]{2}[0-9]{2}[A-Z]{3}$/', $compact)) return 'vehicle';
    if (preg_match('/^[ABEKMHOPCTYX][0-9]{3}[ABEKMHOPCTYX]{2}[0-9]{2,3}$/', $compact)) return 'license_plate';

    if ($digits !== '' && strlen($digits) >= 7) {
        if ($value[0] === '+' || $digits[0] === '8' || (strlen($digits) === 11 && $digits[0] === '7')) return 'phone';
        if (strlen($digits) === 10 && $digits[0] === '9') return 'phone';
        if (strlen($digits) === 10 || strlen($digits) === 12) return 'inn';
    }
    if (preg_match('/^[A-Za-z0-9._-]{2,39}$/', ltrim($value, '@'))) return 'username';
    return 'fio';
}

function bridge_dns(string $target): array {
    $domain = strtolower(rtrim(trim($target), '.'));
    if (!preg_match('/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $domain)) {
        throw new RuntimeException('Укажите корректный домен, например example.com');
    }
    $records = [];
    $types = ['A', 'AAAA', 'MX', 'NS', 'TXT', 'CNAME', 'SOA', 'CAA'];
    foreach ($types as $rtype) {
        $rows = osint_dns_query($domain, $rtype);
        if (!$rows) continue;
        $records[] = [
            'title' => $rtype . '-записи',
            'source' => 'DNS · ' . $domain,
            'status' => 'source_response',
            'verified' => true,
            'data' => ['Записей' => count($rows), 'Значения' => implode("\n", array_slice($rows, 0, 12))],
        ];
    }
    return [
        'type' => 'dns',
        'query' => $domain,
        'domain' => $domain,
        'records' => $records,
        'total_found' => count($records),
        'timestamp' => date('Y-m-d H:i:s'),
        'warnings' => $records ? [] : ['DNS не вернул записей или домен не существует.'],
    ];
}

try {
    $raw = stream_get_contents(STDIN);
    $in = json_decode((string)$raw, true);
    if (!is_array($in)) bridge_fail('Некорректный JSON-запрос.');

    $type = strtolower(trim((string)($in['type'] ?? 'auto')));
    $query = bridge_clean((string)($in['query'] ?? ''));
    $opt = is_array($in['options'] ?? null) ? $in['options'] : [];

    if ($query === '') bridge_fail('Пустой запрос.');
    if (function_exists('mb_strlen') && mb_strlen($query, 'UTF-8') > 300) bridge_fail('Слишком длинный запрос (максимум 300 символов).');

    if ($type === 'auto') {
        $type = bridge_detect_type($query);
        $detected = true;
    }

    if ($type === 'dossier') {
        require_once $ROOT . '/lib/dossier_engine.php';
        $kind = in_array($opt['kind'] ?? 'username', ['username', 'domain', 'hunter'], true) ? (string)$opt['kind'] : 'username';
        $mode = ($opt['mode'] ?? 'full') === 'exact' ? 'exact' : 'full';
        $options = [
            'mode' => $mode,
            'operator' => 'Telegram',
            'operator_id' => (int)($opt['operator_id'] ?? 0),
        ];
        if ($kind === 'username') {
            $target = ltrim($query, '@');
            if (!preg_match('/^[A-Za-z0-9._-]{2,39}$/', $target)) {
                throw new RuntimeException('Некорректный username. Допустимы латинские буквы, цифры, точка, дефис и подчёркивание, 2–39 символов.');
            }
            $collected = dossier_collect_username($target, $options);
        } elseif ($kind === 'domain') {
            $target = strtolower(rtrim($query, '.'));
            if (!preg_match('/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $target)) {
                throw new RuntimeException('Введите корректный домен, например example.com.');
            }
            $collected = dossier_collect_domain($target);
        } else {
            $target = strtolower(rtrim($query, '.'));
            if (!preg_match('/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $target)) {
                throw new RuntimeException('Введите корректный домен, например example.com.');
            }
            $collected = dossier_collect_hunter($target);
        }
        $dossier = dossier_build($collected, $kind, $target, $options);
        $dossier['meta']['source'] = 'telegram-bot';
        $dossier['meta']['operator'] = 'Telegram';

        $payload = ['ok' => true, 'type' => 'dossier', 'result' => $dossier];
        $pdfPath = trim((string)($opt['pdf_path'] ?? ''));
        if ($pdfPath !== '') {
            require_once $ROOT . '/lib/dossier_pdf.php';
            if (!dossier_pdf_available()) {
                $payload['pdf_error'] = 'PDF-движок недоступен: не найдены шрифты DejaVu Serif.';
            } else {
                $pdf = dossier_render_pdf($dossier);
                if (is_string($pdf) && strncmp($pdf, '%PDF-', 5) === 0) {
                    $dir = dirname($pdfPath);
                    if (!is_dir($dir)) @mkdir($dir, 0700, true);
                    if (@file_put_contents($pdfPath, $pdf) !== false) {
                        @chmod($pdfPath, 0600);
                        $payload['pdf'] = ['path' => $pdfPath, 'bytes' => strlen($pdf)];
                    } else {
                        $payload['pdf_error'] = 'Не удалось сохранить PDF.';
                    }
                } else {
                    $payload['pdf_error'] = 'PDF-движок вернул некорректный файл.';
                }
            }
        }
        bridge_out($payload);
        exit(0);
    }

    if ($type === 'username') {
        require_once $ROOT . '/lib/dossier_engine.php';
        $target = ltrim($query, '@');
        if (!preg_match('/^[A-Za-z0-9._-]{2,39}$/', $target)) {
            throw new RuntimeException('Некорректный username. Допустимы латинские буквы, цифры, точка, дефис и подчёркивание, 2–39 символов.');
        }
        $collected = dossier_collect_username($target, ['mode' => 'full', 'operator' => 'Telegram', 'operator_id' => 0]);
        bridge_out(['ok' => true, 'type' => 'username', 'result' => $collected]);
        exit(0);
    }

    if ($type === 'email') {
        $result = osint_email_investigation($query);
        // The bot never exposes leaked-credential datasets; only public infrastructure.
        unset($result['breaches'], $result['leaks'], $result['leak']);
        bridge_out(['ok' => true, 'type' => 'email', 'result' => $result]);
        exit(0);
    }

    if ($type === 'dns') {
        bridge_out(['ok' => true, 'type' => 'dns', 'result' => bridge_dns($query)]);
        exit(0);
    }

    if (in_array($type, ['license_plate', 'vehicle', 'vin'], true)) {
        $result = osint_vehicle_lookup($query, (string)($opt['country'] ?? 'auto'));
    } else {
        $result = osint_lookup($type, $query, (string)($opt['scan_type'] ?? 'email'));
    }

    if (!is_array($result)) $result = [];
    $result['type'] = $result['type'] ?? $type;
    $result['query'] = $result['query'] ?? $query;
    $result['timestamp'] = $result['timestamp'] ?? date('Y-m-d H:i:s');
    $result['total_found'] = (int)($result['total_found'] ?? count(is_array($result['records'] ?? null) ? $result['records'] : []));

    $payload = ['ok' => true, 'type' => $type, 'result' => $result];
    if (!empty($detected)) $payload['detected'] = $type;
    bridge_out($payload);
} catch (Throwable $e) {
    bridge_fail($e->getMessage());
}
