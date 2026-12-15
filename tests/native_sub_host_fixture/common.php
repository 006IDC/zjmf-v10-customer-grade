<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli' || count($argv) !== 2) {
    fwrite(STDERR, "Usage: php SCRIPT.php ISOLATED_ROOT\n"); exit(2);
}
$root = realpath($argv[1]);
$base = rtrim((string) getenv('V10_TEST_BASE'), '/');
if ($root !== '/dev/shm/006idc-public-v10-remediation-20261210/10.7.5'
    || $base !== 'http://127.0.0.1:18995'
    || !is_file($root.'/config.php') || !is_file($root.'/config/database.php')
    || !is_file($root.'/vendor/autoload.php')) {
    fwrite(STDERR, "Refusing non-isolated V10 root or HTTP endpoint\n"); exit(2);
}
$admin = (string) getenv('V10_TEST_ADMIN_JWT');
$client = (string) getenv('V10_TEST_CLIENT_JWT');
if (substr_count($admin, '.') !== 2 || substr_count($client, '.') !== 2) {
    fwrite(STDERR, "Isolated admin and client JWTs required\n"); exit(2);
}
require $root.'/config.php';
require $root.'/vendor/autoload.php';
$native = require $root.'/config/database.php';
$db = $native['connections']['mysql'];
if (!preg_match('/^v10_public_[A-Za-z0-9_]+$/D', (string) $db['database'])
    || !in_array((string) $db['hostname'], ['127.0.0.1', 'localhost'], true)
    || (string) $db['hostport'] !== '18996'
    || (string) getenv('V10_TEST_DB_PORT') !== '18996'
    || !preg_match('/^[A-Za-z0-9_]*$/D', (string) $db['prefix'])) {
    fwrite(STDERR, "Refusing non-isolated database\n"); exit(2);
}
$prefix = (string) $db['prefix'];
$pdo = new PDO('mysql:host='.$db['hostname'].';port='.$db['hostport'].';dbname='.$db['database'].';charset='.$db['charset'],
    $db['username'], $db['password'], [PDO::ATTR_TIMEOUT => 5, PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$request = static function (string $method, string $path, string $jwt, ?array $body = null) use ($base): array {
    $ch = curl_init($base.$path);
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_TIMEOUT => 20,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer '.$jwt, 'Content-Type: application/json', 'Accept: application/json']]);
    if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_THROW_ON_ERROR));
    $raw = curl_exec($ch);
    $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return [$http, is_string($raw) ? json_decode($raw, true) : null];
};
$ok = static function (array $response, string $label): array {
    [$http, $json] = $response;
    if ($http !== 200 || !is_array($json) || (int) ($json['status'] ?? 0) !== 200) {
        throw new RuntimeException($label.' failed: HTTP '.$http.', API '.(int) ($json['status'] ?? 0));
    }
    return (array) ($json['data'] ?? []);
};
$cents = static function ($value): int {
    if (!preg_match('/^([0-9]+)(?:\.([0-9]{1,2}))?$/D', (string) $value, $m)) {
        throw new RuntimeException('Invalid native money');
    }
    return (int) $m[1]*100 + (int) str_pad($m[2] ?? '', 2, '0');
};
