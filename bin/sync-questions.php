#!/usr/bin/env php
<?php
/**
 * Keep filestorage/hamtest.sqlite3 in sync with the question database released in the admin (api.testy.cloud).
 *
 * When the admin has released a version other than the local one, the released database is downloaded, the web-only
 * tables from config/hamtest-web-tables.sql are added to it, and only after every check passes does it replace the
 * local file (an atomic rename, so the web never reads a half-written file). On any failure the local file is left
 * as it is and the script exits with a non-zero code.
 *
 * Usage:   php bin/sync-questions.php [--force] [target-file]
 * Env:     HAMTEST_API_URL       default https://api.testy.cloud
 *          HAMTEST_API_KEY       API key of the admin API (required, it is the key the apps use)
 *          HAMTEST_API_INSECURE  1 = skip TLS verification (local development with a self-signed certificate only)
 *
 * Runs from cron on the web server and from the GitHub Action that commits the file into this repository.
 * No dependencies: plain PHP with pdo_sqlite and openssl.
 */

declare(strict_types=1);

const DB_NAME = 'hamtest';

function fail(string $message): never
{
    fwrite(STDERR, "sync-questions: {$message}\n");
    exit(1);
}

function info(string $message): void
{
    echo "sync-questions: {$message}\n";
}

function httpGet(string $url, bool $insecure): string
{
    $context = stream_context_create([
        'http' => ['timeout' => 60, 'ignore_errors' => true, 'header' => "User-Agent: hamotazky-sync\r\n"],
        'ssl'  => $insecure ? ['verify_peer' => false, 'verify_peer_name' => false] : [],
    ]);
    $body = @file_get_contents($url, false, $context);
    $headers = function_exists('http_get_last_response_headers') // PHP 8.4+
        ? (http_get_last_response_headers() ?? [])
        : ($http_response_header ?? []);
    $status = isset($headers[0]) && preg_match('~^HTTP/\S+ (\d{3})~', $headers[0], $m) ? (int)$m[1] : 0;
    if ($body === false || $status !== 200) {
        // the URL may contain the API key: show only its path
        fail(sprintf('GET %s failed (HTTP %s)', parse_url($url, PHP_URL_PATH), $status ?: 'no response'));
    }

    return $body;
}

function openDb(string $path): PDO
{
    $pdo = new PDO('sqlite:' . $path);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    return $pdo;
}

function userVersion(PDO $pdo): int
{
    return (int)$pdo->query('PRAGMA user_version')->fetchColumn();
}


$args = array_slice($argv, 1);
$force = in_array('--force', $args, true);
$args = array_values(array_filter($args, fn($a) => $a !== '--force'));

$appDir = dirname(__DIR__);
$target = $args[0] ?? $appDir . '/filestorage/hamtest.sqlite3';
$migrationFile = $appDir . '/config/hamtest-web-tables.sql';
$apiUrl = rtrim(getenv('HAMTEST_API_URL') ?: 'https://api.testy.cloud', '/');
$apiKey = getenv('HAMTEST_API_KEY') ?: fail('HAMTEST_API_KEY is not set');
$insecure = getenv('HAMTEST_API_INSECURE') === '1';

// 1. which version did the admin release?
$info = json_decode(httpGet(
    $apiUrl . '/v2/getdatabaseversioninfo/?' . http_build_query(['dbName' => DB_NAME, 'apiKey' => $apiKey]),
    $insecure
), true);
$releasedVersion = (int)($info['version'] ?? 0);
if ($releasedVersion <= 0) {
    fail('the admin API returned no database version');
}

// 2. which one do we have? (the admin stores the version in PRAGMA user_version; our migration keeps it)
$localVersion = is_file($target) ? userVersion(openDb($target)) : 0;
if ($localVersion === $releasedVersion && !$force) {
    info("up to date (version {$releasedVersion})");
    exit(0);
}

// 3. download into a temporary file next to the target, so the final rename is atomic
$tmp = sprintf('%s.sync-%d.tmp', $target, getmypid());
register_shutdown_function(fn() => is_file($tmp) && unlink($tmp));

$downloadUrl = sprintf(
    '%s/v2/dl/%s.sqlite3/?%s',
    $apiUrl,
    DB_NAME,
    http_build_query(['dbName' => DB_NAME, 'type' => 'dataSourceFiles', 'dbVersion' => 'latest'])
);
if (file_put_contents($tmp, httpGet($downloadUrl, $insecure)) === false) {
    fail("cannot write {$tmp}");
}

try {
    $db = openDb($tmp);

    // 4. is it the database we asked about, and is it intact?
    $downloadedVersion = userVersion($db);
    if ($downloadedVersion !== $releasedVersion) {
        // the admin released again between the two requests: the next run picks the new one up
        fail("downloaded version {$downloadedVersion}, expected {$releasedVersion}; try again");
    }
    if ($db->query('PRAGMA integrity_check')->fetchColumn() !== 'ok') {
        fail('the downloaded database failed the integrity check');
    }

    // 5. add the web-only tables
    $sql = file_get_contents($migrationFile);
    if ($sql === false) {
        fail("cannot read {$migrationFile}");
    }
    $db->exec($sql);

    // 6. check the result before using it
    $topicGroups = (int)$db->query('SELECT count(*) FROM TopicGroup')->fetchColumn();
    $incompleteTopics = (int)$db->query(
        'SELECT count(*) FROM Topic WHERE slug IS NULL OR topicGroupId IS NULL
            OR topicGroupId NOT IN (SELECT topicGroupId FROM TopicGroup)'
    )->fetchColumn();
    if ($topicGroups === 0 || $incompleteTopics > 0) {
        fail("web tables incomplete: {$topicGroups} topic groups, {$incompleteTopics} topics without slug or group "
            . '(did the admin add a topic? add it to config/hamtest-web-tables.sql)');
    }
    if (userVersion($db) !== $releasedVersion || $db->query('PRAGMA integrity_check')->fetchColumn() !== 'ok') {
        fail('the database changed unexpectedly while adding the web tables');
    }
    $db = null; // close before the rename
} catch (PDOException $e) {
    fail('adding the web tables failed: ' . $e->getMessage());
}

// 7. replace the live file, keeping its permissions
if (is_file($target)) {
    @chmod($tmp, fileperms($target) & 0777);
}
if (!rename($tmp, $target)) {
    fail("cannot replace {$target}");
}

info("updated from version {$localVersion} to {$releasedVersion}");
