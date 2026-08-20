<?php
/**
 * Unit/integration test — ToolSchemaNormalizer, ToolArgsValidator, and
 * Dispatcher wiring (validation must run before a handler is invoked).
 */
declare (strict_types = 1);

require_once __DIR__.'/../tools/schema_guard.php';
require_once __DIR__.'/../dispatcher.php';

$config = require __DIR__.'/../config.php';
$dsn = sprintf(
    'mysql:host=%s;port=%d;dbname=%s;charset=%s',
    $config['db']['host'], $config['db']['port'], $config['db']['dbname'], $config['db']['charset']
);
$pdo = new PDO($dsn, $config['db']['user'], $config['db']['pass'], [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
]);

$pass = 0;
$fail = 0;
function check(string $label, bool $condition, string $details = ''): void
{
    global $pass, $fail;
    if ($condition) {
        echo "  ✅ PASS: $label\n";
        $pass++;
    } else {
        echo "  ❌ FAIL: $label".($details !== '' ? "\n     $details" : '')."\n";
        $fail++;
    }
}

echo "=== [1] ToolSchemaNormalizer ===\n";

$normalized = ToolSchemaNormalizer::normalize([
    'type' => 'object',
    'properties' => [
        'query' => ['type' => 'string'],
        'limit' => ['type' => 'integer']
    ]
]);
check('missing required defaults to []', $normalized['required'] === []);
check('additionalProperties defaults to false', $normalized['additionalProperties'] === false);

$emptySchema = ToolSchemaNormalizer::normalize(['type' => 'object', 'properties' => (object) []]);
check('empty properties still encodes as JSON {}', json_encode($emptySchema['properties']) === '{}');

$oneOfSchema = ToolSchemaNormalizer::normalize([
    'type' => 'object',
    'properties' => [
        'done' => [
            'description' => 'x',
            'oneOf' => [['type' => 'string'], ['type' => 'array', 'items' => ['type' => 'string']]]
        ]
    ]
]);
check('oneOf property is not forced to type=string', !isset($oneOfSchema['properties']['done']['type']));

$bareSchema = ToolSchemaNormalizer::normalize([
    'type' => 'object',
    'properties' => ['note' => ['description' => 'no type declared']]
]);
check('bare property (no type/oneOf) defaults to string', $bareSchema['properties']['note']['type'] === 'string');

echo "\n=== [2] ToolArgsValidator — safe coercion ===\n";

$schema = ToolSchemaNormalizer::normalize([
    'type' => 'object',
    'properties' => [
        'query' => ['type' => 'string'],
        'limit' => ['type' => 'integer'],
        'track_usage' => ['type' => 'boolean'],
        'status' => ['type' => 'string', 'enum' => ['active', 'deprecated']]
    ],
    'required' => ['query']
]);

$coerced = ToolArgsValidator::validate('demo_tool', $schema, [
    'query' => 'hello', 'limit' => '10', 'track_usage' => 'true'
]);
check('numeric string coerced to int', $coerced['limit'] === 10);
check('"true" string coerced to bool true', $coerced['track_usage'] === true);

echo "\n=== [3] ToolArgsValidator — validation errors ===\n";

try {
    ToolArgsValidator::validate('demo_tool', $schema, ['limit' => 5]);
    check('missing required field throws', false);
} catch (ToolValidationException $e) {
    check('missing required field throws', str_contains($e->getMessage(), "Missing required field: 'query'"));
}

try {
    ToolArgsValidator::validate('demo_tool', $schema, ['query' => 'x', 'scop_type' => 'framework']);
    check('unknown field throws with close-match suggestion', false);
} catch (ToolValidationException $e) {
    $msg = $e->getMessage();
    check('unknown field throws with close-match suggestion',
        str_contains($msg, "Unknown field: 'scop_type'"));
}

try {
    ToolArgsValidator::validate('demo_tool', $schema, ['query' => 'x', 'limit' => 'abc']);
    check('non-numeric string for integer field throws', false);
} catch (ToolValidationException $e) {
    check('non-numeric string for integer field throws', str_contains($e->getMessage(), "Invalid type for 'limit'"));
}

try {
    ToolArgsValidator::validate('demo_tool', $schema, ['query' => 'x', 'status' => 'archived']);
    check('invalid enum value throws', false);
} catch (ToolValidationException $e) {
    check('invalid enum value throws', str_contains($e->getMessage(), "Invalid value for 'status'"));
}

// oneOf field accepts both shapes without forcing a type
$handoffSchema = ToolSchemaNormalizer::normalize([
    'type' => 'object',
    'properties' => [
        'project' => ['type' => 'string'],
        'done' => [
            'oneOf' => [['type' => 'string'], ['type' => 'array', 'items' => ['type' => 'string']]]
        ]
    ],
    'required' => ['project']
]);
$r1 = ToolArgsValidator::validate('handoff_save', $handoffSchema, ['project' => 'p', 'done' => 'did a thing']);
$r2 = ToolArgsValidator::validate('handoff_save', $handoffSchema, ['project' => 'p', 'done' => ['a', 'b']]);
check('oneOf field accepts string variant', $r1['done'] === 'did a thing');
check('oneOf field accepts array variant', $r2['done'] === ['a', 'b']);

echo "\n=== [4] Dispatcher wiring — validation runs before the handler ===\n";

$dispatcher = new Dispatcher($pdo, $config);

$result = $dispatcher->callTool('knowledge_search', ['query' => 'hello', 'limit' => '3']);
check('valid (coerced) args reach the handler and succeed',
    !($result['isError'] ?? false) && !empty($result['content'][0]['text'] ?? ''), json_encode($result));

try {
    $dispatcher->callTool('knowledge_search', ['query' => 'hello', 'scop_type' => 'framework']);
    check('dispatcher throws ToolValidationException for unknown field', false);
} catch (ToolValidationException $e) {
    check('dispatcher throws ToolValidationException for unknown field', str_contains($e->getMessage(), 'scop_type'));
}

$toolList = $dispatcher->listTools();
$knowledgeSearchDef = null;
foreach ($toolList as $tool) {
    if ($tool['name'] === 'knowledge_search') {
        $knowledgeSearchDef = $tool;
        break;
    }
}
check('tools/list exposes normalized inputSchema (additionalProperties=false)',
    ($knowledgeSearchDef['inputSchema']['additionalProperties'] ?? null) === false);

$dbListProfilesDef = null;
foreach ($toolList as $tool) {
    if ($tool['name'] === 'db_list_profiles') {
        $dbListProfilesDef = $tool;
        break;
    }
}
check('zero-property tool schema still encodes properties as {}',
    $dbListProfilesDef !== null && json_encode($dbListProfilesDef['inputSchema']['properties']) === '{}',
    json_encode($dbListProfilesDef['inputSchema'] ?? null));

echo "\n---------------------------------------------\n";
echo "ผลการทดสอบ: ผ่าน $pass | ล้มเหลว $fail | รวม ".($pass + $fail)."\n";
echo "---------------------------------------------\n";
exit($fail > 0 ? 1 : 0);
