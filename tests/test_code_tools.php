<?php
/**
 * Integration test — code generation, pattern/context/file tools, and evolution routing
 */
declare (strict_types = 1);

$config = require __DIR__.'/../config.php';
$testDb = $config['db']['dbname'].'_code_tools_test';

$rootDsn = sprintf('mysql:host=%s;port=%d', $config['db']['host'], $config['db']['port']);
$pdoRoot = new PDO($rootDsn, $config['db']['user'], $config['db']['pass'], [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION
]);
$pdoRoot->exec("DROP DATABASE IF EXISTS `{$testDb}`");
$pdoRoot->exec("CREATE DATABASE `{$testDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

$testDsn = sprintf(
    'mysql:host=%s;port=%d;dbname=%s;charset=%s',
    $config['db']['host'],
    $config['db']['port'],
    $testDb,
    $config['db']['charset']
);
$pdo = new PDO($testDsn, $config['db']['user'], $config['db']['pass'], [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
]);

$rawSchema = file_get_contents(__DIR__.'/../db/schema.sql');
$filteredSchema = preg_replace('/CREATE DATABASE.*?;|USE\s+[^;]+;/i', '', (string) $rawSchema);
foreach (array_filter(array_map('trim', explode(';', (string) $filteredSchema))) as $statement) {
    $pdo->exec($statement);
}

require_once __DIR__.'/../dispatcher.php';

$testConfig = $config;
$testConfig['db']['dbname'] = $testDb;
$testConfig['file_context'] = [
    'allowed_paths' => [realpath(__DIR__.'/../tools'), realpath(__DIR__)]
];
$testConfig['run_code'] = [
    'enabled' => true,
    'allowed_paths' => [realpath(__DIR__)],
    'timeout_seconds' => 3
];
$dispatcher = new Dispatcher($pdo, $testConfig);

$pass = 0;
$fail = 0;

function assert_true_code(string $label, bool $condition, string $details = ''): void
{
    global $pass, $fail;
    if ($condition) {
        echo "  ✅ PASS: $label\n";
        $pass++;
        return;
    }

    echo "  ❌ FAIL: $label";
    if ($details !== '') {
        echo "\n     $details";
    }
    echo "\n";
    $fail++;
}

/**
 * @param string $label
 * @param string $haystack
 * @param string $needle
 */
function assert_contains_code(string $label, string $haystack, string $needle): void
{
    assert_true_code($label, str_contains($haystack, $needle), "expected to contain: $needle\n     got: $haystack");
}

/**
 * @param Dispatcher $dispatcher
 * @param string $tool
 * @param array $args
 * @return mixed
 */
function call_tool_code(Dispatcher $dispatcher, string $tool, array $args): string
{
    return $dispatcher->callTool($tool, $args)['content'][0]['text'];
}

echo "\n=== [1] tools list covers coding workflow ===\n";
$toolNames = array_column($dispatcher->listTools(), 'name');
foreach ([
    'code_template_resolve',
    'code_plan',
    'code_validate',
    'security_scan',
    'run_code',
    'error_learn',
    'cross_project_insight',
    'code_mode',
    'pattern_apply',
    'context_rank',
    'file_context_get',
    'auto_promote',
    'code_diff_apply'
] as $toolName) {
    assert_true_code("tool registered: $toolName", in_array($toolName, $toolNames, true));
}

echo "\n=== [2a] auto_promote supports MariaDB LIMIT values ===\n";
$snippetName = 'auto-promote-limit-regression';
call_tool_code($dispatcher, 'snippet_save', [
    'name' => $snippetName,
    'content' => 'return true;',
    'language' => 'php',
    'tags' => 'test,auto-promote'
]);
$pdo->exec("UPDATE snippets SET usage_count = 5 WHERE name = 'auto-promote-limit-regression'");

$autoPromoteDryRun = call_tool_code($dispatcher, 'auto_promote', [
    'source' => 'snippet',
    'threshold' => 5,
    'dry_run' => true,
    'max_promote' => 1
]);
assert_contains_code('auto_promote dry-run returns candidate', $autoPromoteDryRun, $snippetName);

$autoPromoteResult = call_tool_code($dispatcher, 'auto_promote', [
    'source' => 'snippet',
    'threshold' => 5,
    'max_promote' => 1
]);
assert_contains_code('auto_promote promotes candidate', $autoPromoteResult, 'Promoted : 1');
assert_true_code(
    'auto_promote creates pattern',
    (bool) $pdo->query("SELECT id FROM patterns WHERE name = 'snippet_auto_promote_limit_regression'")->fetchColumn()
);

echo "\n=== [2b] template resolve merges project/global context ===\n";
call_tool_code($dispatcher, 'global_remember', [
    'key' => 'php_style',
    'value' => 'declare(strict_types=1) in new PHP files',
    'category' => 'standard',
    'priority' => 300
]);
call_tool_code($dispatcher, 'project_remember', [
    'project' => 'alpha',
    'key' => 'framework',
    'value' => 'Kotchasan'
]);
call_tool_code($dispatcher, 'project_remember', [
    'project' => 'alpha',
    'key' => 'table_prefix',
    'value' => 'app_'
]);
call_tool_code($dispatcher, 'knowledge_add', [
    'title' => 'Kotchasan controller convention',
    'content' => 'Controllers keep validation close to the action and use prepared statements for queries.',
    'scope_type' => 'framework',
    'scope_name' => 'Kotchasan',
    'area' => 'controller',
    'kind' => 'canonical',
    'confidence' => 'source-validated',
    'status' => 'active',
    'source_type' => 'user_note'
]);
call_tool_code($dispatcher, 'knowledge_add', [
    'title' => 'Kotchasan Input security reference',
    'content' => 'Use Kotchasan Input and Validator helpers before reading POST data directly.',
    'tags' => 'kotchasan,input,validation,security,post',
    'scope_type' => 'framework',
    'scope_name' => 'Kotchasan',
    'area' => 'validation',
    'kind' => 'reference',
    'confidence' => 'source-validated',
    'status' => 'active',
    'source_type' => 'user_note'
]);
call_tool_code($dispatcher, 'knowledge_add', [
    'title' => 'Now.js security manager reference',
    'content' => 'Use Now.js security managers and service managers when fetching data or injecting UI updates.',
    'tags' => 'nowjs,security,manager,service,api,sanitization',
    'scope_type' => 'framework',
    'scope_name' => 'Now.js',
    'area' => 'component',
    'kind' => 'reference',
    'confidence' => 'source-validated',
    'status' => 'active',
    'source_type' => 'user_note'
]);

$templateSave = call_tool_code($dispatcher, 'code_template_save', [
    'template_name' => 'php_controller_crud',
    'language' => 'php',
    'content' => "<?php\nclass {{Entity}}Controller\n{\n    public function create(): void\n    {\n        \$table = '{{table}}';\n        \$framework = '{{framework}}';\n        \$prefix = '{{mem:table_prefix}}';\n        \$style = '{{global:php_style}}';\n    }\n}\n",
    'description' => 'PHP controller template',
    'scope_name' => 'Kotchasan',
    'tags' => 'controller,crud'
]);
assert_contains_code('template saved', $templateSave, 'php_controller_crud');

$resolvedKnowledge = call_tool_code($dispatcher, 'code_template_resolve', [
    'template' => 'php_controller_crud',
    'entity' => 'ProductCategory',
    'project_name' => 'alpha',
    'extra' => json_encode(['table' => 'product_categories'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
]);
assert_contains_code('knowledge source selected', $resolvedKnowledge, 'Template source: knowledge');
assert_contains_code('entity keeps PascalCase', $resolvedKnowledge, 'class ProductCategoryController');
assert_true_code('PascalCase bug fixed', !str_contains($resolvedKnowledge, 'ProductcategoryController'), $resolvedKnowledge);
assert_contains_code('framework pulled from project memory', $resolvedKnowledge, "\$framework = 'Kotchasan';");
assert_contains_code('project memory placeholder replaced', $resolvedKnowledge, "\$prefix = 'app_';");
assert_contains_code('global memory placeholder replaced', $resolvedKnowledge, 'declare(strict_types=1) in new PHP files');
assert_contains_code('strict_types injected automatically', $resolvedKnowledge, 'declare(strict_types=1);');
assert_contains_code('validation summary appended', $resolvedKnowledge, 'Code Validate [php]');
assert_contains_code('related knowledge included', $resolvedKnowledge, 'Relevant knowledge');

echo "\n=== [3] code plan sees templates and framework context ===\n";
$plan = call_tool_code($dispatcher, 'code_plan', [
    'goal' => 'create product category module CRUD',
    'project_name' => 'alpha',
    'framework' => 'Kotchasan',
    'language' => 'php'
]);
assert_contains_code('plan references framework conventions', $plan, 'ตรวจสอบ Kotchasan conventions');
assert_contains_code('plan lists saved template', $plan, 'code_template_resolve template=php_controller_crud entity=YourEntity');

echo "\n=== [4] pattern and snippet fallback resolve ===\n";
call_tool_code($dispatcher, 'pattern_save', [
    'name' => 'php_model_crud',
    'title' => 'PHP model CRUD',
    'language' => 'php',
    'example_output' => "class {{Entity}}Model\n{\n    public const TABLE = '{{table}}';\n}\n",
    'scope_name' => 'Kotchasan',
    'confidence' => 'source-validated'
]);
$resolvedPattern = call_tool_code($dispatcher, 'code_template_resolve', [
    'template' => 'php_model_crud',
    'entity' => 'User',
    'framework' => 'Kotchasan'
]);
assert_contains_code('pattern source selected', $resolvedPattern, 'Template source: pattern');
assert_contains_code('pattern entity resolved', $resolvedPattern, 'class UserModel');
assert_contains_code('pattern table default derived', $resolvedPattern, "public const TABLE = 'users';");

call_tool_code($dispatcher, 'snippet_save', [
    'name' => 'php_route_template',
    'content' => "Route::post('/{{entity_kebab}}', [{{Entity}}Controller::class, 'create']);",
    'language' => 'php',
    'tags' => 'template,route'
]);
$resolvedSnippet = call_tool_code($dispatcher, 'code_template_resolve', [
    'template' => 'php_route_template',
    'entity' => 'OrderItem'
]);
assert_contains_code('snippet source selected', $resolvedSnippet, 'Template source: snippet');
assert_contains_code('snippet placeholder resolved', $resolvedSnippet, "/order-item");

echo "\n=== [5] file context works with allowed paths ===\n";
$fileContext = call_tool_code($dispatcher, 'file_context_get', [
    'path' => realpath(__DIR__.'/../tools/code_gen.php'),
    'preview_lines' => 3
]);
assert_contains_code('file_context_get returns summary', $fileContext, 'File Context:');
assert_contains_code('file_context extracts class name', $fileContext, 'CodeGenTools');
$siblingPath = dirname(realpath(__DIR__.'/../tools')).'/tools-sibling/code_gen.php';
$blockedFileContext = call_tool_code($dispatcher, 'file_context_get', [
    'path' => $siblingPath
]);
assert_contains_code('file_context rejects sibling path prefix', $blockedFileContext, 'Path ไม่ได้รับอนุญาต');

echo "\n=== [6] evolution tools are reachable via dispatcher ===\n";
$diff = call_tool_code($dispatcher, 'code_diff', [
    'original_code' => "alpha\n",
    'new_code' => "alpha\nbeta\n",
    'filename' => 'demo.php'
]);
assert_contains_code('code_diff routed correctly', $diff, 'Code Diff: demo.php');
assert_contains_code('code_diff includes added line', $diff, '+beta');

$applied = call_tool_code($dispatcher, 'code_diff_apply', [
    'original_code' => "alpha\n",
    'diff' => "@@ -1,1 +1,2 @@\n alpha\n+beta\n"
]);
assert_contains_code('code_diff_apply routed correctly', $applied, 'Diff Applied สำเร็จ');
assert_contains_code('code_diff_apply returns merged code', $applied, "alpha\nbeta");

echo "\n=== [7] security scan, runtime feedback, and orchestration ===\n";
$securityScan = call_tool_code($dispatcher, 'security_scan', [
    'language' => 'php',
    'framework' => 'Kotchasan',
    'code' => "<?php\n echo \$_GET['name'];\n <form method=\"post\"></form>\n"
]);
assert_contains_code('security_scan routed correctly', $securityScan, 'Security Scan [php]');
assert_contains_code('security_scan detects xss', $securityScan, 'XSS risk');
assert_contains_code('security_scan detects csrf', $securityScan, 'CSRF risk');
assert_contains_code('security_scan includes knowledge-driven Kotchasan reference', $securityScan, 'Kotchasan Input security reference');

$kotchasanValidate = call_tool_code($dispatcher, 'code_validate', [
    'language' => 'php',
    'framework' => 'Kotchasan',
    'code' => "<?php\nclass DemoController { public function save() { echo \$_POST['name']; \$db->query(\"SELECT * FROM users WHERE id = \$id\"); } }"
]);
assert_contains_code('code_validate includes Kotchasan input rule', $kotchasanValidate, 'Input/Validator flow');
assert_contains_code('code_validate includes Kotchasan query rule', $kotchasanValidate, 'query builder/model patterns');

$nowjsSecurity = call_tool_code($dispatcher, 'security_scan', [
    'language' => 'js',
    'framework' => 'Now.js',
    'code' => "const html = userInput;\ncontainer.innerHTML = html;\nfetch('/api/users');\nlocalStorage.setItem('auth', token);\nwindow.location.href = '/login';\n"
]);
assert_contains_code('security_scan includes Now.js manager guidance', $nowjsSecurity, 'service/state/security managers');
assert_contains_code('security_scan includes Now.js routing guidance', $nowjsSecurity, 'routing/guard managers');
assert_contains_code('security_scan includes knowledge-driven Now.js reference', $nowjsSecurity, 'Now.js security manager reference');

$runtimeFile = __DIR__.'/tmp_run_code.php';
file_put_contents($runtimeFile, "<?php\ndeclare(strict_types=1);\necho 'run-ok';\n");
$runCode = call_tool_code($dispatcher, 'run_code', [
    'file' => $runtimeFile,
    'language' => 'php'
]);
assert_contains_code('run_code executes file', $runCode, 'run-ok');
assert_contains_code('run_code reports exit code', $runCode, 'Exit code: 0');
@unlink($runtimeFile);

$learned = call_tool_code($dispatcher, 'error_learn', [
    'error' => 'Undefined index user_id',
    'project_name' => 'alpha',
    'framework' => 'Kotchasan'
]);
assert_contains_code('error_learn saves runtime gotcha', $learned, 'Runtime error learned');
assert_contains_code('error_learn marks runtime verified', $learned, 'runtime-verified');
$lesson = [
    'project_name' => 'alpha', 'verification' => 'source', 'error' => 'tpl-inline-script',
    'lesson' => 'nowjslesson', 'fix' => 'Move handler to admin.js'
];
call_tool_code($dispatcher, 'error_learn', $lesson);
call_tool_code($dispatcher, 'error_learn', $lesson);
$nextSession = new Dispatcher($pdo, $testConfig);
$search = ['query' => 'nowjslesson', 'kind' => 'gotcha', 'project_name' => 'alpha'];
$found = call_tool_code($nextSession, 'knowledge_search', $search);
assert_contains_code('source verification', $found, 'source-validated');
assert_true_code('deduplicated lesson', substr_count($found, 'Move handler to admin.js') === 1);
$search['project_name'] = 'beta';
assert_true_code('lesson scoped to project', !str_contains(call_tool_code($nextSession, 'knowledge_search', $search), 'Move handler'));

call_tool_code($dispatcher, 'project_remember', [
    'project' => 'beta',
    'key' => 'framework',
    'value' => 'Now.js'
]);
call_tool_code($dispatcher, 'project_remember', [
    'project' => 'beta',
    'key' => 'auth_pattern',
    'value' => 'session_guard'
]);
call_tool_code($dispatcher, 'knowledge_add', [
    'title' => 'Beta auth pattern',
    'content' => 'Beta project uses session_guard middleware with explicit login throttling.',
    'scope_type' => 'project',
    'scope_name' => 'beta',
    'project_name' => 'beta',
    'area' => 'auth',
    'kind' => 'pattern',
    'confidence' => 'source-validated',
    'status' => 'active',
    'source_type' => 'user_note'
]);

$crossInsight = call_tool_code($dispatcher, 'cross_project_insight', [
    'query' => 'auth',
    'exclude_project' => 'alpha',
    'limit' => 3
]);
assert_contains_code('cross_project_insight finds other project', $crossInsight, 'beta');
assert_contains_code('cross_project_insight includes matched memory', $crossInsight, 'auth_pattern: session_guard');

$modeBuild = call_tool_code($dispatcher, 'code_mode', [
    'mode' => 'build',
    'goal' => 'create user auth module',
    'project_name' => 'alpha',
    'framework' => 'Kotchasan',
    'template' => 'php_controller_crud',
    'entity' => 'User'
]);
assert_contains_code('code_mode build includes plan', $modeBuild, 'Code Plan: create user auth module');
assert_contains_code('code_mode build includes starter code', $modeBuild, 'Template Resolved');

$modeDebug = call_tool_code($dispatcher, 'code_mode', [
    'mode' => 'debug',
    'project_name' => 'alpha',
    'framework' => 'Kotchasan',
    'error' => 'Undefined index user_id',
    'code' => "<?php\n echo \$_GET['name'];\n",
    'remember' => true
]);
assert_contains_code('code_mode debug includes related gotchas', $modeDebug, 'Related Gotchas');
assert_contains_code('code_mode debug can persist error', $modeDebug, 'Runtime error learned');

echo "\n=== [8] code_mode integrates file context and diff ===\n";
$refactorFile = __DIR__.'/tmp_refactor_sample.php';
$originalRefactorCode = "<?php\ndeclare(strict_types=1);\n\nclass SampleController\n{\n    public function index(): void\n    {\n        echo 'ok';\n    }\n}\n";
$proposedRefactorCode = "<?php\ndeclare(strict_types=1);\n\nclass SampleController\n{\n    public function index(): void\n    {\n        echo 'ok';\n    }\n\n    public function show(): void\n    {\n        echo 'show';\n    }\n}\n";
file_put_contents($refactorFile, $originalRefactorCode);
$modeRefactor = call_tool_code($dispatcher, 'code_mode', [
    'mode' => 'refactor',
    'file' => $refactorFile,
    'language' => 'php',
    'framework' => 'Kotchasan',
    'proposed_code' => $proposedRefactorCode
]);
assert_contains_code('code_mode refactor includes file context', $modeRefactor, 'File Context');
assert_contains_code('code_mode refactor includes diff packet', $modeRefactor, 'Code Diff: tmp_refactor_sample.php');
assert_contains_code('code_mode refactor diff shows new method', $modeRefactor, '+    public function show(): void');

$modeAutoRefactor = call_tool_code($dispatcher, 'code_mode', [
    'mode' => 'refactor',
    'file' => $refactorFile,
    'language' => 'php',
    'framework' => 'Kotchasan',
    'goal' => 'controller crud'
]);
assert_contains_code('code_mode refactor auto candidate section exists', $modeAutoRefactor, 'Auto Candidate');
assert_contains_code('code_mode refactor infers template from goal', $modeAutoRefactor, 'Template: php_controller_crud');
assert_contains_code('code_mode refactor infers entity from file context', $modeAutoRefactor, 'Entity: Sample');
assert_contains_code('code_mode refactor auto diff packet exists', $modeAutoRefactor, 'Code Diff: tmp_refactor_sample.php');

$modeExplain = call_tool_code($dispatcher, 'code_mode', [
    'mode' => 'explain',
    'file' => $refactorFile,
    'language' => 'php',
    'framework' => 'Kotchasan',
    'proposed_code' => $proposedRefactorCode
]);
assert_contains_code('code_mode explain includes file context', $modeExplain, 'File Context');
assert_contains_code('code_mode explain includes diff snapshot', $modeExplain, 'Diff Snapshot');

$modeAutoExplain = call_tool_code($dispatcher, 'code_mode', [
    'mode' => 'explain',
    'file' => $refactorFile,
    'language' => 'php',
    'framework' => 'Kotchasan',
    'goal' => 'controller crud'
]);
assert_contains_code('code_mode explain auto candidate exists', $modeAutoExplain, 'Auto Candidate');
assert_contains_code('code_mode explain template inferred from goal', $modeAutoExplain, 'Template selection: inferred from goal');
@unlink($refactorFile);

$pdoRoot->exec("DROP DATABASE IF EXISTS `{$testDb}`");

echo "\n".str_repeat('─', 45)."\n";
echo "ผลการทดสอบ: ผ่าน $pass | ล้มเหลว $fail | รวม ".($pass + $fail)."\n";
echo str_repeat('─', 45)."\n";
exit($fail > 0 ? 1 : 0);
