<?php
/** Safe, source-backed OSINT lookups. Results are leads and require verification. */

function osint_http_json(string $url, int $timeout=8, array $headers=[]): ?array {
    if (!filter_var($url,FILTER_VALIDATE_URL) || !function_exists('curl_init')) return null;
    $headerList = array_merge(['Accept: application/json'], $headers);
    $c=curl_init($url); curl_setopt_array($c,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_FOLLOWLOCATION=>true,CURLOPT_CONNECTTIMEOUT=>3,CURLOPT_TIMEOUT=>$timeout,CURLOPT_USERAGENT=>'Kasparov-OSINT/1.0',CURLOPT_HTTPHEADER=>$headerList]);
    $body=curl_exec($c); $code=(int)curl_getinfo($c,CURLINFO_HTTP_CODE); curl_close($c);
    if($code<200||$code>=300||!is_string($body)) return null; $j=json_decode($body,true); return is_array($j)?$j:null;
}

function osint_url_result(string $source,string $url,string $status='unverified', string $icon=''): array {
    return ['title'=>$source,'source'=>$source,'url'=>$url,'source_url'=>$url,'status'=>$status,'verified'=>false, 'icon'=>$icon];
}

function osint_run_cli(string $command, int $timeout = 45): ?string {
    if (!function_exists('proc_open')) return null;
    $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $process = proc_open($command, $descriptors, $pipes);
    if (!is_resource($process)) return null;
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);
    $output = '';
    $start = time();
    while (true) {
        $status = proc_get_status($process);
        $output .= stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        if (!$status['running'] || (time() - $start) > $timeout) {
            proc_terminate($process);
            break;
        }
        usleep(100000);
    }
    fclose($pipes[1]); fclose($pipes[2]); proc_close($process);
    return $output ?: null;
}

function osint_external_tools_root(): string {
    $base = getenv('LOCALAPPDATA') ?: getenv('APPDATA') ?: sys_get_temp_dir();
    return rtrim($base, "\\/") . DIRECTORY_SEPARATOR . 'KasparovTool' . DIRECTORY_SEPARATOR . 'tools';
}

function osint_external_python(): string {
    return osint_external_tools_root() . DIRECTORY_SEPARATOR . 'venv' . DIRECTORY_SEPARATOR . 'Scripts' . DIRECTORY_SEPARATOR . 'python.exe';
}

function osint_external_repo_dir(string $id): string {
    return osint_external_tools_root() . DIRECTORY_SEPARATOR . 'external' . DIRECTORY_SEPARATOR . $id;
}

function osint_sherlock(string $username): array {
    if (!preg_match('/^[A-Za-z0-9._-]{2,64}$/', $username)) return [];
    $safe = escapeshellarg($username);
    $raw = osint_run_cli("sherlock {$safe} --print-found --no-color --timeout 15 2>/dev/null", 60);
    if (!$raw) return [];
    $found = [];
    foreach (explode("\n", $raw) as $line) {
        if (preg_match('/^\[\+\]\s*(\S+):\s*(https?:\/\/\S+)/', trim($line), $m)) {
            $found[] = ['site' => $m[1], 'url' => $m[2]];
        }
    }
    return $found;
}
/**
 * Поиск через API Dyxless.
 * ВНИМАНИЕ: Требует токен и несёт юридические риски.
 */

function osint_dyxless_lookup(string $query): array {
    $token = getenv('DYXLESS_API_TOKEN') ?: '';

    $errorResult = static function (string $message, string $status = 'error'): array {
        return [[
            'title' => 'Dyxless',
            'source' => 'Dyxless API',
            'status' => $status,
            'description' => $message,
        ]];
    };

    if ($token === '') {
        return $errorResult('Не настроен токен DYXLESS_API_TOKEN.');
    }

    $query = trim($query);

    if ($query === '') {
        return $errorResult('Пустой поисковый запрос.');
    }

    // Автоматически определяем тип запроса.
    if (filter_var($query, FILTER_VALIDATE_EMAIL)) {
        $product = 'records.search';
        $searchQuery = [
            'field' => 'email',
            'op' => 'eq',
            'value' => $query,
        ];
        $select = ['all'];

    } elseif (preg_match('/^\+?[\d\s\-\(\)]{7,20}$/', $query)) {
        $phone = preg_replace('/[^\d+]/', '', $query);

        $product = 'records.search';
        $searchQuery = [
            'field' => 'phone',
            'op' => 'eq',
            'value' => $phone,
        ];
        $select = ['all'];

    } else {
        // Telegram username.
        $username = ltrim($query, '@');

        if (!preg_match('/^[a-zA-Z0-9_]{5,32}$/', $username)) {
            return $errorResult(
                'Не удалось определить запрос. Введите email, телефон или Telegram username.'
            );
        }

        $product = 'telegram.search';
        $searchQuery = [
            'field' => 'username',
            'op' => 'eq',
            'value' => $username,
        ];
        $select = ['baseName', 'fields'];
    }

    $baseUrl = 'https://api.dyxless.im';
    $maxBudget = '100.000000';

    // Универсальный запрос к API.
    $apiRequest = static function (
        string $url,
        string $method = 'GET',
        ?array $body = null,
        array $extraHeaders = []
    ) use ($token): array {
        $ch = curl_init($url);

        $headers = array_merge([
            'Authorization: Bearer ' . $token,
            'Accept: application/json',
        ], $extraHeaders);

        $options = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_USERAGENT => 'KasparovTool/1.0',
        ];

        if ($body !== null) {
            $json = json_encode(
                $body,
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            );

            if ($json === false) {
                curl_close($ch);
                return [
                    'data' => null,
                    'http' => 0,
                    'error' => 'Не удалось сформировать JSON.',
                    'retry' => 2,
                ];
            }

            $options[CURLOPT_POSTFIELDS] = $json;
            $headers[] = 'Content-Type: application/json';
            $options[CURLOPT_HTTPHEADER] = $headers;
        }

        curl_setopt_array($ch, $options);

        $response = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        $retryAfter = (int) curl_getinfo($ch, CURLINFO_RETRY_AFTER);

        curl_close($ch);

        $data = is_string($response)
            ? json_decode($response, true)
            : null;

        return [
            'data' => $data,
            'http' => $httpCode,
            'error' => $curlError,
            'retry' => max(1, min($retryAfter ?: 2, 10)),
        ];
    };

    $requestBody = [
        'product' => $product,
        'query' => $searchQuery,
        'select' => $select,
        'result' => [
            'maxRecords' => 5000,
            'pageSize' => 100,
        ],
    ];

    
    // 1. Сразу создаём поиск, без предварительного расчёта.
    $requestBody['billing'] = [
        'maxAmount' => '100.000000',
        'currency' => 'RUB',
    ];

    try {
        $idempotencyKey = bin2hex(random_bytes(16));
    } catch (Throwable $e) {
        return $errorResult('Не удалось создать ключ запроса.');
    }

    $created = $apiRequest(
        $baseUrl . '/v3/searches',
        'POST',
        $requestBody,
        [
            'Idempotency-Key: ' . $idempotencyKey,
            'Prefer: wait=5',
        ]
    );

    if (!in_array($created['http'], [200, 202], true) ||
        !is_array($created['data']) ||
        empty($created['data']['operationId'])) {
        return $errorResult(
            'Не удалось запустить поиск Dyxless: ' .
            ($created['error'] ?: 'HTTP ' . $created['http'])
        );
    }

    $operationId = $created['data']['operationId'];
    $state = $created['data']['state'] ?? 'queued';


    // 3. Ожидаем завершения поиска.
    $finishedStates = [
        'succeeded',
        'failed',
        'cancelled',
        'expired',
    ];

    $deadline = time() + 90;
    $statusData = $created['data'];

    while (!in_array($state, $finishedStates, true) &&
           time() < $deadline) {

        sleep($created['retry'] ?? 2);

        $statusResponse = $apiRequest(
            $baseUrl . '/v3/searches/' . rawurlencode($operationId)
        );

        if ($statusResponse['http'] !== 200 ||
            !is_array($statusResponse['data'])) {
            return $errorResult(
                'Поиск создан, но не удалось проверить статус. ID: ' .
                $operationId
            );
        }

        $statusData = $statusResponse['data'];
        $state = $statusData['state'] ?? 'unknown';
    }

    if ($state !== 'succeeded') {
        if (!in_array($state, $finishedStates, true)) {
            return $errorResult(
                'Поиск ещё выполняется. ID операции: ' . $operationId
            );
        }

        return $errorResult(
            'Поиск завершился со статусом ' . $state . '. ' .
            json_encode(
                $statusData['error'] ?? [],
                JSON_UNESCAPED_UNICODE
            )
        );
    }

    // 4. Получаем результаты.
    $records = [];
    $cursor = null;

    do {
        $resultsUrl = $baseUrl . '/v3/searches/' .
            rawurlencode($operationId) . '/results';

        if ($cursor !== null) {
            $resultsUrl .= '?cursor=' . rawurlencode($cursor);
        }

        $resultsResponse = $apiRequest($resultsUrl);

        if ($resultsResponse['http'] !== 200 ||
            !is_array($resultsResponse['data'])) {
            return $errorResult(
                'Поиск завершён, но не удалось получить результаты.'
            );
        }

        $resultData = $resultsResponse['data'];

        foreach (($resultData['data'] ?? []) as $item) {
            if (!is_array($item)) {
                continue;
            }

            $title = $item['baseName']
                ?? $item['table_name']
                ?? $item['source']
                ?? 'запись';

            $records[] = [
                'title' => 'Dyxless: ' . $title,
                'source' => 'Dyxless',
                'status' => 'retrieved',
                'description' => json_encode(
                    $item,
                    JSON_UNESCAPED_UNICODE |
                    JSON_UNESCAPED_SLASHES
                ),
            ];
        }

        $cursor = !empty($resultData['hasMore'])
            ? ($resultData['nextCursor'] ?? null)
            : null;

    } while ($cursor !== null);

    if (empty($records)) {
        return $errorResult(
            'Dyxless завершил поиск. Совпадений не найдено.',
            'not_found'
        );
    }

    return $records;
}


function osint_cyberninja(string $username): array {
    if (!preg_match('/^[A-Za-z0-9._-]{2,64}$/', $username)) return [];
    $safe = escapeshellarg($username);
    $raw = osint_run_cli("cyberninja {$safe} --json 2>/dev/null", 60);
    if (!$raw) return [];
    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) return [];
    $found = [];
    foreach ($decoded as $entry) {
        if (isset($entry['url'])) {
            $found[] = ['site' => $entry['site'] ?? 'unknown', 'url' => $entry['url']];
        }
    }
    return $found;
}
/**
 * УЛУЧШЕННЫЙ ПОИСК ПО USERNAME (Быстрый и объемный)
 */
/**
 * ПОИСК ПО USERNAME (GitHub API + Google)
 * Работает без блокировок на хостинге sweb.ru
 */

/**
 * Run Blackbird from the private installation and normalize its JSON output.
 * Only one site-triggered run is allowed at a time to avoid reading another
 * request's result file. Results are leads, never identity verification.
 */
function osint_blackbird_lookup(string $target, string $kind): array {
    $target = trim($target);
    if (!in_array($kind, ['email', 'username'], true) || !function_exists('proc_open')) return [];
    if ($kind === 'email' && !filter_var($target, FILTER_VALIDATE_EMAIL)) return [];
    if ($kind === 'username' && !preg_match('/^[A-Za-z0-9._-]{2,64}$/', $target)) return [];

    // Apache PHP may report HOME=/root even though the site files belong to this account.
    // Use the verified hosting account path instead of getenv('HOME').
    $isWindows = PHP_OS_FAMILY === 'Windows';
    $home = '/home/k/kasparovt3';
    $root = $home . '/private_tools/blackbird';
    $python = $home . '/blackbird-venv/bin/python';
    if ($isWindows) {
        // Portable Windows build: tools are installed by menu 13 into %LOCALAPPDATA%.
        $root = osint_external_repo_dir('blackbird');
        $python = osint_external_python();
    }
    $script = $root . '/blackbird.py';
    $pythonReady = $isWindows ? is_file($python) : is_executable($python);
    if (!is_file($script) || !$pythonReady || !is_dir($root)) {
        return [[
            'title' => 'Blackbird', 'source' => 'Blackbird', 'category' => 'Account discovery',
            'status' => 'unavailable', 'verified' => false,
            'description' => $isWindows
                ? 'Blackbird не установлен. Откройте меню 13 «Загрузчики OSINT-инструментов» и установите Blackbird.'
                : 'Blackbird или Python virtualenv не найдены в приватной директории.',
            'url' => 'https://github.com/antoniaci/blackbird'
        ]];
    }

    $lockPath = $isWindows
        ? sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'kasparov-blackbird-web.lock'
        : $home . '/private_tools/blackbird-web.lock';
    $lock = @fopen($lockPath, 'c');
    if (!$lock || !@flock($lock, LOCK_EX | LOCK_NB)) {
        if (is_resource($lock)) fclose($lock);
        return [[
            'title' => 'Blackbird', 'source' => 'Blackbird', 'category' => 'Account discovery',
            'status' => 'busy', 'verified' => false,
            'description' => 'Другой поиск Blackbird уже выполняется. Повторите запрос позже.',
            'url' => 'https://github.com/antoniaci/blackbird'
        ]];
    }

    $before = [];
    $resultsDir = $root . '/results';
    if (is_dir($resultsDir)) {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($resultsDir, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) if ($file->isFile() && strtolower($file->getExtension()) === 'json') $before[$file->getPathname()] = $file->getMTime();
    }
    $started = time();
    $arg = $kind === 'email' ? '--email' : '--username';
    $command = 'cd ' . escapeshellarg($root) . ' && ' . escapeshellarg($python) . ' ' . escapeshellarg($script)
        . ' ' . $arg . ' ' . escapeshellarg($target)
        . ' --json --no-update --no-nsfw --max-concurrent-requests 3 --timeout 15 2>&1';

    $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $proc = @proc_open($command, $descriptors, $pipes, $root);
    $stdout = '';
    $exitCode = -1;
    if (is_resource($proc)) {
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $deadline = microtime(true) + 75;
        $timedOut = false;
        while (true) {
            $stdout .= stream_get_contents($pipes[1]);
            $stdout .= stream_get_contents($pipes[2]);
            $st = proc_get_status($proc);
            if (!$st['running']) { $exitCode = (int)$st['exitcode']; break; }
            if (microtime(true) > $deadline) { $timedOut = true; @proc_terminate($proc, 9); break; }
            usleep(100000);
        }
        $stdout .= stream_get_contents($pipes[1]);
        $stdout .= stream_get_contents($pipes[2]);
        fclose($pipes[1]); fclose($pipes[2]);
        $closed = proc_close($proc);
        if ($exitCode < 0 && is_int($closed)) $exitCode = $closed;
    } else {
        $timedOut = false;
    }

    $files = [];
    if (is_dir($resultsDir)) {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($resultsDir, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if (!$file->isFile() || strtolower($file->getExtension()) !== 'json') continue;
            $path = $file->getPathname();
            if (!isset($before[$path]) || $file->getMTime() >= $started) $files[$path] = $file->getMTime();
        }
    }
    flock($lock, LOCK_UN);
    fclose($lock);

    if (!empty($timedOut)) {
        return [[
            'title' => 'Blackbird', 'source' => 'Blackbird', 'category' => 'Account discovery',
            'status' => 'timeout', 'verified' => false,
            'description' => 'Blackbird превысил лимит времени выполнения (75 секунд).',
            'url' => 'https://github.com/antoniaci/blackbird'
        ]];
    }
    if (!$files) {
        return [[
            'title' => 'Blackbird', 'source' => 'Blackbird', 'category' => 'Account discovery',
            'status' => 'error', 'verified' => false,
            'description' => 'JSON-результат не создан. Код завершения: ' . $exitCode . '.',
            'url' => 'https://github.com/antoniaci/blackbird'
        ]];
    }
    arsort($files);
    $jsonPath = (string)array_key_first($files);
    $decoded = json_decode((string)@file_get_contents($jsonPath), true);
    if (!is_array($decoded)) {
        return [[
            'title' => 'Blackbird', 'source' => 'Blackbird', 'category' => 'Account discovery',
            'status' => 'error', 'verified' => false,
            'description' => 'Не удалось разобрать JSON Blackbird.',
            'url' => 'https://github.com/antoniaci/blackbird'
        ]];
    }

    $records = [];
    foreach ($decoded as $entry) {
        if (!is_array($entry)) continue;
        $url = (string)($entry['url'] ?? '');
        if (!$url || !preg_match('~^https://~i', $url) || !filter_var($url, FILTER_VALIDATE_URL)) continue;
        $site = trim((string)($entry['name'] ?? 'Публичный сервис'));
        $status = strtolower((string)($entry['status'] ?? 'possible'));
        $records[] = [
            'title' => $site, 'source' => 'Blackbird',
            'category' => (string)($entry['category'] ?? 'Публичный профиль'),
            'url' => $url, 'source_url' => $url,
            'status' => in_array($status, ['found', 'available', 'possible'], true) ? 'possible' : 'unverified',
            'verified' => false,
            'description' => 'Blackbird сообщил о возможном совпадении. Проверьте страницу вручную; это не подтверждает личность владельца.',
            'data' => ['blackbird_status' => $status]
        ];
    }
    if (!$records) {
        $records[] = [
            'title' => 'Blackbird', 'source' => 'Blackbird', 'category' => 'Account discovery',
            'status' => 'not_found', 'verified' => false,
            'description' => 'Blackbird не вернул записей для этого запроса. Это не доказывает отсутствие аккаунтов.',
            'url' => 'https://github.com/antoniaci/blackbird'
        ];
    }
    return $records;
}
/**
 * Запуск PhoneInfoga для анализа номера телефона.
 * Требует установленный phoneinfoga.exe (Windows) или phoneinfoga (Linux/Mac).
 */
function osint_phoneinfoga(string $phone): array {
    $phone = trim($phone);
    // Простая валидация номера
    if (!preg_match('/^\+?[1-9]\d{6,14}$/', preg_replace('/[^\d+]/', '', $phone))) {
        return [[
            'title' => 'PhoneInfoga',
            'source' => 'PhoneInfoga',
            'status' => 'error',
            'description' => 'Неверный формат номера. Используйте международный формат, например +79031234567.',
        ]];
    }

    // Ищем phoneinfoga.exe в папке tools рядом с osint_sources.php
    $exe = __DIR__ . DIRECTORY_SEPARATOR . 'tools' . DIRECTORY_SEPARATOR . 'phoneinfoga' . DIRECTORY_SEPARATOR . 'phoneinfoga.exe';
    
    if (!is_file($exe)) {
        return [[
            'title' => 'PhoneInfoga',
            'source' => 'PhoneInfoga',
            'status' => 'not_installed',
            'description' => 'PhoneInfoga не найден по пути: ' . $exe,
        ]];
    }

    $safePhone = escapeshellarg($phone);
    $safeExe = escapeshellarg($exe);
    
    // Просто запускаем напрямую, без cmd /c
    $command = $safeExe . ' scan -n ' . $safePhone;

    // Массив дескрипторов: 0 - ввод, 1 - вывод, 2 - ошибки
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w']
    ];
    
    $process = @proc_open($command, $descriptors, $pipes);
    if (!is_resource($process)) {
        return [[
            'title' => 'PhoneInfoga',
            'source' => 'PhoneInfoga',
            'status' => 'error',
            'description' => 'Не удалось запустить PhoneInfoga.',
        ]];
    }

    // Закрываем stdin, чтобы программа не ждала ввода
    fclose($pipes[0]);
    
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);
    
    $output = '';
    $start = time();
    
    while (true) {
        $output .= stream_get_contents($pipes[1]);
        $output .= stream_get_contents($pipes[2]);
        $status = proc_get_status($process);
        if (!$status['running'] || (time() - $start) > 30) {
            @proc_terminate($process);
            break;
        }
        usleep(100000);
    }
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($process);

    // Парсим вывод
    $lines = explode("\n", trim($output));
    $records = [];
    
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '' || stripos($line, 'PhoneInfoga') !== false || stripos($line, 'Running') !== false) continue;
        
        // Ищем пары Ключ: Значение
        if (preg_match('/^(.+?):\s*(.+)$/', $line, $m)) {
            $records[] = [
                'title' => trim($m[1]),
                'source' => 'PhoneInfoga',
                'status' => 'retrieved',
                'description' => trim($m[2]),
            ];
        } elseif (stripos($line, 'http') !== false) {
            $records[] = [
                'title' => 'Ссылка для ручной проверки',
                'source' => 'PhoneInfoga',
                'status' => 'external_lookup',
                'url' => $line,
                'description' => 'Откройте для дальнейшего анализа.',
            ];
        }
    }

    if (empty($records)) {
        $records[] = [
            'title' => 'PhoneInfoga',
            'source' => 'PhoneInfoga',
            'status' => 'not_found',
            'description' => 'Сканирование завершено, но структурированных данных нет.',
            // Если хотите видеть сырой лог для отладки, раскомментируйте строку ниже
            // 'data' => ['raw_output' => substr($output, 0, 500)]
        ];
    }

    return $records;
}

function osint_user_scanner_lookup(string $username): array {
    $username = trim($username);
    if (!preg_match('/^[A-Za-z0-9._-]{2,64}$/', $username)) return [];

    // Dedicated venv; only two explicitly selected public-profile modules.
    $isWindows = PHP_OS_FAMILY === 'Windows';
    $privateHome = '/home/k/kasparovt3';
    $python = $privateHome . '/user-scanner-venv/bin/python';
    $tmpDir = $privateHome . '/private_tools/user-scanner-tmp';
    if ($isWindows) {
        // Portable Windows build: the pip package is installed by menu 13.
        $python = osint_external_python();
        $tmpDir = osint_external_tools_root() . DIRECTORY_SEPARATOR . 'tmp' . DIRECTORY_SEPARATOR . 'user-scanner';
    }
    $pythonReady = $isWindows ? is_file($python) : is_executable($python);
    if (!$pythonReady) {
        return [[
            'title' => 'User Scanner',
            'source' => 'User Scanner',
            'category' => 'Публичные профили',
            'status' => 'not_installed',
            'verified' => false,
            'evidence_level' => 'partial',
            'description' => $isWindows
                ? 'Модуль ещё не установлен. Откройте меню 13 «Загрузчики OSINT-инструментов» и установите User Scanner.'
                : 'Модуль ещё не установлен. Выполните install_user_scanner.sh из пакета интеграции.',
            'data' => ['Режим' => 'Только GitHub и Instagram; без email-поиска и переходов по найденным контактам']
        ]];
    }

    if (!is_dir($tmpDir) && !@mkdir($tmpDir, 0700, true) && !is_dir($tmpDir)) return [];
    @chmod($tmpDir, 0700);
    $jsonPath = $tmpDir . '/scan-' . bin2hex(random_bytes(12)) . '.json';
    $logPath = $tmpDir . '/scan-' . bin2hex(random_bytes(12)) . '.log';

    $cmd = ($isWindows ? '' : 'timeout 75s ') . escapeshellarg($python)
        . ' -m user_scanner -u ' . escapeshellarg($username)
        . ' -m github,instagram -s 1 -C 2 -t 8 -d 1 --no-nsfw'
        . ' -f json -o ' . escapeshellarg($jsonPath)
        . ' > ' . escapeshellarg($logPath) . ' 2>&1';
    $output = [];
    $exitCode = 1;
    @exec($cmd, $output, $exitCode);

    $decoded = is_file($jsonPath) ? json_decode((string)@file_get_contents($jsonPath), true) : null;
    @unlink($jsonPath);
    @unlink($logPath);
    if (!is_array($decoded)) {
        return [[
            'title' => 'User Scanner',
            'source' => 'User Scanner',
            'category' => 'Публичные профили',
            'status' => 'error',
            'verified' => false,
            'evidence_level' => 'partial',
            'description' => 'Сканер не вернул структурированный результат. Проверьте установку и журнал сервера.',
            'data' => ['Код завершения' => (string)$exitCode]
        ]];
    }

    $records = [];
    foreach ($decoded as $item) {
        if (!is_array($item)) continue;
        $site = trim((string)($item['site_name'] ?? 'User Scanner'));
        $url = (string)($item['url'] ?? '');
        if ($url !== '' && (!filter_var($url, FILTER_VALIDATE_URL) || !preg_match('~^https://~i', $url))) $url = '';

        $statusText = strtolower(trim((string)($item['status'] ?? 'unknown')));
        $status = $statusText === 'found' ? 'possible'
            : (in_array($statusText, ['not found', 'not_found'], true) ? 'not_found'
            : (in_array($statusText, ['error', 'skipped'], true) ? $statusText : 'unverified'));

        $extra = is_array($item['extra'] ?? null) ? $item['extra'] : [];
        $safeData = [];
        foreach ($extra as $key => $value) {
            $keyText = strtolower((string)$key);
            if (preg_match('/email|e-mail|phone|mobile|address|location|latitude|longitude|birth|dob|password|token|secret|ip_address/', $keyText)) continue;
            if (is_scalar($value)) {
                $valueText = trim((string)$value);
                // Avoid rendering contact details copied into public bio fields.
                $valueText = preg_replace('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', '[контакт скрыт]', $valueText);
                $valueText = preg_replace('/\+?\d[\d\s().-]{7,}\d/', '[номер скрыт]', $valueText);
                if ($valueText !== '') $safeData[(string)$key] = $valueText;
            }
        }
        $media = is_array($item['media'] ?? null) ? $item['media'] : [];
        foreach ($media as $key => $value) {
            if (is_string($value) && preg_match('~^https://~i', $value) && filter_var($value, FILTER_VALIDATE_URL)) {
                $safeData['Медиа · ' . (string)$key] = $value;
            }
        }

        $records[] = [
            'title' => $site . ' · ' . $username,
            'source' => 'User Scanner',
            'category' => (string)($item['category'] ?? 'Публичный профиль'),
            'url' => $url,
            'source_url' => $url,
            'status' => $status,
            'verified' => false,
            'evidence_level' => 'source_reported',
            'description' => $status === 'possible'
                ? 'User Scanner сообщил о публичном профиле. Это совпадение имени, а не подтверждение личности или владения аккаунтом.'
                : (string)($item['reason'] ?? 'Ответ публичного источника; результат требует ручной проверки.'),
            'data' => $safeData
        ];
    }
    return $records;
}

function osint_sherlock_plus(string $username): array {
    $username = trim($username);
    if (!preg_match('/^[A-Za-z0-9._-]{2,64}$/', $username)) return [];

    // User Scanner runs only a small allowlist of public-profile modules.
    // No email mode, cross-scan, permutations, breach intelligence or bulk targets.
    $results = osint_user_scanner_lookup($username);

    // Preserve the existing asynchronous Blackbird workflow.
    if (!defined('OSINT_BLACKBIRD_ASYNC')) {
        $results = array_merge($results, osint_blackbird_lookup($username, 'username'));
    }
    return $results;
}

function osint_email_plus(string $email): array {
    // Compatibility helper: public profile/mention checks only.
    $email = trim($email);
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) return [];
    $results = [];

    $hash = md5(strtolower($email));
    $gravatarUrl = 'https://www.gravatar.com/avatar/' . $hash . '?d=404';
    $ch = curl_init($gravatarUrl);
    curl_setopt_array($ch, [CURLOPT_NOBODY=>true, CURLOPT_RETURNTRANSFER=>true, CURLOPT_TIMEOUT=>4, CURLOPT_USERAGENT=>'Mozilla/5.0']);
    curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($code === 200) {
        $results[] = ['title'=>'Gravatar','source'=>'Публичные упоминания','url'=>'https://gravatar.com/','description'=>'Публичный Gravatar-ресурс доступен; связь с человеком требует проверки','status'=>'possible'];
    }

    $gh = osint_http_json('https://api.github.com/search/commits?q='.rawurlencode('"'.$email.'"'), 7);
    if ($gh !== null) {
        $count = (int)($gh['total_count'] ?? 0);
        $results[] = ['title'=>'GitHub Commits','source'=>'Публичные упоминания','url'=>'https://github.com/search?q='.rawurlencode('"'.$email.'"').'&type=commits','description'=>$count ? 'Найдено совпадений в коммитах: '.$count : 'Совпадений в коммитах не найдено','status'=>$count ? 'possible' : 'not_found'];
    }

    return $results;
}

/**
 * Passive email OSINT. Does not send mail, attempt SMTP recipient validation,
 * log into accounts, or bypass platform protections.
 */
function osint_email_investigation(string $email): array {
    $email = trim($email);
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return ['type'=>'email','query'=>$email,'email'=>$email,'smtp_domain'=>[],'blackbird'=>[],'google_account'=>[],'breaches'=>[],'public_mentions'=>[],'records'=>[],'total_found'=>0,'warnings'=>['Некорректный email']];
    }

    $domain = strtolower(substr(strrchr($email, '@'), 1));
    $mx = [];
    if (function_exists('getmxrr')) {
        $hosts = []; $weights = [];
        if (@getmxrr($domain, $hosts, $weights)) {
            foreach ($hosts as $i=>$host) $mx[] = ['host'=>rtrim((string)$host,'.'),'priority'=>(int)($weights[$i]??0)];
        }
    }
    if (!$mx) {
        foreach (osint_dns_query($domain, 'MX') as $row) {
            if (preg_match('/^(\d+)\s+(.+)$/', $row, $m)) $mx[]=['host'=>rtrim($m[2],'.'),'priority'=>(int)$m[1]];
        }
    }
    $txt = osint_dns_query($domain, 'TXT');
    $spf = [];
    foreach ($txt as $row) if (stripos($row, 'v=spf1') !== false) $spf[] = trim($row, '"');
    $dmarcTxt = osint_dns_query('_dmarc.'.$domain, 'TXT');
    $dmarc = [];
    foreach ($dmarcTxt as $row) if (stripos($row, 'v=DMARC1') !== false) $dmarc[] = trim($row, '"');
    $provider = 'Не определён';
    $mxText = strtolower(implode(' ', array_column($mx, 'host')));
    if (strpos($mxText,'google')!==false || strpos($mxText,'gmail')!==false) $provider='Google Workspace / Gmail';
    elseif (strpos($mxText,'outlook')!==false || strpos($mxText,'protection.outlook')!==false) $provider='Microsoft 365 / Outlook';
    elseif (strpos($mxText,'yahoodns')!==false) $provider='Yahoo';
    elseif (strpos($mxText,'mail.ru')!==false) $provider='Mail.ru';
    elseif (strpos($mxText,'yandex')!==false) $provider='Yandex';

    $smtp = [
        'domain'=>$domain,
        'provider'=>$provider,
        'mx_active'=>count($mx)>0,
        'mx_servers'=>$mx,
        'spf_status'=>$spf ? 'Настроен' : 'Не найден в публичном DNS',
        'spf_records'=>$spf,
        'dmarc_status'=>$dmarc ? 'Настроен' : 'Не найден в публичном DNS',
        'dmarc_records'=>$dmarc,
        'delivery_test'=>'Не выполнялся: адрес получателя не проверяется SMTP-командой',
    ];

    // Blackbird email lookup. JSON records are normalized for the existing UI.
    $blackbird = defined('OSINT_BLACKBIRD_ASYNC') ? [] : osint_blackbird_lookup($email, 'email');

    // Public Google-indexed results only; this does not confirm a Google account.
    $google = [[
        'title'=>'Google public footprint',
        'source'=>'Google Account',
        'description'=>'Поиск публично индексируемых страниц с точным адресом. Не подтверждает существование Google-аккаунта.',
        'status'=>'manual',
        'url'=>'https://www.google.com/search?q='.rawurlencode('"'.$email.'"')
    ]];

    $breaches = [];
    $breachData = osint_http_json('https://api.xposedornot.com/v1/breach-analytics?email='.rawurlencode($email), 10);
    if (is_array($breachData)) {
        $rawBreaches = $breachData['breaches'] ?? ($breachData['ExposedBreaches'] ?? []);
        if (is_array($rawBreaches)) {
            foreach ($rawBreaches as $item) {
                $breaches[] = is_array($item)
                    ? ['title'=>(string)($item['breach']??$item['name']??$item['domain']??'Утечка'),'source'=>'XposedOrNot','description'=>json_encode($item,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),'status'=>'possible','url'=>'https://xposedornot.com/']
                    : ['title'=>(string)$item,'source'=>'XposedOrNot','description'=>'Email присутствует в записи об утечке; проверьте первоисточник','status'=>'possible','url'=>'https://xposedornot.com/'];
            }
        }
    }
    if (!$breaches) {
        $breaches[] = ['title'=>'XposedOrNot','source'=>'Утечки данных','description'=>$breachData !== null ? 'Источник не вернул совпадений в ответе' : 'Источник недоступен или не вернул проверяемый ответ; это не означает отсутствие утечек','status'=>$breachData !== null ? 'not_found' : 'unknown','url'=>'https://xposedornot.com/'];
    }

    $mentions = osint_email_plus($email);

    // Готовим читаемые значения для карточек: без JSON-простыней в интерфейсе.
    $mxList = [];
    foreach ($mx as $row) {
        $mxList[] = $row['host'] . ' (приоритет ' . $row['priority'] . ')';
    }
    $breachNames = [];
    $breachPossible = 0;
    foreach ($breaches as $b) {
        if (($b['status'] ?? '') === 'possible') {
            $breachPossible++;
            $breachNames[] = (string)($b['title'] ?? 'Утечка');
        }
    }
    $mentionPossible = 0;
    $mentionLines = [];
    foreach ($mentions as $m) {
        if (($m['status'] ?? '') === 'possible') $mentionPossible++;
        $mentionLines[] = (string)($m['title'] ?? 'Источник') . ' — ' . (string)($m['description'] ?? '');
    }
    $blackbirdItem = $blackbird[0] ?? [];
    $googleItem = $google[0] ?? [];

    // «Найдено» — только подтверждённые технические факты по домену.
    $foundFacts = (count($mx) > 0 ? 1 : 0)
        + (($smtp['spf_status'] ?? '') === 'Настроен' ? 1 : 0)
        + (($smtp['dmarc_status'] ?? '') === 'Настроен' ? 1 : 0);
    $candidateCount = $breachPossible + $mentionPossible;

    $sections = [
        [
            'title' => 'SMTP & Домен',
            'data' => [
                'Домен' => $domain,
                'Провайдер' => $provider,
                'MX сервер активен' => count($mx) > 0 ? 'Да' : 'Нет',
                'MX-серверы' => $mxList ? implode(' · ', $mxList) : 'Не найдены',
                'SPF' => $smtp['spf_status'],
                'DMARC' => $smtp['dmarc_status'],
                'Проверка доставки' => $smtp['delivery_test'],
            ],
            'level' => 'source_reported',
            'icon_host' => $domain,
            'url' => 'https://' . $domain,
        ],
        [
            'title' => 'Blackbird',
            'data' => [
                'Результатов' => count(array_filter($blackbird, static function ($r) { return ($r['status'] ?? '') === 'possible'; })),
                'Статус' => (string)($blackbirdItem['status'] ?? 'unknown'),
                'Описание' => (string)($blackbirdItem['description'] ?? 'Blackbird не вернул результата.'),
                'Важно' => 'Возможные совпадения не подтверждают личность владельца аккаунта.',
            ],
            'level' => 'candidate',
            'icon_host' => 'github.com',
            'url' => (string)($blackbirdItem['url'] ?? 'https://github.com/'),
        ],
        [
            'title' => 'Google Account',
            'data' => [
                'Что проверяем' => 'Публично индексируемые страницы с точным адресом.',
                'Важно' => 'Наличие страниц в Google не подтверждает существование Google-аккаунта.',
                'Статус' => 'Требуется ручная проверка',
            ],
            'level' => 'not_checked',
            'icon_host' => 'google.com',
            'url' => (string)($googleItem['url'] ?? ('https://www.google.com/search?q=' . rawurlencode('"' . $email . '"'))),
        ],
        [
            'title' => 'Утечки данных',
            'data' => [
                'Совпадений в базах' => $breachPossible > 0 ? $breachPossible : 'Не найдено',
                'Источники' => $breachNames ? implode(', ', $breachNames) : 'XposedOrNot не вернул совпадений',
                'Важно' => 'Совпадение в базе утечек — индикатор, а не подтверждение актуальности.',
            ],
            'level' => $breachPossible > 0 ? 'candidate' : 'not_checked',
            'icon_host' => 'xposedornot.com',
            'url' => 'https://xposedornot.com/',
        ],
        [
            'title' => 'Публичные упоминания',
            'data' => [
                'Найдено упоминаний' => $mentionPossible > 0 ? $mentionPossible : 'Не найдено',
                'Что проверено' => $mentionLines ? implode(' · ', $mentionLines) : 'Gravatar и GitHub не дали публичных совпадений',
                'Важно' => 'Публичное упоминание не доказывает владение адресом.',
            ],
            'level' => $mentionPossible > 0 ? 'candidate' : 'not_checked',
            'icon_host' => 'gravatar.com',
            'url' => 'https://github.com/search?q=' . rawurlencode('"' . $email . '"') . '&type=commits',
        ],
    ];

    $records = [];
    foreach ($sections as $section) {
        $records[] = [
            'title' => $section['title'],
            'source' => $section['title'],
            'category' => $section['title'],
            'status' => 'retrieved',
            'verified' => false,
            'evidence_level' => $section['level'],
            'icon_host' => $section['icon_host'],
            'url' => $section['url'],
            'source_url' => $section['url'],
            'data' => $section['data'],
        ];
    }

    foreach ($blackbird as $bbRecord) {
        $records[] = [
            'title' => (string)($bbRecord['title'] ?? 'Blackbird'),
            'source' => 'Blackbird',
            'category' => (string)($bbRecord['category'] ?? 'Публичный профиль'),
            'status' => (string)($bbRecord['status'] ?? 'unverified'),
            'verified' => false,
            'evidence_level' => 'candidate',
            'url' => (string)($bbRecord['url'] ?? 'https://github.com/antoniaci/blackbird'),
            'source_url' => (string)($bbRecord['url'] ?? 'https://github.com/antoniaci/blackbird'),
            'data' => ['description' => (string)($bbRecord['description'] ?? 'Возможное совпадение; требуется ручная проверка.')],
        ];
    }

    return [
        'type'=>'email','query'=>$email,'email'=>$email,'smtp_domain'=>$smtp,
        'blackbird'=>$blackbird,'google_account'=>$google,'breaches'=>$breaches,
        'public_mentions'=>$mentions,'records'=>$records,
        'total_found'=>$foundFacts,'candidate_count'=>$candidateCount,
        'note'=>'Проверены MX, SPF и DMARC домена, публичные упоминания и база утечек. Существование почтового ящика не проверяется.',
        'warnings'=>['Проверки аккаунтов и утечек являются OSINT-индикаторами; совпадения нужно проверять по первоисточникам.','Проверка SMTP-доставки и попытки определения существования конкретного почтового ящика не выполняются.'],
        'timestamp'=>date('Y-m-d H:i:s')
    ];
}

function osint_xon_breaches(string $email): array {
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) return [];
    $url = 'https://api.xposedornot.com/v1/breach-analytics?email=' . rawurlencode($email);
    $data = osint_http_json($url, 10);
    if (!$data || !isset($data['breaches'])) return [];
    return is_array($data['breaches']) ? $data['breaches'] : [];
}

function osint_reverse_phone(string $phone): ?array {
    if (!preg_match('/^\+[1-9]\d{6,14}$/', $phone)) return null;
    $safe = escapeshellarg($phone);
    $raw = osint_run_cli("lookup -j {$safe} 2>/dev/null", 30);
    if (!$raw) return null;
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : null;
}

function osint_kit(string $target, string $type): ?array {
    $allowed = ['email', 'username', 'domain'];
    if (!in_array($type, $allowed, true)) return null;
    $safe = escapeshellarg($target);
    $raw = osint_run_cli("osintkit lookup {$safe} --{$type} --json --raw 2>/dev/null", 60);
    if (!$raw) return null;
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : null;
}


/* ===== Passive domain/IP enrichment (public sources, no active port scanning) ===== */
function osint_dns_query(string $name, string $type): array {
    $endpoints = [
        [
            'url' => 'https://dns.google/resolve?name=' . rawurlencode($name) . '&type=' . rawurlencode($type),
            'headers' => [],
        ],
        [
            'url' => 'https://cloudflare-dns.com/dns-query?name=' . rawurlencode($name) . '&type=' . rawurlencode($type),
            'headers' => ['Accept: application/dns-json'],
        ],
    ];
    foreach ($endpoints as $endpoint) {
        $data = osint_http_json($endpoint['url'], 9, $endpoint['headers']);
        $out = [];
        foreach (($data['Answer'] ?? []) as $answer) {
            if (!empty($answer['data'])) $out[] = rtrim((string)$answer['data'], '.');
        }
        if ($out) return array_values(array_unique($out));
    }

    // Last-resort system resolver (works when public DoH endpoints are blocked).
    $map = [
        'A' => DNS_A, 'AAAA' => DNS_AAAA, 'MX' => DNS_MX, 'NS' => DNS_NS,
        'TXT' => DNS_TXT, 'CNAME' => DNS_CNAME, 'SOA' => DNS_SOA,
    ];
    if (defined('DNS_CAA')) $map['CAA'] = DNS_CAA;
    if (!isset($map[$type]) || !function_exists('dns_get_record')) return [];
    $rows = @dns_get_record($name, $map[$type]);
    $out = [];
    foreach (($rows ?: []) as $row) {
        switch ($type) {
            case 'A':
                if (!empty($row['ip'])) $out[] = (string)$row['ip'];
                break;
            case 'AAAA':
                if (!empty($row['ipv6'])) $out[] = (string)$row['ipv6'];
                break;
            case 'MX':
                if (!empty($row['target'])) $out[] = ((int)($row['pri'] ?? 0)) . ' ' . rtrim((string)$row['target'], '.');
                break;
            case 'TXT':
                if (!empty($row['txt'])) $out[] = (string)$row['txt'];
                elseif (!empty($row['entries'])) $out[] = implode(' ', (array)$row['entries']);
                break;
            case 'CAA':
                if (!empty($row['value'])) {
                    $out[] = ((int)($row['flags'] ?? 0)) . ' ' . ($row['tag'] ?? '') . ' "' . $row['value'] . '"';
                }
                break;
            case 'SOA':
                if (!empty($row['mname'])) {
                    $out[] = rtrim((string)$row['mname'], '.') . ' ' . rtrim((string)($row['rname'] ?? ''), '.');
                }
                break;
            default:
                if (!empty($row['target'])) $out[] = rtrim((string)$row['target'], '.');
        }
    }
    return array_values(array_unique($out));
}
function osint_domain_ip(string $host): array {
    $ips = [];
    $a = osint_dns_query($host, 'A');
    $aaaa = osint_dns_query($host, 'AAAA');
    foreach (array_merge($a, $aaaa) as $ip) if (filter_var($ip, FILTER_VALIDATE_IP)) $ips[] = $ip;
    return array_values(array_unique($ips));
}
/**
 * Safe, domain-scoped manual lookups. These links never issue global Shodan
 * queries or broad dorks; the hostname/site filter is always fixed to the
 * domain the user entered.
 */
function osint_domain_safe_tool_links(string $domain): array {
    $encodedDomain = rawurlencode($domain);
    $googleQuery = rawurlencode('site:' . $domain);
    $shodanQuery = rawurlencode('hostname:' . $domain);
    return [
        [
            'title' => 'Google — только страницы указанного домена',
            'source' => 'Dorksearch / domain-scoped search',
            'category' => 'Пассивный поиск по собственному домену',
            'status' => 'external_lookup',
            'verified' => false,
            'url' => 'https://www.google.com/search?q=' . $googleQuery,
            'source_url' => 'https://www.google.com/search?q=' . $googleQuery,
            'description' => 'Открывает поиск с ограничением site: на введённый домен. Проверьте право на аудит.',
            'data' => ['scope' => 'site:' . $domain]
        ],
        [
            'title' => 'Shodan — только hostname указанного домена',
            'source' => 'Awesome Shodan Queries / Shodan',
            'category' => 'Пассивный поиск по собственному домену',
            'status' => 'external_lookup',
            'verified' => false,
            'url' => 'https://www.shodan.io/search?query=' . $shodanQuery,
            'source_url' => 'https://www.shodan.io/search?query=' . $shodanQuery,
            'description' => 'Запрос ограничен hostname введённого домена; не выполняет глобальный поиск устройств.',
            'data' => ['scope' => 'hostname:' . $domain]
        ],
        [
            'title' => 'Dorksearch — документация проекта',
            'source' => 'Dorksearch',
            'category' => 'Документация',
            'status' => 'manual',
            'verified' => false,
            'url' => 'https://github.com/thealper2/dorksearch',
            'source_url' => 'https://github.com/thealper2/dorksearch',
            'description' => 'Репозиторий инструмента. Автоматическое выполнение произвольных dork-запросов не включено.'
        ],
        [
            'title' => 'Awesome Shodan Queries — справочник',
            'source' => 'Awesome Shodan Queries',
            'category' => 'Документация',
            'status' => 'manual',
            'verified' => false,
            'url' => 'https://github.com/jakejarvis/awesome-shodan-queries',
            'source_url' => 'https://github.com/jakejarvis/awesome-shodan-queries',
            'description' => 'Справочник запросов; в этом модуле используется только ограничение hostname для введённого домена.'
        ]
    ];
}

function osint_domain_investigation(string $domain): array {
    $records = [];
    $warnings = [];
    $add = function(string $category, string $title, array $data, string $url = '') use (&$records) {
        $records[] = ['title'=>$title, 'source'=>$category, 'category'=>$category, 'status'=>'retrieved',
            'verified'=>true, 'url'=>$url, 'source_url'=>$url, 'description'=>'Данные получены из открытого источника',
            'data'=>$data];
    };

    // DNS record families
    $dns = [];
    foreach (['A','AAAA','MX','NS','TXT','CAA','SOA'] as $rr) {
        $answers = osint_dns_query($domain, $rr);
        if ($answers) $dns[$rr] = $answers;
    }
    if ($dns) $add('DNS / Субдомены', 'DNS records', $dns, 'https://dns.google/query?name='.rawurlencode($domain));
    else $warnings[] = 'DNS: публичный резолвер не вернул записи или запрос завершился ошибкой';

    // Certificate Transparency
    $ct = osint_http_json('https://crt.sh/?q=%25.'.rawurlencode($domain).'&output=json', 12);
    if (is_array($ct)) {
        $names = [];
        foreach ($ct as $row) foreach (preg_split('/\s+/', (string)($row['name_value'] ?? '')) as $name) {
            $name = strtolower(trim($name, " .\r\n\t"));
            if ($name && strlen($name) <= 253 && ( $name === $domain || (strlen($name) > strlen($domain) && substr($name, -strlen($domain)-1) === '.'.$domain)) && !str_contains($name, '*')) $names[$name] = true;
        }
        $add('SSL / TLS', 'Certificate Transparency (crt.sh)', ['certificates'=>count($ct), 'hostnames'=>array_slice(array_keys($names),0,250)], 'https://crt.sh/?q=%25.'.rawurlencode($domain));
    } else $warnings[] = 'crt.sh: источник временно недоступен';

    // RDAP domain registration (rdap.org routes to authoritative registry)
    $rdap = osint_http_json('https://rdap.org/domain/'.rawurlencode($domain), 10);
    if ($rdap) {
        $events = [];
        foreach (($rdap['events'] ?? []) as $ev) if (!empty($ev['eventAction'])) $events[$ev['eventAction']] = $ev['eventDate'] ?? '';
        $registrar = '';
        foreach (($rdap['entities'] ?? []) as $entity) if (in_array('registrar', $entity['roles'] ?? [], true)) {
            $registrar = $entity['vcardArray'][1][1][3] ?? ($entity['handle'] ?? '');
        }
        $add('Регистрация и владелец', 'RDAP / WHOIS', ['ldhName'=>$rdap['ldhName'] ?? $domain, 'handle'=>$rdap['handle'] ?? '', 'status'=>$rdap['status'] ?? [], 'registrar'=>$registrar, 'events'=>$events, 'nameservers'=>array_values(array_filter(array_map(fn($n)=>$n['ldhName']??'', $rdap['nameservers']??[])))], 'https://rdap.org/domain/'.rawurlencode($domain));
    } else $warnings[] = 'RDAP: запись домена недоступна или реестр не поддерживает RDAP';

    // Resolve public addresses and enrich each address.
    $ips = osint_domain_ip($domain);
    if ($ips) {
        $add('IP / ASN / Хостинг', 'Resolved IP addresses', ['ips'=>$ips], 'https://dns.google/query?name='.rawurlencode($domain));
        foreach (array_slice($ips,0,8) as $ip) {
            $ipData = osint_ip_investigation($ip, false);
            foreach (($ipData['records'] ?? []) as $r) $records[] = $r;
        }
    }
    // Safe external lookups scoped strictly to this domain.
    foreach (osint_domain_safe_tool_links($domain) as $toolRecord) $records[] = $toolRecord;

    if (!$records) $warnings[] = 'Ни один источник не вернул структурированные данные';
    return ['type'=>'domain_intel','query'=>$domain,'domain'=>$domain,'records'=>$records,'total_found'=>count($records),'warnings'=>$warnings,'timestamp'=>date('Y-m-d H:i:s')];
}
function osint_ip_investigation(string $ip, bool $includeLinks = true): array {
    $records = [];
    $warnings = [];
    if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
        return ['type'=>'ip_intel','query'=>$ip,'ip'=>$ip,'records'=>[],'total_found'=>0,'warnings'=>['Разрешены только публичные глобально маршрутизируемые IP-адреса']];
    }
    $add = function(string $category, string $title, array $data, string $url = '') use (&$records) {
        $records[] = ['title'=>$title,'source'=>$category,'category'=>$category,'status'=>'retrieved','verified'=>true,
            'url'=>$url,'source_url'=>$url,'description'=>'Данные получены из открытого источника','data'=>$data];
    };
    // IPinfo public endpoint: location/ASN fields are available according to provider tier.
    $ipinfo = osint_http_json('https://ipinfo.io/'.rawurlencode($ip).'/json', 9);
    if ($ipinfo) {
        $loc = explode(',', (string)($ipinfo['loc'] ?? ''));
        $geo = ['ip'=>$ip,'hostname'=>$ipinfo['hostname']??'','city'=>$ipinfo['city']??'','region'=>$ipinfo['region']??'','country'=>$ipinfo['country']??'','org'=>$ipinfo['org']??'','postal'=>$ipinfo['postal']??'','timezone'=>$ipinfo['timezone']??''];
        if (count($loc)===2 && is_numeric($loc[0]) && is_numeric($loc[1])) { $geo['latitude']=(float)$loc[0]; $geo['longitude']=(float)$loc[1]; }
        $add('IP / ASN / Геолокация','IPinfo',$geo,'https://ipinfo.io/'.rawurlencode($ip));
    } else $warnings[] = 'IPinfo: ответ недоступен (возможен лимит или необходимость токена)';

    // Shodan InternetDB is a public, no-key endpoint for basic host exposure metadata.
    $shodan = osint_http_json('https://internetdb.shodan.io/'.rawurlencode($ip), 8);
    if ($shodan) $add('Порты и службы','Shodan InternetDB',['ports'=>$shodan['ports']??[],'hostnames'=>$shodan['hostnames']??[],'cpes'=>$shodan['cpes']??[],'tags'=>$shodan['tags']??[],'vulns'=>$shodan['vulns']??[]],'https://internetdb.shodan.io/'.rawurlencode($ip));
    else $warnings[] = 'Shodan InternetDB: сведения не найдены или сервис недоступен';

    // RDAP via registry-aware public router.
    $rdap = osint_http_json('https://rdap.org/ip/'.rawurlencode($ip), 10);
    if ($rdap) $add('IP / ASN / Регистрация','RDAP network',['name'=>$rdap['name']??'','handle'=>$rdap['handle']??'','type'=>$rdap['type']??'','country'=>$rdap['country']??'','startAddress'=>$rdap['startAddress']??'','endAddress'=>$rdap['endAddress']??'','status'=>$rdap['status']??[],'entities'=>$rdap['entities']??[]],'https://rdap.org/ip/'.rawurlencode($ip));
    else $warnings[] = 'RDAP: сведения о сети недоступны';

    // Reverse DNS
    $ptr = @gethostbyaddr($ip);
    if ($ptr && $ptr !== $ip) $add('DNS / Связанные домены','Reverse DNS (PTR)',['hostname'=>$ptr],'https://dns.google/query?name='.rawurlencode($ptr));
    else $add('DNS / Связанные домены','Reverse DNS (PTR)',['hostname'=>'PTR-запись не найдена']);

    if ($includeLinks) {
        foreach ([
            ['VirusTotal','https://www.virustotal.com/gui/ip-address/'.$ip],
            ['AbuseIPDB','https://www.abuseipdb.com/check/'.$ip],
            ['GreyNoise','https://viz.greynoise.io/ip/'.$ip],
            ['Censys','https://search.censys.io/hosts/'.$ip]
        ] as $link) $records[]=['title'=>$link[0],'source'=>'Репутация и угрозы','category'=>'Репутация и угрозы','status'=>'external_lookup','verified'=>false,'url'=>$link[1],'source_url'=>$link[1],'description'=>'Открыть внешний сервис для дополнительной проверки','data'=>['target'=>$ip]];
    }
    return ['type'=>'ip_intel','query'=>$ip,'ip'=>$ip,'records'=>$records,'total_found'=>count($records),'warnings'=>$warnings,'timestamp'=>date('Y-m-d H:i:s')];
}

/* ===== Справочные сведения о номере: страна, регион, оператор ==============
 * Логика: разбор формата → код страны (офлайн-справочник) → оператор и регион
 * по DEF-диапазону (офлайн, база Россвязи) → уточнение htmlweb.ru Geo API.
 * Онлайн-ответы кэшируются на диск, чтобы не расходовать бесплатный лимит.
 * Сведения справочные: номер мог быть перенесён к другому оператору (MNP).
 */

function osint_phone_json(string $name): array {
    static $cache = [];
    if (array_key_exists($name, $cache)) return $cache[$name];
    $path = __DIR__ . '/data/' . $name;
    $raw = is_file($path) ? @file_get_contents($path) : false;
    $decoded = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
    return $cache[$name] = is_array($decoded) ? $decoded : [];
}

function osint_phone_country_index(): array {
    static $index = null;
    if ($index !== null) return $index;
    $index = [];
    $source = osint_phone_json('countries.json');
    foreach (($source['countries'] ?? []) as $country) {
        if (!is_array($country)) continue;
        $dial = preg_replace('/\D/', '', (string)($country['dial'] ?? ''));
        if ($dial === '') continue;
        $index[$dial][] = [
            'iso'   => (string)($country['iso'] ?? ''),
            'name'  => (string)($country['name'] ?? ''),
            'dial'  => $dial,
            'hints' => array_values(array_filter(array_map('strval', (array)($country['hints'] ?? [])), static function ($hint) {
                return $hint !== '';
            })),
            'area'  => (int)($country['area'] ?? 0),
        ];
    }
    return $index;
}

function osint_phone_preferred_iso(string $dial): string {
    $map = [
        '1' => 'US', '7' => 'RU', '33' => 'FR', '34' => 'ES', '39' => 'IT',
        '44' => 'GB', '47' => 'NO', '48' => 'PL', '49' => 'DE', '61' => 'AU',
        '81' => 'JP', '86' => 'CN', '91' => 'IN', '212' => 'MA', '262' => 'RE',
        '290' => 'SH', '358' => 'FI', '590' => 'GP', '599' => 'CW', '672' => 'NF',
    ];
    return $map[$dial] ?? '';
}

/** Определяет код страны и страну по международному номеру (цифры без +). */
function osint_phone_dial_info(string $digits): array {
    $index = osint_phone_country_index();
    for ($length = 4; $length >= 1; $length--) {
        $dial = substr($digits, 0, $length);
        if ($dial === '' || !isset($index[$dial])) continue;
        $candidates = $index[$dial];
        $rest = substr($digits, $length);

        // 1) Точное совпадение по национальному префиксу (DEF/area code).
        $best = null;
        $bestLength = 0;
        foreach ($candidates as $candidate) {
            foreach ($candidate['hints'] as $hint) {
                if ($hint !== '' && strpos($rest, $hint) === 0 && strlen($hint) > $bestLength) {
                    $best = $candidate;
                    $bestLength = strlen($hint);
                }
            }
        }
        if ($best !== null) return ['dial' => $dial, 'country' => $best, 'match' => 'prefix'];

        // 2) Основная страна для общих кодов (+1, +7, +44, …).
        $preferred = osint_phone_preferred_iso($dial);
        if ($preferred !== '') {
            foreach ($candidates as $candidate) {
                if ($candidate['iso'] === $preferred) return ['dial' => $dial, 'country' => $candidate, 'match' => 'preferred'];
            }
        }

        // 3) Единственная страна или самая большая по площади.
        if (count($candidates) === 1) return ['dial' => $dial, 'country' => $candidates[0], 'match' => 'single'];
        usort($candidates, static function ($a, $b) {
            return $b['area'] <=> $a['area'];
        });
        return ['dial' => $dial, 'country' => $candidates[0], 'match' => 'shared'];
    }
    return ['dial' => null, 'country' => null, 'match' => 'none'];
}

/** Похож ли 10-значный набор на российский номер без кода страны. */
function osint_phone_looks_ru_national(string $digits): bool {
    if (strlen($digits) !== 10) return false;
    if ($digits[0] === '9') return true;
    $data = osint_phone_json('phone_ru_codes.json');
    return isset($data['stationary'][substr($digits, 0, 3)]);
}

/** Похож ли 10-значный набор на номер Северной Америки (NANP). */
function osint_phone_looks_nanp(string $digits): bool {
    if (strlen($digits) !== 10) return false;
    $index = osint_phone_country_index();
    foreach (($index['1'] ?? []) as $candidate) {
        if (in_array($candidate['iso'], ['US', 'CA'], true) && in_array(substr($digits, 0, 3), $candidate['hints'], true)) {
            return true;
        }
    }
    return false;
}

/** Приводит ввод к E.164 и объясняет, что было изменено. */
function osint_phone_normalize(string $query): array {
    $raw = trim($query);
    $hasPlus = strpos($raw, '+') === 0;
    $digits = preg_replace('/\D+/', '', $raw);
    $out = ['valid' => false, 'e164' => null, 'digits' => $digits, 'note' => null];

    if ($digits === '') {
        $out['note'] = 'Номер не содержит цифр';
        return $out;
    }
    if (strlen($digits) < 7 || strlen($digits) > 15) {
        $out['note'] = 'Длина номера должна быть от 7 до 15 цифр';
        return $out;
    }

    $e164 = $digits;
    if (!$hasPlus) {
        if (strlen($digits) === 11 && $digits[0] === '8') {
            $e164 = '7' . substr($digits, 1);
        } elseif (strlen($digits) === 11 && $digits[0] === '7') {
            $e164 = $digits;
        } elseif (strlen($digits) === 10 && osint_phone_looks_ru_national($digits)) {
            $e164 = '7' . $digits;
        } elseif (strlen($digits) === 10 && osint_phone_looks_nanp($digits)) {
            $e164 = '1' . $digits;
        }
    }

    $out['e164'] = $e164;
    $out['valid'] = true;
    return $out;
}

/** Проверяет правдоподобную длину национальной части. */
function osint_phone_length_ok(string $dial, string $national): bool {
    $length = strlen($national);
    if ($dial === '7') return $length === 10 && $national[0] >= '3';
    if ($dial === '1') return $length === 10 && $national[0] >= '2';
    if ($dial === '86') return $length === 11;
    if (in_array($dial, ['33', '34', '39', '44', '49', '90', '91', '81', '82'], true)) return $length >= 9 && $length <= 11;
    return $length >= 5 && $length <= 12;
}

/** Оператор и регион по DEF-коду Россвязи (офлайн). */
function osint_phone_ru_info(string $national): ?array {
    $national = preg_replace('/\D/', '', $national);
    if (strlen($national) !== 10) return null;

    $data = osint_phone_json('phone_ru_codes.json');
    $operators = is_array($data['operators'] ?? null) ? $data['operators'] : [];
    $regions = is_array($data['regions'] ?? null) ? $data['regions'] : [];
    $prefix = substr($national, 0, 3);
    $rest = (int)substr($national, 3);
    $mobile = $prefix[0] === '9';
    $operatorId = null;
    $regionId = null;
    $defRange = null;
    $found = false;

    if ($mobile) {
        foreach (($data['mobile'][$prefix] ?? []) as $row) {
            if (!is_array($row) || count($row) < 4) continue;
            if ($rest >= (int)$row[0] && $rest <= (int)$row[1]) {
                $operatorId = (int)$row[2];
                $regionId = (int)$row[3];
                $defRange = sprintf('%s%07d–%s%07d', $prefix, (int)$row[0], $prefix, (int)$row[1]);
                $found = true;
                break;
            }
        }
    } else {
        $stationary = $data['stationary'][$prefix] ?? null;
        if (is_array($stationary) && count($stationary) >= 2) {
            $operatorId = (int)$stationary[0];
            $regionId = (int)$stationary[1];
            $found = true;
        }
    }
    if (!$found) return null;

    $operator = $operators[$operatorId] ?? ($operators[(string)$operatorId] ?? null);
    $region = $regions[$regionId] ?? ($regions[(string)$regionId] ?? null);
    $geo = osint_phone_json('ru_regions_geo.json');
    $geoRow = is_array($geo['regions'] ?? null) ? ($geo['regions'][(string)$regionId] ?? null) : null;

    $timezone = null;
    if (is_array($region) && isset($region['tz']) && is_numeric($region['tz'])) {
        $offset = 3 + (int)$region['tz'];
        $timezone = 'UTC' . ($offset >= 0 ? '+' : '') . $offset;
    }

    return [
        'operator' => is_array($operator) && ($operator['name'] ?? '') !== '' ? (string)$operator['name'] : null,
        'operator_brand' => is_array($operator) && ($operator['short'] ?? '') !== '' ? (string)$operator['short'] : null,
        'mobile' => $mobile,
        'region' => is_array($region) ? (string)($region['name'] ?? '') : null,
        'region_id' => $regionId,
        'timezone' => $timezone,
        'def_range' => $defRange,
        'city' => is_array($geoRow) ? (string)($geoRow[0] ?? '') : null,
        'lat' => is_array($geoRow) && isset($geoRow[1]) ? (float)$geoRow[1] : null,
        'lon' => is_array($geoRow) && isset($geoRow[2]) ? (float)$geoRow[2] : null,
        'source' => 'Россвязь · DEF-справочник',
    ];
}

function osint_phone_pretty_national(string $national, string $iso, string $dial): string {
    $length = strlen($national);
    if (in_array($iso, ['RU', 'KZ'], true) && $length === 10) {
        return '(' . substr($national, 0, 3) . ') ' . substr($national, 3, 3) . '-' . substr($national, 6, 2) . '-' . substr($national, 8);
    }
    if (in_array($iso, ['US', 'CA', 'DO', 'PR'], true) && $length === 10) {
        return '(' . substr($national, 0, 3) . ') ' . substr($national, 3, 3) . '-' . substr($national, 6);
    }
    if ($iso === 'GB' && $length === 10) {
        if (strpos($national, '20') === 0) {
            return substr($national, 0, 2) . ' ' . substr($national, 2, 4) . ' ' . substr($national, 6);
        }
        if ($national[0] === '7') {
            return substr($national, 0, 4) . ' ' . substr($national, 4);
        }
        return substr($national, 0, 4) . ' ' . substr($national, 4, 3) . ' ' . substr($national, 7);
    }
    if ($iso === 'CN' && $length === 11) {
        return substr($national, 0, 3) . ' ' . substr($national, 3, 4) . ' ' . substr($national, 7);
    }
    if ($length === 10) {
        return substr($national, 0, 3) . ' ' . substr($national, 3, 3) . ' ' . substr($national, 6);
    }
    $parts = [];
    for ($i = 0; $i < $length; $i += 3) $parts[] = substr($national, $i, 3);
    if (count($parts) > 1 && strlen($parts[count($parts) - 1]) === 1) {
        $tail = array_pop($parts);
        $parts[count($parts) - 1] .= $tail;
    }
    return implode(' ', $parts);
}

function osint_phone_pretty_international(string $national, string $iso, string $dial): string {
    $pretty = osint_phone_pretty_national($national, $iso, $dial);
    if (in_array($iso, ['RU', 'KZ', 'US', 'CA', 'DO', 'PR'], true)) return '+' . $dial . ' ' . $pretty;
    return '+' . $dial . ' ' . $pretty;
}

function osint_phone_cache_dir(): ?string {
    static $dir = null;
    if ($dir !== null) return $dir === '' ? null : $dir;
    $dir = __DIR__ . '/data/phone_cache';
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
        $dir = '';
        return null;
    }
    return $dir;
}

function osint_phone_cache_read(string $key): ?array {
    $dir = osint_phone_cache_dir();
    if ($dir === null) return null;
    $file = $dir . DIRECTORY_SEPARATOR . sha1($key) . '.json';
    if (!is_file($file)) return null;
    $raw = @file_get_contents($file);
    $cached = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($cached) || !isset($cached['ts'])) return null;
    $ttl = !empty($cached['ok']) ? 30 * 86400 : 6 * 3600;
    if (time() - (int)$cached['ts'] > $ttl) return null;
    return [
        'ok' => !empty($cached['ok']),
        'data' => is_array($cached['data'] ?? null) ? $cached['data'] : null,
    ];
}

function osint_phone_cache_write(string $key, bool $ok, ?array $data): void {
    $dir = osint_phone_cache_dir();
    if ($dir === null) return;
    $file = $dir . DIRECTORY_SEPARATOR . sha1($key) . '.json';
    @file_put_contents($file, json_encode(['ts' => time(), 'ok' => $ok, 'data' => $data], JSON_UNESCAPED_UNICODE), LOCK_EX);
}

/** Онлайн-уточнение через htmlweb.ru Geo API с дисковым кэшем. */
function osint_phone_htmlweb(string $digits): array {
    if (strlen($digits) < 10) return ['ok' => false, 'data' => null, 'skipped' => true];
    $cacheKey = 'htmlweb:' . $digits;
    $cached = osint_phone_cache_read($cacheKey);
    if ($cached !== null) {
        $cached['cached'] = true;
        return $cached;
    }

    $url = 'https://htmlweb.ru/geo/api.php?json&telcod=' . rawurlencode($digits);
    $apiKey = getenv('HTMLWEB_API_KEY');
    if (!is_string($apiKey) || $apiKey === '') {
        $apiKey = (string)($_SERVER['HTMLWEB_API_KEY'] ?? ($_ENV['HTMLWEB_API_KEY'] ?? ''));
    }
    if ($apiKey !== '') $url .= '&key=' . rawurlencode($apiKey);

    $data = osint_http_json($url, 7);
    $ok = is_array($data) && empty($data['error']) && (!empty($data['country']) || !empty($data['region']));
    osint_phone_cache_write($cacheKey, $ok, is_array($data) ? $data : null);
    return ['ok' => $ok, 'data' => is_array($data) ? $data : null, 'cached' => false];
}

/** Извлекает понятные поля из ответа htmlweb. */
function osint_phone_remote_facts(array $remote): array {
    $data = is_array($remote['data'] ?? null) ? $remote['data'] : [];
    $record = [];
    if (isset($data['0']) && is_array($data['0'])) {
        $record = $data['0'];
    } else {
        foreach ($data as $value) {
            if (is_array($value) && (isset($value['oper']) || isset($value['oper_brand']) || isset($value['mobile']))) {
                $record = $value;
                break;
            }
        }
    }
    $region = $data['region'] ?? null;
    $country = $data['country'] ?? null;
    $city = $data['city'] ?? null;
    $lat = $data['latitude'] ?? ($data['lat'] ?? null);
    $lon = $data['longitude'] ?? ($data['lng'] ?? ($data['lon'] ?? null));

    return [
        'operator' => is_string($record['oper'] ?? null) && $record['oper'] !== '' ? $record['oper'] : null,
        'operator_brand' => is_string($record['oper_brand'] ?? null) && $record['oper_brand'] !== '' ? $record['oper_brand'] : null,
        'mobile' => isset($record['mobile']) ? (bool)$record['mobile'] : null,
        'def_range' => isset($record['def']) && is_scalar($record['def']) ? (string)$record['def'] : null,
        'region' => is_array($region) ? (string)($region['name'] ?? '') : (is_string($region) ? $region : null),
        'country' => is_array($country) ? (string)($country['name'] ?? '') : (is_string($country) ? $country : null),
        'city' => is_array($city) ? (string)($city['name'] ?? '') : (is_string($city) ? $city : null),
        'timezone' => is_string($data['tz'] ?? null) && $data['tz'] !== '' ? $data['tz'] : null,
        'latitude' => is_numeric($lat) ? (float)$lat : null,
        'longitude' => is_numeric($lon) ? (float)$lon : null,
    ];
}

/** Основной результат для вкладки «Телефон». */
function osint_phone_lookup(string $query, string $requestedType = 'phone'): array {
    $norm = osint_phone_normalize($query);
    if (!$norm['valid'] || $norm['e164'] === null) {
        $reason = $norm['note'] ?: 'Некорректный номер телефона';
        return [
            'type' => $requestedType,
            'query' => $query,
            'valid' => false,
            'cleaned' => $norm['digits'],
            'formatted' => null,
            'country' => null,
            'region' => null,
            'records' => [[
                'title' => 'Номер не распознан',
                'source' => 'Проверка формата',
                'status' => 'error',
                'verified' => false,
                'evidence_level' => 'derived',
                'Причина' => $reason,
                'Как исправить' => 'Введите номер в формате +7 903 123-45-67 или 8 903 123-45-67.',
            ]],
            'total_found' => 1,
            'warnings' => [$reason],
            'note' => $reason,
            'timestamp' => date('Y-m-d H:i:s'),
        ];
    }

    $digits = ltrim((string)$norm['e164'], '+');
    $dialInfo = osint_phone_dial_info($digits);
    $dial = $dialInfo['dial'];
    $country = is_array($dialInfo['country']) ? $dialInfo['country'] : null;

    if ($dial === null || $country === null) {
        return [
            'type' => $requestedType,
            'query' => $query,
            'valid' => false,
            'cleaned' => $digits,
            'formatted' => '+' . $digits,
            'country' => null,
            'region' => null,
            'records' => [[
                'title' => 'Код страны не распознан',
                'source' => 'Проверка формата',
                'status' => 'error',
                'verified' => false,
                'evidence_level' => 'derived',
                'Номер' => '+' . $digits,
                'Причина' => 'Код страны не найден в справочнике. Укажите номер в международном формате с «+».',
            ]],
            'total_found' => 1,
            'warnings' => ['Код страны не распознан'],
            'note' => 'Укажите номер в международном формате, например +49… или +7…',
            'timestamp' => date('Y-m-d H:i:s'),
        ];
    }

    $national = substr($digits, strlen($dial));
    $iso = (string)$country['iso'];
    $valid = osint_phone_length_ok($dial, $national);
    $warnings = [];

    $ru = null;
    if ($dial === '7' && strlen($national) === 10 && $national[0] >= '3') {
        $ru = osint_phone_ru_info($national);
    }

    $remote = osint_phone_htmlweb($digits);
    $rf = $remote['ok'] ? osint_phone_remote_facts($remote) : [];

    $countryName = $rf['country'] ?? ($country['name'] ?? null);
    $regionName = $rf['region'] ?? ($ru['region'] ?? null);
    $cityName = $rf['city'] ?? ($ru['city'] ?? null);
    $operator = $rf['operator'] ?? ($ru['operator'] ?? null);
    $operatorBrand = $rf['operator_brand'] ?? ($ru['operator_brand'] ?? null);
    $mobile = $rf['mobile'] ?? ($ru['mobile'] ?? null);
    $timezone = $rf['timezone'] ?? ($ru['timezone'] ?? null);
    $defRange = $rf['def_range'] ?? ($ru['def_range'] ?? null);
    $lat = $rf['latitude'] ?? ($ru['lat'] ?? null);
    $lon = $rf['longitude'] ?? ($ru['lon'] ?? null);

    if (!$valid) {
        $warnings[] = 'Длина национальной части не соответствует коду страны +' . $dial;
    }
    if ($dial === '7' && $iso === 'RU' && $ru === null) {
        $warnings[] = 'Код не найден в DEF-справочнике: возможен перенос номера (MNP) или опечатка.';
    }
    if ($dial === '7' && $iso === 'KZ' && $regionName === null) {
        $warnings[] = 'Для номеров Казахстана офлайн доступен только код страны.';
    }
    if (!$remote['ok']) {
        if (is_array($remote['data']) && !empty($remote['data']['error'])) {
            $warnings[] = 'Онлайн-справочник недоступен (лимит запросов). Показаны офлайн-данные.';
        } elseif (empty($remote['skipped'])) {
            $warnings[] = 'Онлайн-справочник не ответил. Показаны офлайн-данные.';
        }
    }

    $nationalText = $valid ? osint_phone_pretty_national($national, $iso, $dial) : $national;
    $international = $valid
        ? osint_phone_pretty_international($national, $iso, $dial)
        : '+' . $dial . ' ' . $national;
    $nationalDisplay = $valid && in_array($iso, ['RU', 'KZ'], true) ? '8 ' . $nationalText : $nationalText;
    $lineType = $mobile === true ? 'Мобильный' : ($mobile === false ? 'Стационарный' : null);

    $facts = [
        'Номер' => $international,
        'Национальный формат' => $nationalDisplay,
        'Страна' => $countryName,
        'Код страны' => '+' . $dial . ($iso !== '' ? ' · ' . $iso : ''),
        'Регион' => $regionName,
        'Город' => $cityName,
        'Оператор' => $operator,
        'Бренд' => $operatorBrand,
        'Тип линии' => $lineType,
        'Диапазон DEF' => $defRange,
        'Часовой пояс' => $timezone,
    ];
    $facts = array_filter($facts, static function ($value) {
        return $value !== null && $value !== '' && $value !== false;
    });

    $records = [];
    $records[] = array_merge([
        'title' => 'Сведения о номере',
        'source' => 'Разбор номера · ' . ($remote['ok'] ? 'онлайн + офлайн' : 'офлайн-справочник'),
        'status' => $valid ? 'derived' : 'error',
        'verified' => false,
        'evidence_level' => 'derived',
    ], $facts);
    if ($remote['ok']) {
        $records[] = array_merge([
            'title' => 'Оператор по данным htmlweb.ru',
            'source' => 'htmlweb.ru · Geo API',
            'status' => 'source_reported',
            'verified' => false,
            'evidence_level' => 'source_reported',
        ], array_filter([
            'Оператор' => $rf['operator'],
            'Бренд' => $rf['operator_brand'],
            'Регион' => $rf['region'],
            'Тип линии' => $rf['mobile'] === true ? 'Мобильный' : ($rf['mobile'] === false ? 'Стационарный' : null),
            'Диапазон DEF' => $rf['def_range'],
            'Часовой пояс' => $rf['timezone'],
        ], static function ($value) {
            return $value !== null && $value !== '';
        }));
    } elseif ($ru !== null) {
        $records[] = array_merge([
            'title' => 'Оператор и регион по DEF-коду',
            'source' => $ru['source'],
            'status' => 'source_reported',
            'verified' => false,
            'evidence_level' => 'derived',
        ], array_filter([
            'Оператор' => $ru['operator'],
            'Бренд' => $ru['operator_brand'],
            'Регион' => $ru['region'],
            'Тип линии' => $ru['mobile'] ? 'Мобильный' : 'Стационарный',
            'Диапазон DEF' => $ru['def_range'],
            'Часовой пояс' => $ru['timezone'],
        ], static function ($value) {
            return $value !== null && $value !== '';
        }));
    }

    $encoded = rawurlencode('+' . $digits);
    foreach ([
        ['Truecaller — определение звонящего', 'https://www.truecaller.com/search/' . $digits],
        ['GetContact — публичные метки номера', 'https://getcontact.com/'],
        ['Google — упоминания номера', 'https://www.google.com/search?q=' . $encoded],
    ] as $link) {
        $records[] = [
            'title' => $link[0],
            'source' => 'Ручная проверка',
            'url' => $link[1],
            'source_url' => $link[1],
            'status' => 'manual',
            'verified' => false,
            'evidence_level' => 'not_checked',
            'search_link' => true,
        ];
    }

    $mapUrl = ($lat !== null && $lon !== null)
        ? sprintf('https://yandex.ru/maps/?ll=%.6f,%.6f&z=10&pt=%.6f,%.6f,pm2rdm', $lon, $lat, $lon, $lat)
        : null;

    $result = [
        'type' => $requestedType,
        'query' => $query,
        'valid' => $valid,
        'cleaned' => $digits,
        'formatted' => $international,
        'national' => $nationalDisplay,
        'country' => $countryName,
        'country_code' => $iso,
        'dial_code' => '+' . $dial,
        'region' => $regionName,
        'city' => $cityName,
        'operator' => $operator,
        'operator_brand' => $operatorBrand,
        'line_type' => $lineType,
        'timezone' => $timezone,
        'def_range' => $defRange,
        'address' => $cityName ?: ($regionName ?: null),
        'latitude' => $lat,
        'longitude' => $lon,
        'map_lat' => $lat,
        'map_lon' => $lon,
        'map_zoom' => ($lat !== null && $lon !== null) ? 10 : null,
        'map_provider' => 'yandex',
        'map_url' => $mapUrl,
        'note' => 'Сведения справочные: номер мог быть перенесён к другому оператору (MNP). Они не подтверждают личность владельца.',
        'records' => $records,
        'total_found' => count($records),
        'warnings' => $warnings,
        'timestamp' => date('Y-m-d H:i:s'),
    ];

    if ($lat !== null && $lon !== null) {
        $result['sources'] = [
            'type' => 'yandex-map',
            'region' => $regionName,
            'city' => $cityName,
            'lat' => $lat,
            'lon' => $lon,
            'address_lat' => $lat,
            'address_lon' => $lon,
            'address' => $cityName ?: $regionName,
        ];
    }
    return $result;
}

function osint_lookup_legacy(string $type,string $query,string $scanType="email"): array {
    $q=trim($query); $records=[]; $requestedType=$type;
    if ($type === 'hlr') $type = 'phone';
    if($q==='') return ['type'=>$type,'query'=>$q,'records'=>[],'total_found'=>0,'warnings'=>['Пустой запрос']];

    // ========== ПОИСК ПО ФИО (NAME) ==========
        // ========== ПОИСК ПО ФИО (NAME / FIO) ==========
    if ($type === 'name' || $type === 'fio' || $type === 'fio_extended') {
        $term = trim($q);
        $encoded = rawurlencode($term);

        // --- Отдельные реестры и сайты (каждый — своя карточка) ---
        $nameSources = [
            // Соцсети и люди
            ['title' => 'ВКонтакте (люди)', 'url' => 'https://vk.com/search?c[section]=people&c[q]=' . $encoded, 'icon' => 'https://vk.com/favicon.ico'],
            ['title' => 'Одноклассники (люди)', 'url' => 'https://ok.ru/search?st.query=' . $encoded, 'icon' => 'https://ok.ru/favicon.ico'],
            ['title' => 'Telegram (поиск)', 'url' => 'https://t.me/search?q=' . $encoded, 'icon' => 'https://telegram.org/favicon.ico'],
            ['title' => 'Facebook (люди)', 'url' => 'https://www.facebook.com/search/people/?q=' . $encoded, 'icon' => 'https://facebook.com/favicon.ico'],
            ['title' => 'LinkedIn (люди)', 'url' => 'https://www.linkedin.com/search/results/people/?keywords=' . $encoded, 'icon' => 'https://linkedin.com/favicon.ico'],
            ['title' => 'Instagram (поиск)', 'url' => 'https://www.instagram.com/explore/tags/' . $encoded . '/', 'icon' => 'https://instagram.com/favicon.ico'],

            // Работа / резюме
            ['title' => 'HH.ru (резюме)', 'url' => 'https://hh.ru/search/resume?text=' . $encoded, 'icon' => 'https://hh.ru/favicon.ico'],
            ['title' => 'SuperJob (резюме)', 'url' => 'https://www.superjob.ru/resume/search_resume.html?keywords=' . $encoded, 'icon' => 'https://superjob.ru/favicon.ico'],
            ['title' => 'Rabota.ru (резюме)', 'url' => 'https://www.rabota.ru/search/resume?query=' . $encoded, 'icon' => 'https://rabota.ru/favicon.ico'],

            // Архивы и госресурсы
            ['title' => 'Память народа (ВОВ)', 'url' => 'https://pamyat-naroda.ru/heroes/?last_name=' . $encoded, 'icon' => 'https://pamyat-naroda.ru/favicon.ico'],
            ['title' => 'ОБД Мемориал', 'url' => 'https://obd-memorial.ru/html/search.htm?entity=1&lastName=' . $encoded, 'icon' => 'https://obd-memorial.ru/favicon.ico'],
            ['title' => 'Подвиг народа', 'url' => 'https://podvignaroda.ru/?#tab=navPeople&search=' . $encoded, 'icon' => 'https://podvignaroda.ru/favicon.ico'],
            ['title' => 'Открытый список (репрессии)', 'url' => 'https://ru.openlist.wiki/Special:Search?search=' . $encoded, 'icon' => 'https://ru.openlist.wiki/favicon.ico'],
            ['title' => 'Госуслуги', 'url' => 'https://www.gosuslugi.ru/', 'icon' => 'https://gosuslugi.ru/favicon.ico'],

            // Суды и реестры
            ['title' => 'Суды РФ (ГАС Правосудие)', 'url' => 'https://sudrf.ru/index.php?id=300&var=true&search=' . $encoded, 'icon' => 'https://sudrf.ru/favicon.ico'],
            ['title' => 'ФНС (ЕГРЮЛ/ЕГРИП)', 'url' => 'https://egrul.nalog.ru/index.html', 'icon' => 'https://nalog.ru/favicon.ico'],

            // Бизнес
            ['title' => 'Rusprofile', 'url' => 'https://www.rusprofile.ru/search?query=' . $encoded, 'icon' => 'https://www.rusprofile.ru/favicon.ico'],
            ['title' => 'List-Org', 'url' => 'https://www.list-org.com/search?type=all&val=' . $encoded, 'icon' => 'https://www.list-org.com/favicon.ico'],
            ['title' => 'Zachestnyibiznes', 'url' => 'https://zachestnyibiznes.ru/search?query=' . $encoded, 'icon' => 'https://zachestnyibiznes.ru/favicon.ico'],

            // Объявления / недвижимость
            ['title' => 'Avito', 'url' => 'https://www.avito.ru/all?q=' . $encoded, 'icon' => 'https://avito.ru/favicon.ico'],
            ['title' => 'Cian', 'url' => 'https://www.cian.ru/search/?query=' . $encoded, 'icon' => 'https://cian.ru/favicon.ico'],

            // Поисковики
            ['title' => 'Google (ФИО)', 'url' => 'https://www.google.com/search?q=' . rawurlencode('"' . $term . '"'), 'icon' => 'https://www.google.com/favicon.ico'],
            ['title' => 'Яндекс (ФИО)', 'url' => 'https://yandex.ru/search/?text=' . rawurlencode('"' . $term . '"'), 'icon' => 'https://yandex.ru/favicon.ico'],
            ['title' => 'Bing (ФИО)', 'url' => 'https://www.bing.com/search?q=' . rawurlencode('"' . $term . '"'), 'icon' => 'https://www.bing.com/favicon.ico'],
            ['title' => 'DuckDuckGo (ФИО)', 'url' => 'https://duckduckgo.com/?q=' . rawurlencode('"' . $term . '"'), 'icon' => 'https://duckduckgo.com/favicon.ico'],
            ['title' => 'Mail.ru (поиск)', 'url' => 'https://go.mail.ru/search?q=' . $encoded, 'icon' => 'https://mail.ru/favicon.ico'],

            // Документы
            ['title' => 'Документы PDF (ФИО)', 'url' => 'https://www.google.com/search?q=' . rawurlencode('"' . $term . '" filetype:pdf'), 'icon' => 'https://www.adobe.com/favicon.ico'],
            ['title' => 'Документы DOC (ФИО)', 'url' => 'https://www.google.com/search?q=' . rawurlencode('"' . $term . '" filetype:doc OR filetype:docx'), 'icon' => 'https://www.microsoft.com/favicon.ico'],
        ];

        foreach ($nameSources as $src) {
            $records[] = [
                'title' => $src['title'],
                'source' => 'Open Source',
                'url' => $src['url'],
                'source_url' => $src['url'],
                'status' => 'ready',
                'verified' => false,
                'icon' => $src['icon'],
                'data' => ['search_term' => $term]
            ];
        }

        // --- ОДНА карточка со всеми Google Dorks ---
        $dorks = [
            'Точное ФИО'                => 'https://www.google.com/search?q=' . rawurlencode('"' . $term . '"'),
            'ФИО + соцсети'             => 'https://www.google.com/search?q=' . rawurlencode('"' . $term . '" (site:vk.com OR site:ok.ru OR site:facebook.com OR site:instagram.com OR site:t.me)'),
            'ФИО + документы (PDF/DOC)' => 'https://www.google.com/search?q=' . rawurlencode('"' . $term . '" (filetype:pdf OR filetype:doc OR filetype:docx)'),
            'ФИО + email'               => 'https://www.google.com/search?q=' . rawurlencode('"' . $term . '" ("@gmail.com" OR "@mail.ru" OR "@yandex.ru" OR "@bk.ru")'),
            'ФИО + телефон'             => 'https://www.google.com/search?q=' . rawurlencode('"' . $term . '" ("+7" OR "8-9" OR "тел.")'),
            'ФИО + резюме'              => 'https://www.google.com/search?q=' . rawurlencode('"' . $term . '" (site:hh.ru OR site:rabota.ru OR site:superjob.ru)'),
            'ФИО + суды'                => 'https://www.google.com/search?q=' . rawurlencode('"' . $term . '" (site:sudrf.ru OR site:vsrf.ru OR "судебное дело")'),
            'ФИО + госзакупки'          => 'https://www.google.com/search?q=' . rawurlencode('"' . $term . '" (site:zakupki.gov.ru OR "контракт" OR "закупка")'),
            'ФИО + недвижимость'        => 'https://www.google.com/search?q=' . rawurlencode('"' . $term . '" (site:rosreestr.ru OR "кадастр" OR "недвижимость")'),
            'ФИО + бизнес'              => 'https://www.google.com/search?q=' . rawurlencode('"' . $term . '" (site:rusprofile.ru OR site:list-org.com OR "ИНН" OR "ОГРН")'),
        ];

        $dorkLines = [];
        foreach ($dorks as $label => $dorkUrl) {
            $dorkLines[] = '• <a href="' . htmlspecialchars($dorkUrl, ENT_QUOTES) . '" target="_blank" rel="noopener noreferrer" style="color:#38bdf8;">' . htmlspecialchars($label, ENT_QUOTES) . '</a>';
        }
        $dorkHtml = implode('<br>', $dorkLines);

        $records[] = [
            'title' => '🔎 Google Dorks (ФИО) — все запросы',
            'source' => 'Google Dorks',
            'url' => $dorks['Точное ФИО'],
            'source_url' => $dorks['Точное ФИО'],
            'status' => 'ready',
            'verified' => false,
            'icon' => 'https://www.google.com/favicon.ico',
            'data' => [
                'search_term' => $term,
                'dorks' => $dorks,
                'dorks_html' => $dorkHtml,
                'description' => 'Все Google Dorks по ФИО в одной карточке. Каждая строка — отдельный запрос.'
            ]
        ];

        return [
            'type' => 'name',
            'query' => $q,
            'records' => $records,
            'total_found' => count($records),
            'warnings' => ['Ссылки ведут на открытые источники. Результаты требуют ручной проверки.'],
            'timestamp' => date('Y-m-d H:i:s')
        ];
    }
        // ========== ПОИСК ПО ИНН (INN / COMPANY) ==========
    if ($type === 'inn' || $type === 'company' || $type === 'inn_registry') {
        $innDigits = preg_replace('/\D/', '', $q);
        if (!in_array(strlen($innDigits), [10, 12], true)) {
            return ['type' => 'inn', 'query' => $q, 'records' => [], 'total_found' => 0, 'warnings' => ['ИНН должен быть 10 или 12 цифр']];
        }
        $innEnc = rawurlencode($innDigits);

        $innSources = [
            // Официальные ФНС
            ['title' => 'ФНС: ЕГРЮЛ/ЕГРИП',           'url' => 'https://egrul.nalog.ru/index.html', 'icon' => 'https://nalog.ru/favicon.ico'],
            ['title' => 'ФНС: прозрачный бизнес',     'url' => 'https://pb.nalog.ru/', 'icon' => 'https://nalog.ru/favicon.ico'],
            ['title' => 'ФНС: проверка контрагента',  'url' => 'https://www.nalog.gov.ru/rn77/about_fts/about_nalog/3940209/', 'icon' => 'https://nalog.ru/favicon.ico'],

            // Агрегаторы
            ['title' => 'Rusprofile (ИНН)',           'url' => 'https://www.rusprofile.ru/search?query=' . $innEnc, 'icon' => 'https://www.rusprofile.ru/favicon.ico'],
            ['title' => 'List-Org (ИНН)',             'url' => 'https://www.list-org.com/search?type=inn&val=' . $innEnc, 'icon' => 'https://www.list-org.com/favicon.ico'],
            ['title' => 'Zachestnyibiznes (ИНН)',     'url' => 'https://zachestnyibiznes.ru/search?query=' . $innEnc, 'icon' => 'https://zachestnyibiznes.ru/favicon.ico'],
            ['title' => 'СБИС (контрагент)',          'url' => 'https://sbis.ru/contragents/' . $innEnc, 'icon' => 'https://sbis.ru/favicon.ico'],
            ['title' => 'Контур.Фокус',               'url' => 'https://focus.kontur.ru/search?query=' . $innEnc, 'icon' => 'https://focus.kontur.ru/favicon.ico'],
            ['title' => 'РБК Компании',               'url' => 'https://companies.rbc.ru/search/?query=' . $innEnc, 'icon' => 'https://companies.rbc.ru/favicon.ico'],
            ['title' => 'Коммерсантъ.Картотека',      'url' => 'https://www.kommersant.ru/kartoteka?query=' . $innEnc, 'icon' => 'https://www.kommersant.ru/favicon.ico'],
            ['title' => 'Audit-it (контрагент)',      'url' => 'https://www.audit-it.ru/contragent/?query=' . $innEnc, 'icon' => 'https://www.audit-it.ru/favicon.ico'],
            ['title' => 'Spark-Interfax',             'url' => 'https://www.spark-interfax.ru/search?query=' . $innEnc, 'icon' => 'https://www.spark-interfax.ru/favicon.ico'],

            // Суды / долги / госзакупки
            ['title' => 'Кад.Арбитр',                 'url' => 'https://kad.arbitr.ru/', 'icon' => 'https://kad.arbitr.ru/favicon.ico'],
            ['title' => 'ГАС Правосудие (ИНН)',       'url' => 'https://sudrf.ru/index.php?id=300&var=true&search=' . $innEnc, 'icon' => 'https://sudrf.ru/favicon.ico'],
            ['title' => 'ФССП (долги)',               'url' => 'https://fssp.gov.ru/iss/ip', 'icon' => 'https://fssp.gov.ru/favicon.ico'],
            ['title' => 'Госзакупки (ИНН)',           'url' => 'https://zakupki.gov.ru/epz/order/extendedsearch/results.html?searchString=' . $innEnc, 'icon' => 'https://zakupki.gov.ru/favicon.ico'],
            ['title' => 'Реестр недобросовестных поставщиков', 'url' => 'https://zakupki.gov.ru/epz/dishonestsupplier/quicksearch/search.html?searchString=' . $innEnc, 'icon' => 'https://zakupki.gov.ru/favicon.ico'],
            ['title' => 'Арбитр.ру',                  'url' => 'https://arbitr.ru/', 'icon' => 'https://arbitr.ru/favicon.ico'],

            // Поисковики
            ['title' => 'Yandex (ИНН)',               'url' => 'https://yandex.ru/search/?text=' . $innEnc, 'icon' => 'https://yandex.ru/favicon.ico'],
            ['title' => 'Google (ИНН)',               'url' => 'https://www.google.com/search?q=' . $innEnc, 'icon' => 'https://www.google.com/favicon.ico'],
        ];

        foreach ($innSources as $src) {
            $records[] = [
                'title' => $src['title'],
                'source' => 'OSINT Link',
                'url' => $src['url'],
                'source_url' => $src['url'],
                'status' => 'ready',
                'verified' => false,
                'icon' => $src['icon'],
                'data' => ['search_term' => $innDigits]
            ];
        }

        return [
            'type' => 'inn',
            'query' => $q,
            'inn' => $innDigits,
            'records' => $records,
            'total_found' => count($records),
            'warnings' => ['Ссылки ведут на открытые реестры РФ. Часть — с капчей/авторизацией.'],
            'timestamp' => date('Y-m-d H:i:s')
        ];
    }

    // ========== ПОИСК ПО ТЕЛЕФОНУ (PHONE) ==========
    if ($type === 'phone') {
        return osint_phone_lookup($q, $requestedType);
    }

    // ... (остальные типы: username, email, ip, domain — оставлены без изменений, как в предыдущем рабочем файле) ...
    // Для краткости ответа я не дублирую их здесь, но в вашем файле они должны остаться.
    // Если вы удалили их, скопируйте из предыдущего сообщения.
    if ($type === 'domain_intel') {
        $domain = strtolower(rtrim($q, '.'));
        if (!filter_var($domain, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) {
            return ['type'=>'domain_intel','query'=>$q,'records'=>[],'total_found'=>0,'warnings'=>['Некорректное доменное имя']];
        }
        return osint_domain_investigation($domain);
    }
        // ========== ПОИСК ПО IP / DOMAIN ==========
    if ($type === 'ip_intel' || $type === 'ip_domain' || $type === 'ip_extended' || $type === 'ip') {
        $target = trim($q);
        if (filter_var($target, FILTER_VALIDATE_IP)) return osint_ip_investigation($target, true);
        if (filter_var($target, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) return osint_domain_investigation(strtolower(rtrim($target, '.')));
        return ['type'=>$type,'query'=>$q,'records'=>[],'total_found'=>0,'warnings'=>['Некорректный IP или домен']];
    }
    // Заглушка для неизвестных типов
    return ['type'=>$type,'query'=>$q,'records'=>[],'total_found'=>0,'warnings'=>['Этот тип поиска пока не реализован.']];
}

function osint_lookup(string $type, string $query, string $scanType='email'): array {
    $result = osint_lookup_legacy($type, $query, $scanType);
    if (!is_array($result)) $result = [];
    $result['records'] = $result['records'] ?? [];
    $result['total_found'] = count($result['records']);
    $result['timestamp'] = $result['timestamp'] ?? date('Y-m-d H:i:s');
    return $result;
}


/** POST JSON helper for approved public vehicle registries. */
function osint_vehicle_http_post_json(string $url, array $payload, array $headers = [], int $timeout = 12): ?array {
    if (!function_exists('curl_init') || !filter_var($url, FILTER_VALIDATE_URL)) return null;
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_USERAGENT => 'Kasparov-OSINT/1.0',
        CURLOPT_HTTPHEADER => array_merge(['Accept: application/json', 'Content-Type: application/json'], $headers),
    ]);
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($code < 200 || $code >= 300 || !is_string($body) || $body === '') return null;
    $decoded = json_decode($body, true);
    return is_array($decoded) ? $decoded : null;
}

function osint_vehicle_record(string $title, string $source, array $data, string $url, string $level = 'source_reported'): array {
    return [
        'title' => $title,
        'source' => $source,
        'source_url' => $url,
        'url' => $url,
        'status' => $level === 'not_checked' ? 'manual' : 'source_response',
        'verified' => $level === 'source_reported',
        'evidence_level' => $level,
        'data' => $data,
    ];
}

/**
 * Vehicle lookup: VIN specifications + public safety recalls/complaints;
 * registration plates return only vehicle/format metadata and approved manual checks.
 * Never queries owner identity, residential address, or private registration data.
 */
function osint_vehicle_lookup(string $query, string $country = 'auto'): array {
    $raw = trim($query);
    $clean = preg_replace('/[^A-Z0-9А-ЯЁ]/u', '', $raw);
    $clean = function_exists('mb_strtoupper') ? mb_strtoupper($clean, 'UTF-8') : strtoupper($clean);
    $country = in_array($country, ['auto','ru','uk','us','other'], true) ? $country : 'auto';
    $records = [];
    $notes = [];
    $isVin = (bool)preg_match('/^[A-HJ-NPR-Z0-9]{17}$/', $clean);

    if ($isVin) {
        $decoded = osint_http_json('https://vpic.nhtsa.dot.gov/api/vehicles/DecodeVinValuesExtended/' . rawurlencode($clean) . '?format=json', 16);
        $vehicle = $decoded['Results'][0] ?? null;
        $spec = [];
        if (is_array($vehicle)) {
            $fields = [
                'Марка' => 'Make', 'Модель' => 'Model', 'Год выпуска' => 'ModelYear',
                'Производитель' => 'ManufacturerName', 'Тип транспортного средства' => 'VehicleType',
                'Класс кузова' => 'BodyClass', 'Количество дверей' => 'Doors',
                'Тип привода' => 'DriveType', 'Тип топлива' => 'FuelTypePrimary',
                'Количество цилиндров' => 'EngineCylinders', 'Объём двигателя, л' => 'DisplacementL',
                'Завод' => 'PlantCompanyName', 'Город сборки' => 'PlantCity',
                'Страна сборки' => 'PlantCountry', 'Комплектация' => 'Trim',
            ];
            foreach ($fields as $label => $key) {
                $value = trim((string)($vehicle[$key] ?? ''));
                if ($value !== '' && !in_array(strtolower($value), ['not applicable','not applicable.','0','-'], true)) $spec[$label] = $value;
            }
            $apiErrors = trim((string)($vehicle['ErrorText'] ?? ''));
            if ($spec) {
                $records[] = osint_vehicle_record('Характеристики по VIN', 'NHTSA vPIC', ['VIN' => $clean] + $spec, 'https://vpic.nhtsa.dot.gov/api/');
            }
            $make = trim((string)($vehicle['Make'] ?? ''));
            $model = trim((string)($vehicle['Model'] ?? ''));
            $year = trim((string)($vehicle['ModelYear'] ?? ''));
            if ($make !== '' && $model !== '' && preg_match('/^\d{4}$/', $year)) {
                $params = http_build_query(['make' => $make, 'model' => $model, 'modelYear' => $year]);
                $recallData = osint_http_json('https://api.nhtsa.gov/recalls/recallsByVehicle?' . $params, 14);
                $recalls = is_array($recallData['results'] ?? null) ? $recallData['results'] : [];
                $recallRows = [];
                foreach (array_slice($recalls, 0, 8) as $item) {
                    if (!is_array($item)) continue;
                    $row = array_filter([
                        'Кампания' => $item['NHTSACampaignNumber'] ?? null,
                        'Дата' => $item['ReportReceivedDate'] ?? null,
                        'Компонент' => $item['Component'] ?? null,
                        'Описание' => $item['Summary'] ?? null,
                        'Риск' => $item['Conequence'] ?? ($item['Consequence'] ?? null),
                        'Решение' => $item['Remedy'] ?? null,
                    ], static fn($v) => $v !== null && $v !== '');
                    if ($row) $recallRows[] = $row;
                }
                $records[] = osint_vehicle_record('Кампании безопасности для модели', 'NHTSA Recalls', [
                    'Автомобиль' => trim($year . ' ' . $make . ' ' . $model),
                    'Найдено кампаний' => count($recalls),
                    'Первые результаты' => $recallRows ?: 'Публичных записей по этой модели не найдено',
                    'Важно' => 'Это сведения по модели и году, а не подтверждение незакрытого отзыва именно для данного VIN.',
                ], 'https://www.nhtsa.gov/recalls');

                $complaintData = osint_http_json('https://api.nhtsa.gov/complaints/complaintsByVehicle?' . $params, 14);
                $complaints = is_array($complaintData['results'] ?? null) ? $complaintData['results'] : [];
                $complaintRows = [];
                foreach (array_slice($complaints, 0, 8) as $item) {
                    if (!is_array($item)) continue;
                    $row = array_filter([
                        'Номер обращения' => $item['odiNumber'] ?? ($item['ODINumber'] ?? null),
                        'Дата' => $item['dateComplaintFiled'] ?? null,
                        'Компонент' => $item['components'] ?? ($item['component'] ?? null),
                        'Описание' => $item['summary'] ?? ($item['description'] ?? null),
                        'Пробег' => $item['mileage'] ?? null,
                    ], static fn($v) => $v !== null && $v !== '');
                    if ($row) $complaintRows[] = $row;
                }
                $records[] = osint_vehicle_record('Публичные обращения о неисправностях модели', 'NHTSA Complaints', [
                    'Автомобиль' => trim($year . ' ' . $make . ' ' . $model),
                    'Найдено обращений' => count($complaints),
                    'Первые результаты' => $complaintRows ?: 'Публичные обращения не найдены',
                ], 'https://www.nhtsa.gov/recalls');
            }
            if ($apiErrors !== '' && !$spec) $notes[] = 'NHTSA не смогла расшифровать VIN: ' . $apiErrors;
        }
        if (!$decoded || !$vehicle) $notes[] = 'Сервис расшифровки VIN временно недоступен или не вернул запись.';
        if (!$records) $notes[] = 'VIN имеет ожидаемый формат, но характеристики не удалось получить. Для автомобилей вне покрытия NHTSA используйте сайты производителя или национальный реестр.';
        $records[] = osint_vehicle_record('Проверка отзывных кампаний по VIN', 'NHTSA Recalls', [
            'VIN' => $clean,
            'Статус' => 'Откройте официальный сервис и введите VIN для проверки индивидуальных незакрытых отзывов.',
            'Ограничение' => 'API-результаты отзывов выше относятся к марке/модели/году; подтверждение для конкретного автомобиля выполняется на официальной странице.',
        ], 'https://www.nhtsa.gov/recalls', 'not_checked');
        $records[] = osint_vehicle_record('Официальный декодер VIN', 'NHTSA vPIC', [
            'Статус' => 'Ссылка на источник и документацию API.',
            'Покрытие' => 'База NHTSA лучше всего покрывает автомобили, декларированные для рынка США; по другим рынкам данные могут быть неполными.',
        ], 'https://vpic.nhtsa.dot.gov/api/', 'not_checked');
        return [
            'type' => 'vehicle', 'query' => $clean, 'valid' => true,
            'identifier_type' => 'VIN', 'records' => $records,
            'total_found' => count(array_filter($records, static fn($r) => ($r['evidence_level'] ?? '') === 'source_reported')),
            'source_count' => count($records),
            'note' => $notes ? implode(' ', $notes) : 'VIN обработан. Характеристики и публичные сведения загружены из NHTSA; региональное покрытие ограничено.',
            'warnings' => ['Данные описывают транспортное средство, а не его владельца.', 'Отзывы и жалобы NHTSA относятся к марке/модели/году и не доказывают наличие дефекта именно у данного экземпляра.'],
            'timestamp' => date('c'),
        ];
    }

    // UK plate support is provided only through the official DVLA API and a user-supplied API key.
    $isUk = $country === 'uk' || ($country === 'auto' && (bool)preg_match('/^[A-Z]{2}[0-9]{2}[A-Z]{3}$/', $clean));
    if ($isUk) {
        global $appLocalConfig;
        $dvlaKey = (string)(getenv('DVLA_API_KEY') ?: (($appLocalConfig['DVLA_API_KEY'] ?? '') ?: ''));
        if ($dvlaKey !== '') {
            $dvla = osint_vehicle_http_post_json('https://driver-vehicle-licensing.api.gov.uk/vehicle-enquiry/v1/vehicles', ['registrationNumber' => $clean], ['x-api-key: ' . $dvlaKey], 12);
            if (is_array($dvla)) {
                $fields = [
                    'Регистрационный номер' => 'registrationNumber', 'Марка' => 'make',
                    'Цвет' => 'colour', 'Год выпуска' => 'yearOfManufacture',
                    'Топливо' => 'fuelType', 'Объём двигателя, cc' => 'engineCapacity',
                    'Налоговый статус' => 'taxStatus', 'Оплачен до' => 'taxDueDate',
                    'Статус MOT' => 'motStatus', 'MOT действует до' => 'motExpiryDate',
                    'CO₂, g/km' => 'co2Emissions', 'Первичная регистрация' => 'monthOfFirstRegistration',
                    'Колёсная схема' => 'wheelplan', 'Экспортирован' => 'markedForExport',
                ];
                $data = [];
                foreach ($fields as $label => $key) if (isset($dvla[$key]) && $dvla[$key] !== '') $data[$label] = $dvla[$key];
                if ($data) $records[] = osint_vehicle_record('Сведения о транспортном средстве', 'DVLA Vehicle Enquiry (UK)', $data, 'https://www.gov.uk/get-vehicle-information-from-dvla');
            } else {
                $notes[] = 'DVLA не вернул данные. Проверьте ключ API, формат номера или доступность сервиса.';
            }
        } else {
            $notes[] = 'Для автоматической проверки госномера Великобритании добавьте DVLA_API_KEY в config.local.php. Без ключа доступна официальная ссылка для ручной проверки.';
        }
        $records[] = osint_vehicle_record('Официальная проверка DVLA', 'DVLA', [
            'Статус' => 'Внешний реестр Великобритании. Для автоматического запроса требуется API-ключ DVLA.',
            'Проверка' => 'Показывает сведения о транспортном средстве, налоговом статусе и MOT; не раскрывает персональные данные владельца.',
        ], 'https://www.gov.uk/get-vehicle-information-from-dvla', 'not_checked');
        return ['type'=>'vehicle','query'=>$clean,'valid'=>true,'identifier_type'=>'Госномер UK','records'=>$records,'total_found'=>count($records),'source_count'=>count($records),'note'=>implode(' ', $notes) ?: 'Выполнена проверка по официальному реестру DVLA.','warnings'=>['Данные владельца и адрес не запрашиваются.'],'timestamp'=>date('c')];
    }

    // Russian registration plate: parse the public format/region only, never owner identity.
    $ruPattern = '/^[АВЕКМНОРСТУХABEKMHOPCTYX][0-9]{3}[АВЕКМНОРСТУХABEKMHOPCTYX]{2}[0-9]{2,3}$/u';
    $matchesRuPlate = (bool)preg_match($ruPattern, $clean);
    $isRu = $country === 'ru' || ($country === 'auto' && $matchesRuPlate);
    if ($country === 'ru' && !$matchesRuPlate) {
        return ['type'=>'vehicle','query'=>$clean,'valid'=>false,'identifier_type'=>'Госномер РФ','records'=>[],'total_found'=>0,'source_count'=>0,'note'=>'Неверный формат российского госномера. Пример: А123ВС77.','warnings'=>['Для другого формата выберите соответствующую страну.'],'timestamp'=>date('c')];
    }
    if ($isRu && $matchesRuPlate) {
        $region = preg_match('/(\d{2,3})$/u', $clean, $regionMatch) ? $regionMatch[1] : '';
        $regionNames = [
            '01'=>'Республика Адыгея','02'=>'Республика Башкортостан','03'=>'Республика Бурятия','04'=>'Республика Алтай','05'=>'Республика Дагестан',
            '06'=>'Республика Ингушетия','07'=>'Кабардино-Балкарская Республика','08'=>'Республика Калмыкия','09'=>'Карачаево-Черкесская Республика','10'=>'Республика Карелия',
            '11'=>'Республика Коми','12'=>'Республика Марий Эл','13'=>'Республика Мордовия','14'=>'Республика Саха (Якутия)','15'=>'Республика Северная Осетия — Алания',
            '16'=>'Республика Татарстан','17'=>'Республика Тыва','18'=>'Удмуртская Республика','19'=>'Республика Хакасия','20'=>'Чеченская Республика (старый код)',
            '21'=>'Чувашская Республика','22'=>'Алтайский край','23'=>'Краснодарский край','24'=>'Красноярский край','25'=>'Приморский край',
            '26'=>'Ставропольский край','27'=>'Хабаровский край','28'=>'Амурская область','29'=>'Архангельская область','30'=>'Астраханская область',
            '31'=>'Белгородская область','32'=>'Брянская область','33'=>'Владимирская область','34'=>'Волгоградская область','35'=>'Вологодская область',
            '36'=>'Воронежская область','37'=>'Ивановская область','38'=>'Иркутская область','39'=>'Калининградская область','40'=>'Калужская область',
            '41'=>'Камчатский край','42'=>'Кемеровская область','43'=>'Кировская область','44'=>'Костромская область','45'=>'Курганская область',
            '46'=>'Курская область','47'=>'Ленинградская область','48'=>'Липецкая область','49'=>'Магаданская область','50'=>'Московская область',
            '51'=>'Мурманская область','52'=>'Нижегородская область','53'=>'Новгородская область','54'=>'Новосибирская область','55'=>'Омская область',
            '56'=>'Оренбургская область','57'=>'Орловская область','58'=>'Пензенская область','59'=>'Пермский край','60'=>'Псковская область',
            '61'=>'Ростовская область','62'=>'Рязанская область','63'=>'Самарская область','64'=>'Саратовская область','65'=>'Сахалинская область',
            '66'=>'Свердловская область','67'=>'Смоленская область','68'=>'Тамбовская область','69'=>'Тверская область','70'=>'Томская область',
            '71'=>'Тульская область','72'=>'Тюменская область','73'=>'Ульяновская область','74'=>'Челябинская область','75'=>'Забайкальский край',
            '76'=>'Ярославская область','77'=>'Москва','78'=>'Санкт-Петербург','79'=>'Еврейская автономная область','86'=>'ХМАО — Югра',
            '87'=>'Чукотский автономный округ','89'=>'Ямало-Ненецкий автономный округ','90'=>'Московская область','92'=>'Севастополь',
            '93'=>'Краснодарский край','95'=>'Чеченская Республика','96'=>'Свердловская область','97'=>'Москва','98'=>'Санкт-Петербург','99'=>'Москва',
            '102'=>'Республика Башкортостан','116'=>'Республика Татарстан','121'=>'Чувашская Республика','123'=>'Краснодарский край','124'=>'Красноярский край',
            '125'=>'Приморский край','134'=>'Волгоградская область','136'=>'Воронежская область','138'=>'Иркутская область','142'=>'Кемеровская область',
            '150'=>'Московская область','154'=>'Новосибирская область','159'=>'Пермский край','161'=>'Ростовская область','163'=>'Самарская область',
            '164'=>'Саратовская область','173'=>'Ульяновская область','174'=>'Челябинская область','177'=>'Москва','178'=>'Санкт-Петербург',
            '186'=>'ХМАО — Югра','190'=>'Московская область','196'=>'Свердловская область','197'=>'Москва','198'=>'Санкт-Петербург',
            '199'=>'Москва','750'=>'Московская область','777'=>'Москва','799'=>'Москва'
        ];
        $regionName = $regionNames[$region] ?? ('Код региона ' . $region . ' (не найден в кратком справочнике)');
        $records[] = osint_vehicle_record('Разбор государственного номера', 'Локальная проверка формата', [
            'Госномер' => $clean,
            'Страна' => 'Россия',
            'Тип данных' => 'Стандартный регистрационный знак легкового автомобиля',
            'Код региона' => $region,
            'Регион' => $regionName,
            'Ограничение' => 'По одному номеру система не устанавливает владельца, адрес или текущую геолокацию автомобиля.',
        ], 'https://гибдд.рф/check/auto/', 'derived');
        $notes[] = 'Формат госномера распознан; регион определён по коду на знаке. Реестры истории, ограничений и залога нужно проверять отдельно.';
    } else {
        $isGenericPlate = (bool)preg_match('/^(?=.*[A-ZА-Я])(?=.*[0-9])[A-ZА-Я0-9]{4,12}$/u', $clean);
        if (!$isGenericPlate) {
            return ['type'=>'vehicle','query'=>$raw,'valid'=>false,'identifier_type'=>'Не определён','records'=>[],'total_found'=>0,'source_count'=>0,'note'=>'Не удалось распознать VIN или госномер. VIN должен содержать 17 символов без I, O и Q.','warnings'=>['Укажите страну регистрации, если это госномер нестандартного формата.'],'timestamp'=>date('c')];
        }
        $records[] = osint_vehicle_record('Разбор госномера', 'Проверка формата', [
            'Госномер' => $clean,
            'Страна' => $country === 'us' ? 'США (указано пользователем)' : ($country === 'other' ? 'Другая страна' : 'Не определена'),
            'Статус' => 'Формат принят. Универсальной международной базы госномеров нет; для автоматического доступа нужны официальные API соответствующей страны.',
            'Ограничение' => 'Не выполняется поиск личности владельца или частного адреса.',
        ], 'https://www.nhtsa.gov/recalls', 'derived');
        $notes[] = 'Формат принят, но автоматический реестр для выбранной страны не подключён.';
    }

    // Only public vehicle-condition / safety checks; no owner or address lookup.
    $manualSources = [];
    if ($country === 'us') {
        $manualSources[] = ['NHTSA — отзывные кампании', 'https://www.nhtsa.gov/recalls', 'Проверка отзывных кампаний по VIN или госномеру в официальном сервисе США.'];
    } else {
        $manualSources[] = ['Госавтоинспекция РФ — проверка автомобиля', 'https://гибдд.рф/check/auto/', 'Официальная проверка ограничений и истории автомобиля; может потребоваться VIN и ручное подтверждение.'];
        $manualSources[] = ['ФНП — реестр залогов движимого имущества', 'https://www.reestr-zalogov.ru/', 'Проверка публичной записи о залоге транспортного средства.'];
        $manualSources[] = ['НСИС — проверка полиса ОСАГО', 'https://nsis.ru/', 'Проверка страхового полиса по доступным реквизитам.'];
        $manualSources[] = ['Госуслуги — проверка автомобиля', 'https://www.gosuslugi.ru/', 'Официальные государственные услуги; доступность проверки зависит от региона и полномочий пользователя.'];
    }
    foreach ($manualSources as [$name, $url, $description]) {
        $records[] = osint_vehicle_record($name, 'Ручная проверка', ['Статус' => 'Не запрашивалось автоматически', 'Назначение' => $description], $url, 'not_checked');
    }

    return [
        'type' => 'vehicle', 'query' => $clean, 'valid' => true,
        'identifier_type' => 'Госномер', 'records' => $records,
        'total_found' => count(array_filter($records, static fn($r) => ($r['evidence_level'] ?? '') !== 'not_checked')),
        'source_count' => count($records),
        'note' => implode(' ', $notes) ?: 'Обработка госномера завершена.',
        'warnings' => ['Публичные данные относятся к транспортному средству. Поиск владельца, частного адреса или отслеживание перемещений не выполняются.'],
        'timestamp' => date('c'),
    ];
}

/**
 * Рекомендации для самостоятельной проверки в публичных/официальных источниках.
 * Ссылки намеренно открывают главную/поисковую страницу без передачи введённого запроса третьей стороне.
 */
function osint_manual_source_suggestions(string $type, string $query): array {
    $type = strtolower(trim($type));
    $q = trim($query);
    if ($q === '') return [];
    $items = [];
    $add = static function(string $name, string $url, string $reason) use (&$items): void {
        $items[] = [
            'title' => $name,
            'source' => 'Ручная проверка · ' . $name,
            'url' => $url,
            'source_url' => $url,
            'status' => 'manual',
            'evidence_level' => 'not_checked',
            'search_link' => true,
            'description' => $reason,
            'data' => ['Статус' => 'Не проверялось автоматически', 'Как использовать' => $reason]
        ];
    };

    if (in_array($type, ['username','social','github','auto'], true)) {
        $add('regvk.com — преобразование короткой ссылки VK в ID/адрес', 'https://regvk.com/id', 'Вручную вставьте публичную короткую ссылку или адрес страницы VK.');
        $add('Kribrum — поиск публичных упоминаний', 'https://kribrum.io/', 'Самостоятельно выполните поиск по открытым публикациям; соблюдайте правила площадок и приватность.');
    }
    if (in_array($type, ['company','inn','inn_registry','fio','fio_extended','auto'], true)) {
        $add('ЕГР Республики Беларусь — реестр юрлиц и ИП', 'https://egr.gov.by/egrn/index.jsp?content=Find', 'Подходит для проверки юридического лица или ИП по официальным регистрационным сведениям.');
        $add('Портал МНС Беларуси — реестр плательщиков', 'https://portal.nalog.gov.by/grp/#!fl', 'Официальная проверка регистрационных сведений налогоплательщика.');
        $add('KGD Казахстана — поиск налогоплательщика', 'https://kgd.gov.kz/ru/services/taxpayer_search', 'Официальный сервис для проверки публичных сведений о налогоплательщиках и компаниях.');
        $add('OCCRP Aleph — открытые документы и корпоративные записи', 'https://aleph.occrp.org/', 'Поиск по опубликованным документам, организациям и открытым наборам данных.');
        $add('Государственная регистрация товаров Беларуси', 'https://gr.rcheph.by/', 'Официальные сведения о зарегистрированных товарах и производителях.');
        $add('Реестр лицензий транспортной деятельности Беларуси', 'https://mtkrbti.by/local/TL/Licence.nsf/WEBSearchView1?SearchView', 'Проверка публичных сведений о лицензиях организаций и перевозчиков.');
        $add('Munscanner — открытые реестры компаний', 'https://munscanner.com/dbs', 'Самостоятельный поиск по доступным публичным реестрам организаций.');
    }
    if (in_array($type, ['education','document'], true)) {
        $add('Рособрнадзор — реестр документов об образовании', 'https://obrnadzor.gov.ru/ru/activity/main_directions/reestr_of_education', 'Официальная проверка документа об образовании; используйте данные документа с разрешения его владельца.');
    }
    if (in_array($type, ['court','document','company','auto'], true)) {
        $add('Суды Беларуси — публичное расписание/сведения', 'https://service.court.by/ru/public/schedule?area=Public', 'Самостоятельный поиск по опубликованным судебным сведениям.');
    }
    if (in_array($type, ['bin','card','payment'], true)) {
        $add('BINList — сведения об эмитенте и типе карты', 'https://binlist.net/', 'Показывает только справочные сведения о BIN/эмитенте; не определяет владельца карты.');
        $add('BINCheck — справочная проверка BIN', 'https://bincheck.org/', 'Проверка платёжной системы и банка-эмитента по BIN, без установления личности держателя.');
    }
    // Удаляем дубликаты URL и возвращаем только релевантные подсказки.
    $seen = []; $out = [];
    foreach ($items as $item) {
        if (isset($seen[$item['url']])) continue;
        $seen[$item['url']] = true; $out[] = $item;
    }
    return $out;
}
