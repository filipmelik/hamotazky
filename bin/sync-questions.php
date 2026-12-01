#!/usr/bin/env php
<?php
/**
 * Keep filestorage/ in sync with the question database released in the admin (api.testy.cloud):
 * filestorage/hamtest.sqlite3 and the images it refers to, in filestorage/images/.
 *
 * When the admin has released a version other than the local one, the released database is downloaded, the web-only
 * tables from config/hamtest-web-tables.sql are added to it, every image it refers to is downloaded (question and
 * answer images, images in rich explanations), and only after every check passes does it replace the local
 * database. Each file is written to a temporary file first and renamed into place, so the web never reads a
 * half-written one, and the database never refers to an image that is not there yet. On any failure the local
 * database is left as it is and the script exits with a non-zero code.
 *
 * Images are only added, never deleted: an image no longer used costs little, and keeping it means an older
 * database (e.g. from an older deploy) still finds all its images. Explanation images are named after their
 * content, so an existing one is never downloaded again; other images are refreshed on every new version, since
 * the admin can replace them under the same name.
 *
 * Usage:   php bin/sync-questions.php [--force]
 *          --force  download and rebuild the database and all its images even when the version is current
 * Env:     HAMTEST_API_URL       default https://api.testy.cloud
 *          HAMTEST_API_KEY       API key of the admin API (required, it is the key the apps use)
 *          HAMTEST_API_INSECURE  1 = skip TLS verification (local development with a self-signed certificate only)
 *          HAMTEST_STORAGE_DIR   default filestorage/ next to bin/ (tests point it elsewhere)
 *          HAMTEST_DB_VERSION    which admin database version to follow; default latest (what the apps get)
 *
 * Runs from cron on the web server and from the GitHub Action that commits the files into this repository.
 * No dependencies: plain PHP with pdo_sqlite, openssl and fileinfo.
 */

declare(strict_types=1);

const DB_NAME = 'hamtest';

/** Names the admin gives uploaded files; anything else in the database is refused. */
const IMAGE_NAME_PATTERN = '~^[A-Za-z0-9][A-Za-z0-9._-]*\.(png|jpe?g|gif|webp|svg)$~i';

/** Rich explanation images: named after their content, so an existing file never changes. */
const CONTENT_NAMED_PATTERN = '~^explanation-[0-9a-f]{16}\.(png|jpe?g|gif|webp|svg)$~';

const IMAGE_TYPES = [
    'png'  => ['image/png'],
    'jpg'  => ['image/jpeg'],
    'jpeg' => ['image/jpeg'],
    'gif'  => ['image/gif'],
    'webp' => ['image/webp'],
    'svg'  => ['image/svg+xml', 'text/xml', 'application/xml', 'text/plain'],
];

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

/** Write $contents to $path through a temporary file and a rename. */
function writeAtomically(string $path, string $contents): void
{
    $tmp = sprintf('%s.sync-%d.tmp', $path, getmypid());
    if (file_put_contents($tmp, $contents) === false || !rename($tmp, $path)) {
        @unlink($tmp);
        fail("cannot write {$path}");
    }
}

/**
 * File names of all images the database refers to.
 *
 * @return list<string>
 */
function referencedImages(PDO $db): array
{
    $tables = $db->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN);
    $queries = [
        'Question'        => 'SELECT imageUri FROM Question WHERE imageUri IS NOT NULL AND imageUri != \'\'',
        'Answer'          => 'SELECT imageUri FROM Answer WHERE imageUri IS NOT NULL AND imageUri != \'\'',
        // rich explanations; older databases do not have the table
        'ExplanationFile' => 'SELECT fileName FROM ExplanationFile',
    ];

    $names = [];
    foreach ($queries as $table => $sql) {
        if (in_array($table, $tables, true)) {
            foreach ($db->query($sql)->fetchAll(PDO::FETCH_COLUMN) as $name) {
                $names[(string)$name] = true;
            }
        }
    }
    $names = array_keys($names);
    sort($names);

    foreach ($names as $name) {
        if (preg_match(IMAGE_NAME_PATTERN, $name) !== 1) {
            fail("the database refers to an image with an unexpected name: {$name}");
        }
    }

    return $names;
}

/** Refuse anything that is not an image of the type its name says (e.g. an HTML error page). */
function checkImage(string $name, string $contents): void
{
    $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    $type = (string)(new finfo(FILEINFO_MIME_TYPE))->buffer($contents);
    $isSvg = $extension === 'svg' && preg_match('~<svg[\s>]~i', substr($contents, 0, 4096)) === 1;
    if (!in_array($type, IMAGE_TYPES[$extension] ?? [], true) || ($extension === 'svg' && !$isSvg)) {
        fail("downloaded {$name} is not a valid {$extension} image ({$type})");
    }
}

/**
 * Download the images that are missing in $imagesDir. With $refreshAll, also the ones that are there but may have
 * been replaced in the admin (all but the content-named explanation images, or simply all with --force).
 *
 * @param list<string> $names
 */
function syncImages(array $names, string $imagesDir, string $apiUrl, bool $insecure, bool $refreshAll, bool $force): int
{
    if (!is_dir($imagesDir) && !mkdir($imagesDir, 0755, true) && !is_dir($imagesDir)) {
        fail("cannot create {$imagesDir}");
    }

    $downloaded = 0;
    foreach ($names as $name) {
        $path = $imagesDir . '/' . $name;
        $exists = is_file($path);
        $mayHaveChanged = $force || ($refreshAll && preg_match(CONTENT_NAMED_PATTERN, $name) !== 1);
        if ($exists && !$mayHaveChanged) {
            continue;
        }

        $contents = httpGet(sprintf(
            '%s/v2/dl/%s/?%s',
            $apiUrl,
            rawurlencode($name),
            http_build_query(['dbName' => DB_NAME, 'type' => 'images'])
        ), $insecure);
        checkImage($name, $contents);

        if ($exists && hash_file('sha256', $path) === hash('sha256', $contents)) {
            continue; // unchanged: leave the file (and git) alone
        }
        writeAtomically($path, $contents);
        $downloaded++;
    }

    return $downloaded;
}


$force = in_array('--force', array_slice($argv, 1), true);

$appDir = dirname(__DIR__);
$storageDir = rtrim(getenv('HAMTEST_STORAGE_DIR') ?: $appDir . '/filestorage', '/');
$target = $storageDir . '/hamtest.sqlite3';
$imagesDir = $storageDir . '/images';
$migrationFile = $appDir . '/config/hamtest-web-tables.sql';
$apiUrl = rtrim(getenv('HAMTEST_API_URL') ?: 'https://api.testy.cloud', '/');
$apiKey = getenv('HAMTEST_API_KEY') ?: fail('HAMTEST_API_KEY is not set');
$insecure = getenv('HAMTEST_API_INSECURE') === '1';
$dbVersion = getenv('HAMTEST_DB_VERSION') ?: 'latest';
if (preg_match('~^[a-z0-9-]+$~', $dbVersion) !== 1) {
    fail('HAMTEST_DB_VERSION may contain only lowercase letters, digits and hyphens');
}

// 1. which version does the admin have?
$info = json_decode(httpGet(
    $apiUrl . '/v2/getdatabaseversioninfo/?'
        . http_build_query(['dbName' => DB_NAME, 'dbVersion' => $dbVersion, 'apiKey' => $apiKey]),
    $insecure
), true);
$releasedVersion = (int)($info['version'] ?? 0);
if ($releasedVersion <= 0) {
    fail('the admin API returned no database version');
}

// 2. which one do we have? (the admin stores the version in PRAGMA user_version; our migration keeps it)
$localVersion = is_file($target) ? userVersion(openDb($target)) : 0;
if ($localVersion === $releasedVersion && !$force) {
    // the database is current; still make sure none of its images is missing (e.g. a deploy without them)
    $downloaded = syncImages(referencedImages(openDb($target)), $imagesDir, $apiUrl, $insecure, false, false);
    info("up to date ({$dbVersion} version {$releasedVersion})" . ($downloaded > 0 ? ", downloaded {$downloaded} missing images" : ''));
    exit(0);
}

// 3. download into a temporary file next to the target, so the final rename is atomic
$tmp = sprintf('%s.sync-%d.tmp', $target, getmypid());
register_shutdown_function(fn() => is_file($tmp) && unlink($tmp));

$downloadUrl = sprintf(
    '%s/v2/dl/%s.sqlite3/?%s',
    $apiUrl,
    DB_NAME,
    http_build_query(['dbName' => DB_NAME, 'type' => 'dataSourceFiles', 'dbVersion' => $dbVersion])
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

    $images = referencedImages($db);
    $db = null; // close before the rename
} catch (PDOException $e) {
    fail('adding the web tables failed: ' . $e->getMessage());
}

// 7. images first, so the new database never refers to an image that is not there yet
$downloaded = syncImages($images, $imagesDir, $apiUrl, $insecure, true, $force);

// 8. replace the live database, keeping its permissions
if (is_file($target)) {
    @chmod($tmp, fileperms($target) & 0777);
}
if (!rename($tmp, $target)) {
    fail("cannot replace {$target}");
}

info(sprintf(
    'updated from version %d to %s version %d, %d images (%d downloaded)',
    $localVersion,
    $dbVersion,
    $releasedVersion,
    count($images),
    $downloaded
));
