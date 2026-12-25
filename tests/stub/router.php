<?php

declare(strict_types=1);

// Stub API for the unit tests, served by `php -S 127.0.0.1:<port> tests/stub/router.php`.
// Per-scenario attempt counters live in STUB_STATE_DIR so retries can be scripted.

$stateDir = getenv('STUB_STATE_DIR') ?: sys_get_temp_dir();
$uri = parse_url($_SERVER['REQUEST_URI']);
$path = $uri['path'] ?? '/';
parse_str($uri['query'] ?? '', $query);

$headers = [];
foreach ($_SERVER as $k => $v) {
    if (str_starts_with($k, 'HTTP_')) {
        $headers[strtolower(str_replace('_', '-', substr($k, 5)))] = $v;
    }
}
if (isset($_SERVER['CONTENT_TYPE'])) {
    $headers['content-type'] = $_SERVER['CONTENT_TYPE'];
}

function send(int $status, mixed $body, array $extra = []): void
{
    http_response_code($status);
    header('content-type: application/json');
    foreach ($extra as $k => $v) {
        header("$k: $v");
    }
    echo is_string($body) ? $body : json_encode($body);
}

function bump(string $dir, string $key): int
{
    $file = $dir . '/stub-' . preg_replace('/[^a-z0-9_-]/i', '_', $key);
    $n = (is_file($file) ? (int) file_get_contents($file) : 0) + 1;
    file_put_contents($file, (string) $n);
    return $n;
}

if ($path === '/v1/echo' || str_starts_with($path, '/v1/echo/')) {
    send(200, [
        'request_id' => 'req_echo',
        'data' => [
            'method' => $_SERVER['REQUEST_METHOD'],
            'path' => $path,
            'raw_query' => $uri['query'] ?? '',
            'query' => $query,
            'headers' => $headers,
            'body' => file_get_contents('php://input'),
        ],
        'interpretation' => null,
        'meta' => ['engine_version' => 'stub'],
    ]);
    return;
}

if (preg_match('#^/v1/flaky/([a-z0-9-]+)$#', $path, $m)) {
    // Fail `fails` times with `status`, then succeed and report the attempt count.
    $n = bump($stateDir, $m[1]);
    $fails = (int) ($query['fails'] ?? 1);
    if ($n <= $fails) {
        $extra = [];
        if (isset($query['ra'])) {
            $extra['retry-after'] = $query['ra'];
        }
        if (isset($query['reset'])) {
            $extra['x-ratelimit-reset'] = $query['reset'];
        }
        send((int) ($query['status'] ?? 503), ['request_id' => 'req_flaky', 'error' => ['code' => 'UNAVAILABLE', 'message' => 'try again']], $extra);
        return;
    }
    send(200, ['request_id' => 'req_ok', 'data' => ['attempts' => $n], 'interpretation' => null, 'meta' => []]);
    return;
}

if (preg_match('#^/v1/error/(\d+)$#', $path, $m)) {
    $status = (int) $m[1];
    if (($query['plain'] ?? '') === '1') {
        http_response_code($status);
        header('content-type: text/plain');
        echo 'upstream exploded';
        return;
    }
    $code = $query['code'] ?? 'VALIDATION_ERROR';
    $extra = isset($query['ra']) ? ['retry-after' => $query['ra']] : [];
    send($status, ['request_id' => 'req_err_' . $status, 'error' => ['code' => $code, 'message' => 'bad thing', 'details' => [['path' => 'date', 'message' => 'Required']]]], $extra);
    return;
}

if ($path === '/v1/slow') {
    usleep((int) ($query['ms'] ?? 2000) * 1000);
    send(200, ['request_id' => 'req_slow', 'data' => ['slow' => true]]);
    return;
}

if ($path === '/v1/health') {
    // The one endpoint without the `data` envelope.
    send(200, ['status' => 'ok', 'checks' => ['db' => 'ok', 'engine' => 'ok'], 'uptime_seconds' => 42]);
    return;
}

if (preg_match('#^/v1/reports/([^/]+)/pdf$#', $path, $m)) {
    if ($m[1] === 'rep_pending') {
        send(409, ['request_id' => 'req_pdf', 'error' => ['code' => 'REPORT_NOT_READY', 'message' => 'The report is not ready yet']]);
        return;
    }
    // A file, not JSON: some binary bytes, then the Accept header and the raw
    // path the client sent, so the tests can check both.
    header('content-type: application/pdf');
    echo "%PDF-1.7\n\x00\xff\n" . ($headers['accept'] ?? '') . "\n" . $path;
    return;
}

if ($path === '/v1/empty') {
    http_response_code(204);
    return;
}

// Anything else echoes, so the generated methods can be checked path by path.
send(200, [
    'request_id' => 'req_any',
    'data' => ['method' => $_SERVER['REQUEST_METHOD'], 'path' => $path, 'raw_query' => $uri['query'] ?? '', 'body' => file_get_contents('php://input')],
    'interpretation' => null,
    'meta' => [],
]);
