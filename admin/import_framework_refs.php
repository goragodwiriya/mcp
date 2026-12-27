<?php

declare (strict_types = 1);

$config = require dirname(__DIR__).'/config.php';
require_once dirname(__DIR__).'/tools/importer.php';

/**
 * @param array $argv
 * @return mixed
 */
function parseCliOptions(array $argv): array
{
    $options = [
        'only' => [],
        'dry-run' => false,
        'list-profiles' => false,
        'help' => false
    ];

    foreach (array_slice($argv, 1) as $arg) {
        if ($arg === '--dry-run') {
            $options['dry-run'] = true;
            continue;
        }
        if ($arg === '--list-profiles') {
            $options['list-profiles'] = true;
            continue;
        }
        if ($arg === '--help' || $arg === '-h') {
            $options['help'] = true;
            continue;
        }
        if (str_starts_with($arg, '--only=')) {
            $value = trim(substr($arg, 7));
            if ($value !== '') {
                $options['only'] = array_values(array_filter(array_map('trim', explode(',', $value))));
            }
        }
    }

    return $options;
}

function printUsage(): void
{
    echo "Usage: php admin/import_framework_refs.php [--only=profile1,profile2] [--dry-run] [--list-profiles]\n";
    echo "Profiles: kotchasan-docs, kotchasan-core, nowjs-source, nowjs-docs, kotchasan, nowjs, all\n";
}

/**
 * @param string $path
 * @param string $pattern
 * @param nullbool $recursive
 * @return mixed
 */
function scanImportSources(string $path, ?string $pattern = null, bool $recursive = true): array
{
    if (is_file($path)) {
        return [realpath($path) ?: $path];
    }

    if (!is_dir($path)) {
        return [];
    }

    $flags = FilesystemIterator::SKIP_DOTS;
    $iterator = $recursive
    ? new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, $flags))
    : new IteratorIterator(new DirectoryIterator($path));

    $sources = [];
    foreach ($iterator as $file) {
        if (!$file instanceof SplFileInfo || !$file->isFile()) {
            continue;
        }

        $filename = $file->getFilename();
        if ($pattern !== null && !fnmatch($pattern, $filename)) {
            continue;
        }

        $sources[] = $file->getPathname();
    }

    sort($sources);

    return $sources;
}

/**
 * @param PDO $pdo
 * @param array $job
 * @return mixed
 */
function deleteByJobSource(PDO $pdo, array $job): int
{
    $sources = scanImportSources(
        $job['path'],
        $job['pattern'] ?? null,
        $job['recursive'] ?? true
    );

    if (empty($sources)) {
        return 0;
    }

    // ลบเฉพาะแถวที่ importer สร้าง (title = ชื่อไฟล์ หรือ "ชื่อไฟล์ (ส่วนที่ i/n)")
    // บันทึกที่คนเขียนแล้วตั้ง source เป็นไฟล์ในชุดนี้ต้องไม่หาย
    $placeholders = implode(', ', array_fill(0, count($sources), '?'));
    $stmt = $pdo->prepare("DELETE FROM knowledge WHERE source IN ($placeholders)
        AND (title = SUBSTRING_INDEX(source, '/', -1) OR title LIKE CONCAT(SUBSTRING_INDEX(source, '/', -1), ' (ส่วนที่ %'))");
    $stmt->execute($sources);

    return $stmt->rowCount();
}

/**
 * @param array $jobs
 * @param array $profiles
 * @return mixed
 */
function filterJobsByProfiles(array $jobs, array $profiles): array
{
    if (empty($profiles) || in_array('all', $profiles, true)) {
        return $jobs;
    }

    return array_values(array_filter($jobs, /**
     * @return mixed
     */
        /**
         * @return mixed
         */
        static function (array $job) use ($profiles): bool {
            $jobProfiles = $job['profiles'] ?? [];
            foreach ($profiles as $profile) {
                if (in_array($profile, $jobProfiles, true)) {
                    return true;
                }
            }

            return false;
        }));
}

/**
 * @param string|null $tags
 * @return mixed
 */
function parseTagList(?string $tags): array
{
    if ($tags === null || trim($tags) === '') {
        return [];
    }

    $out = [];
    foreach (explode(',', $tags) as $tag) {
        $normalized = strtolower(trim($tag));
        $normalized = preg_replace('/[^a-z0-9:_-]+/', '-', $normalized) ?? $normalized;
        $normalized = trim($normalized, '-');
        if ($normalized !== '') {
            $out[$normalized] = true;
        }
    }

    return array_keys($out);
}

/**
 * @param array $tags
 */
function implodeTagList(array $tags): string
{
    $unique = [];
    foreach ($tags as $tag) {
        $normalized = strtolower(trim((string) $tag));
        $normalized = preg_replace('/[^a-z0-9:_-]+/', '-', $normalized) ?? $normalized;
        $normalized = trim($normalized, '-');
        if ($normalized !== '') {
            $unique[$normalized] = true;
        }
    }

    $tags = array_keys($unique);
    sort($tags);

    return implode(',', $tags);
}

/**
 * @param string $sourcePath
 * @param string $content
 * @param array $job
 * @return mixed
 */
function deriveFrameworkTopicTags(string $sourcePath, string $content, array $job): array
{
    $area = strtolower(trim((string) ($job['area'] ?? '')));
    $pathInfo = strtolower($sourcePath);
    $filename = strtolower(pathinfo($sourcePath, PATHINFO_FILENAME));
    $sample = strtolower(substr($content, 0, 6000));
    $haystack = trim($pathInfo.' '.$filename.' '.$area.' '.$sample);

    $signals = [];
    $topicPatterns = [
        'input' => ['/\binput\b/', '/\$_(get|post|request|cookie)\b/'],
        'validation' => ['/\bvalidator\b/', '/\bvalidate\b/', '/\bvalidation\b/', '/\bfilter\b/', '/\bsanitize\b/'],
        'sanitization' => ['/\bsanitize\b/', '/\bescape\b/', '/\bhtmlspecialchars\b/', '/\bclean\b/'],
        'csrf' => ['/\bcsrf\b/', '/\bnonce\b/', '/\btoken\b/'],
        'token' => ['/\btoken\b/', '/\bnonce\b/'],
        'query' => ['/\bquerybuilder\b/', '/\bquery\b/', '/\bprepare\b/', '/\bbind\b/', '/\bsql\b/'],
        'db' => ['/\bdatabase\b/', '/\bdb\b/', '/\bpdo\b/', '/\bmysqli\b/'],
        'response' => ['/\bresponse\b/', '/\becho\b/', '/\bprint\b/'],
        'view' => ['/\bview\b/', '/\btemplate\b/', '/\brender\b/', '/\bhtml\b/'],
        'security' => ['/security/', '/\bguard\b/', '/\bsanitize\b/', '/\bcsrf\b/', '/\bpermission\b/', '/innerhtml/'],
        'auth' => ['/\bauth\b/', '/\blogin\b/', '/\bpermission\b/'],
        'session' => ['/\bsession\b/', '/\blogin\b/', '/\bauth\b/'],
        'routing' => ['/\brouter\b/', '/\broute\b/', '/\brouting\b/', '/\bredirect\b/', '/\bnavigate\b/'],
        'guard' => ['/\bguard\b/', '/\bpermission\b/', '/\bauth\b/'],
        'api' => ['/\bapi\b/', '/\bfetch\b/', '/\bxmlhttprequest\b/', '/\brequest\b/', '/\bresponse\b/'],
        'service' => ['/\bservice\b/', '/\bfetch\b/', '/\brequest\b/'],
        'storage' => ['/\bstorage\b/', '/\blocalstorage\b/', '/\bsessionstorage\b/', '/\bcache\b/'],
        'state' => ['/\bstate\b/', '/\bstore\b/', '/\bstorage\b/'],
        'component' => ['/\bcomponent\b/', '/\bmanager\b/', '/\blifecycle\b/', '/\bwidget\b/'],
        'controller' => ['/\bcontroller\b/', '/\bhttp\b/', '/\brequest\b/', '/\bresponse\b/'],
        'build' => ['/\bbuild\b/', '/\bentry\b/', '/\bbundle\b/', '/\bcompile\b/', '/\bvite\b/', '/\bwebpack\b/'],
        'css' => ['/\bcss\b/', '/\btheme\b/', '/\bstyle\b/', '/\bvariable\b/'],
    ];

    if ($area !== '') {
        $signals[$area] = true;
    }

    foreach ($topicPatterns as $topic => $patterns) {
        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $haystack) === 1) {
                $signals[$topic] = true;
                break;
            }
        }
    }

    $tags = [];
    foreach (array_keys($signals) as $topic) {
        $tags[] = 'topic:'.$topic;
    }
    if ($area !== '') {
        $tags[] = 'area:'.$area;
    }

    return array_values(array_unique($tags));
}

/**
 * @param array $job
 * @param string $sourcePath
 * @param string $content
 */
function buildFrameworkImportTags(array $job, string $sourcePath, string $content): string
{
    $baseTags = parseTagList((string) ($job['tags'] ?? ''));
    $derivedTags = deriveFrameworkTopicTags($sourcePath, $content, $job);

    return implodeTagList(array_merge($baseTags, $derivedTags));
}

/**
 * @param ImporterTools $importer
 * @param array $job
 * @param array $sources
 */
function importFrameworkSources(ImporterTools $importer, array $job, array $sources): string
{
    if (empty($sources)) {
        return "⚠️ ไม่พบไฟล์ที่รองรับใน {$job['path']}";
    }

    $imported = 0;
    $skipped = 0;
    $errors = [];
    $log = [];

    foreach ($sources as $source) {
        $content = @file_get_contents($source);
        if ($content === false || trim($content) === '') {
            $skipped++;
            continue;
        }

        $args = $job;
        $args['path'] = $source;
        $args['tags'] = buildFrameworkImportTags($job, $source, $content);
        unset($args['profiles'], $args['pattern'], $args['recursive']);

        $result = $importer->handle('import_file', $args);
        if (str_starts_with($result, '❌')) {
            $errors[] = $result;
            continue;
        }

        $imported++;
        $log[] = '  ✅ '.basename($source).' ['.$args['tags'].']';
    }

    $out = "📥 Framework import สำเร็จ {$imported} ไฟล์";
    if ($skipped > 0) {
        $out .= ", ข้าม {$skipped} ไฟล์";
    }
    if (!empty($errors)) {
        $out .= ', ผิดพลาด '.count($errors).' ไฟล์';
    }

    $out .= " จาก {$job['path']}\n\n";
    $out .= implode("\n", array_slice($log, 0, 30));
    if (count($log) > 30) {
        $out .= "\n  ...และอีก ".(count($log) - 30).' ไฟล์';
    }
    if (!empty($errors)) {
        $out .= "\n\nErrors:\n".implode("\n", array_slice($errors, 0, 5));
    }

    return $out;
}

$availableProfiles = ['kotchasan-docs', 'kotchasan-core', 'nowjs-source', 'nowjs-docs', 'kotchasan', 'nowjs', 'all'];

function getFrameworkImportJobs(): array
{
    $kotchasanSourceJobs = [
        [
            'path' => '/mnt/Server/htdocs/now.js/adminframework/Kotchasan/Controller.php',
            'area' => 'controller',
            'tags' => 'kotchasan,source,core,controller,reference',
            'profiles' => ['kotchasan-core', 'kotchasan']
        ],
        [
            'path' => '/mnt/Server/htdocs/now.js/adminframework/Kotchasan/Model.php',
            'area' => 'model',
            'tags' => 'kotchasan,source,core,model,reference',
            'profiles' => ['kotchasan-core', 'kotchasan']
        ],
        [
            'path' => '/mnt/Server/htdocs/now.js/adminframework/Kotchasan/View.php',
            'area' => 'view',
            'tags' => 'kotchasan,source,core,view,reference',
            'profiles' => ['kotchasan-core', 'kotchasan']
        ],
        [
            'path' => '/mnt/Server/htdocs/now.js/adminframework/Kotchasan/Router.php',
            'area' => 'routing',
            'tags' => 'kotchasan,source,core,routing,reference',
            'profiles' => ['kotchasan-core', 'kotchasan']
        ],
        [
            'path' => '/mnt/Server/htdocs/now.js/adminframework/Kotchasan/Input.php',
            'area' => 'validation',
            'tags' => 'kotchasan,source,core,input,validation,reference',
            'profiles' => ['kotchasan-core', 'kotchasan']
        ],
        [
            'path' => '/mnt/Server/htdocs/now.js/adminframework/Kotchasan/Validator.php',
            'area' => 'validation',
            'tags' => 'kotchasan,source,core,validator,reference',
            'profiles' => ['kotchasan-core', 'kotchasan']
        ],
        [
            'path' => '/mnt/Server/htdocs/now.js/adminframework/Kotchasan/DB.php',
            'area' => 'query',
            'tags' => 'kotchasan,source,core,db,query,reference',
            'profiles' => ['kotchasan-core', 'kotchasan']
        ],
        [
            'path' => '/mnt/Server/htdocs/now.js/adminframework/Kotchasan/Database.php',
            'area' => 'query',
            'tags' => 'kotchasan,source,core,database,query,reference',
            'profiles' => ['kotchasan-core', 'kotchasan']
        ],
        [
            'path' => '/mnt/Server/htdocs/now.js/adminframework/Kotchasan/Template.php',
            'area' => 'view',
            'tags' => 'kotchasan,source,core,template,reference',
            'profiles' => ['kotchasan-core', 'kotchasan']
        ],
        [
            'path' => '/mnt/Server/htdocs/now.js/adminframework/Kotchasan/Session.php',
            'area' => 'authentication',
            'tags' => 'kotchasan,source,core,session,reference',
            'profiles' => ['kotchasan-core', 'kotchasan']
        ],
        [
            'path' => '/mnt/Server/htdocs/now.js/adminframework/Kotchasan/Login.php',
            'area' => 'authentication',
            'tags' => 'kotchasan,source,core,login,reference',
            'profiles' => ['kotchasan-core', 'kotchasan']
        ],
        [
            'path' => '/mnt/Server/htdocs/now.js/adminframework/Kotchasan/Http',
            'area' => 'controller',
            'pattern' => '*.php',
            'recursive' => true,
            'tags' => 'kotchasan,source,core,http,reference',
            'profiles' => ['kotchasan-core', 'kotchasan']
        ],
        [
            'path' => '/mnt/Server/htdocs/now.js/adminframework/Kotchasan/QueryBuilder',
            'area' => 'query',
            'pattern' => '*.php',
            'recursive' => true,
            'tags' => 'kotchasan,source,core,querybuilder,reference',
            'profiles' => ['kotchasan-core', 'kotchasan']
        ]
    ];

    $jobs = [
        [
            'path' => '/mnt/Server/htdocs/now.js/Kotchasan.docs/docs',
            'pattern' => '*.md',
            'recursive' => true,
            'scope_type' => 'framework',
            'scope_name' => 'Kotchasan',
            'area' => 'docs',
            'kind' => 'reference',
            'confidence' => 'doc-based',
            'source_type' => 'doc',
            'tags' => 'kotchasan,docs,reference',
            'profiles' => ['kotchasan-docs', 'kotchasan']
        ],
        // ซอร์สของ Now.js = Now/Now.js + Now/js/ ของ adminframework (Now/dist เป็นผล build ไม่ import)
        [
            'path' => '/mnt/Server/htdocs/now.js/adminframework/Now/Now.js',
            'pattern' => '*.js',
            'recursive' => false,
            'scope_type' => 'framework',
            'scope_name' => 'Now.js',
            'area' => 'component',
            'kind' => 'reference',
            'confidence' => 'source-validated',
            'source_type' => 'source_code',
            'tags' => 'nowjs,source,reference',
            'profiles' => ['nowjs-source', 'nowjs']
        ],
        [
            'path' => '/mnt/Server/htdocs/now.js/adminframework/Now/js',
            'pattern' => '*.js',
            'recursive' => true,
            'scope_type' => 'framework',
            'scope_name' => 'Now.js',
            'area' => 'component',
            'kind' => 'reference',
            'confidence' => 'source-validated',
            'source_type' => 'source_code',
            'tags' => 'nowjs,source,reference',
            'profiles' => ['nowjs-source', 'nowjs']
        ],
        [
            'path' => '/mnt/Server/htdocs/now.js/Now.docs/docs',
            'pattern' => '*.md',
            'recursive' => true,
            'scope_type' => 'framework',
            'scope_name' => 'Now.js',
            'area' => 'docs',
            'kind' => 'reference',
            'confidence' => 'doc-based',
            'source_type' => 'doc',
            'tags' => 'nowjs,docs,reference',
            'profiles' => ['nowjs-docs', 'nowjs']
        ]
    ];

    foreach ($kotchasanSourceJobs as $job) {
        $jobs[] = array_merge([
            'pattern' => '*.php',
            'recursive' => false,
            'scope_type' => 'framework',
            'scope_name' => 'Kotchasan',
            'kind' => 'reference',
            'confidence' => 'source-validated',
            'source_type' => 'source_code'
        ], $job);
    }

    return $jobs;
}

$argv = $argv ?? [];
$isDirectCliExecution = PHP_SAPI === 'cli'
&& isset($argv[0])
&& realpath((string) $argv[0]) === __FILE__;

if (!$isDirectCliExecution) {
    return;
}

$cli = parseCliOptions($argv);

$dsn = sprintf(
    'mysql:host=%s;port=%d;dbname=%s;charset=%s',
    $config['db']['host'],
    $config['db']['port'],
    $config['db']['dbname'],
    $config['db']['charset']
);

$pdo = new PDO($dsn, $config['db']['user'], $config['db']['pass'], [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::MYSQL_ATTR_INIT_COMMAND => 'SET NAMES utf8mb4'
]);

$importer = new ImporterTools($pdo, $config);

if ($cli['help']) {
    printUsage();
    exit(0);
}

if ($cli['list-profiles']) {
    echo implode("\n", $availableProfiles)."\n";
    exit(0);
}

if ($cli['only']) {
    $invalidProfiles = array_values(array_diff($cli['only'], $availableProfiles));
    if ($invalidProfiles) {
        fwrite(STDERR, 'Unknown profile(s): '.implode(', ', $invalidProfiles)."\n");
        printUsage();
        exit(1);
    }
}

$jobs = getFrameworkImportJobs();
$jobs = filterJobsByProfiles($jobs, $cli['only']);

if (empty($jobs)) {
    echo "No jobs matched the selected profile(s).\n";
    exit(0);
}

foreach ($jobs as $job) {
    echo "Importing {$job['scope_name']} from {$job['path']}...\n";
    $sources = scanImportSources(
        $job['path'],
        $job['pattern'] ?? null,
        $job['recursive'] ?? true
    );

    if ($cli['dry-run']) {
        echo '🧪 Dry run: handler='.(is_dir($job['path']) ? 'import_directory' : 'import_file');
        echo ', matched_sources='.count($sources);
        echo ', profiles='.(isset($job['profiles']) ? implode(',', $job['profiles']) : 'none')."\n\n";
        continue;
    }

    // ตรวจก่อนลบ ไม่อย่างนั้นความรู้เดิมหายโดยไม่มีของใหม่มาแทน
    if (($denied = $importer->guardPath($job['path'])) !== null) {
        echo $denied."\n\n";
        continue;
    }

    $deleted = deleteByJobSource($pdo, $job);
    if ($deleted > 0) {
        echo "♻️  Refreshed $deleted existing chunk(s) for source set\n";
    }
    $result = importFrameworkSources($importer, $job, $sources);
    echo $result."\n\n";
}

echo $cli['dry-run']
? "Framework reference import dry run completed.\n"
: "Framework reference import completed.\n";
