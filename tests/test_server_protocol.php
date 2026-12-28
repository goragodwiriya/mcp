<?php
/**
 * Integration test — MCP stdio JSON-RPC protocol behavior.
 */
declare (strict_types = 1);

$server = realpath(__DIR__.'/../server.php');
$command = escapeshellarg(PHP_BINARY).' '.escapeshellarg($server);
$descriptors = [
    0 => ['pipe', 'r'],
    1 => ['pipe', 'w'],
    2 => ['pipe', 'w']
];
$process = proc_open($command, $descriptors, $pipes, dirname($server));
if (!is_resource($process)) {
    fwrite(STDERR, "Unable to start MCP server\n");
    exit(1);
}

$requests = [
    // 0: notification — ไม่มี response
    ['jsonrpc' => '2.0', 'method' => 'ping'],
    // response 1: invalid params
    ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping', 'params' => 'invalid'],
    // response 2: valid ping
    ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'ping'],
    // response 3: missing jsonrpc
    ['id' => 3, 'method' => 'ping'],
    // response 4: tools/list ก่อน initialize
    ['jsonrpc' => '2.0', 'id' => 4, 'method' => 'tools/list'],
    // response 5: initialize (ขอ protocol เวอร์ชันเก่าที่รองรับ — server ต้อง echo กลับ)
    ['jsonrpc' => '2.0', 'id' => 5, 'method' => 'initialize', 'params' => [
        'protocolVersion' => '2024-11-05',
        'capabilities' => [],
        'clientInfo' => ['name' => 'protocol-test', 'version' => '1']
    ]],
    // 6: notification initialized — ไม่มี response
    ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'],
    // response 6: tools/list หลัง initialize
    ['jsonrpc' => '2.0', 'id' => 6, 'method' => 'tools/list'],
    // response 7: unknown tool → protocol error
    ['jsonrpc' => '2.0', 'id' => 7, 'method' => 'tools/call', 'params' => [
        'name' => 'no_such_tool', 'arguments' => []
    ]],
    // response 8: tool runtime error → result + isError (ไม่ใช่ protocol error)
    ['jsonrpc' => '2.0', 'id' => 8, 'method' => 'tools/call', 'params' => [
        'name' => 'knowledge_add',
        'arguments' => [
            'title' => 'protocol test',
            'content' => 'x',
            'scope_type' => 'framework',
            'scope_name' => 'BogusFramework'
        ]
    ]],
    // response 9-10: กฎจริงใน KB ต้องไปถึง client ครบ
    ['jsonrpc' => '2.0', 'id' => 9, 'method' => 'tools/call', 'params' => [
        'name' => 'knowledge_list',
        'arguments' => ['scope_type' => 'operations', 'scope_name' => 'Agent Rules', 'limit' => 100]
    ]],
    ['jsonrpc' => '2.0', 'id' => 10, 'method' => 'tools/call', 'params' => [
        'name' => 'project_context', 'arguments' => ['project' => 'protocol-test']
    ]]
];
fwrite($pipes[0], "\"invalid-request\"\n"); // response 0: invalid JSON-RPC
foreach ($requests as $request) {
    fwrite($pipes[0], json_encode($request, JSON_UNESCAPED_UNICODE)."\n");
}
fclose($pipes[0]);
$stdout = stream_get_contents($pipes[1]);
$stderr = stream_get_contents($pipes[2]);
fclose($pipes[1]);
fclose($pipes[2]);
$exitCode = proc_close($process);

$lines = array_values(array_filter(array_map('trim', explode("\n", $stdout)), static fn(string $line): bool => $line !== ''));
$responses = array_map(static fn(string $line): array=> json_decode($line, true), $lines);
$pass = 0;
$fail = 0;
function protocol_check(string $label, bool $condition, string $details = ''): void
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

protocol_check('server exits successfully', $exitCode === 0, $stderr);
protocol_check('invalid JSON-RPC request returns -32600', isset($responses[0]['error']['code']) && $responses[0]['error']['code'] === -32600);
protocol_check('notifications produce no response', count($responses) === 11, 'responses='.count($responses));
protocol_check('invalid params returns -32602', isset($responses[1]['error']['code']) && $responses[1]['error']['code'] === -32602);
protocol_check('valid ping returns empty result', ($responses[2]['result'] ?? null) === []);
protocol_check('missing jsonrpc returns -32600', isset($responses[3]['error']['code']) && $responses[3]['error']['code'] === -32600);
protocol_check('tools/list before initialize returns -32002', isset($responses[4]['error']['code']) && $responses[4]['error']['code'] === -32002);

$init = $responses[5]['result'] ?? [];
protocol_check('initialize echoes supported protocol version', ($init['protocolVersion'] ?? '') === '2024-11-05', json_encode($init));
protocol_check('initialize returns non-empty instructions', is_string($init['instructions'] ?? null) && strlen($init['instructions']) > 100);

$tools = $responses[6]['result']['tools'] ?? [];
protocol_check('tools/list returns tools', is_array($tools) && count($tools) > 0);
$annotated = !empty($tools);
$readOnlySample = null;
foreach ($tools as $tool) {
    if (!isset($tool['annotations']) || !is_bool($tool['annotations']['readOnlyHint'] ?? null)) {
        $annotated = false;
        break;
    }
    if ($tool['name'] === 'knowledge_search') {
        $readOnlySample = $tool['annotations'];
    }
}
protocol_check('every tool has annotations with readOnlyHint', $annotated);
protocol_check('knowledge_search is annotated read-only', ($readOnlySample['readOnlyHint'] ?? false) === true, json_encode($readOnlySample));

protocol_check('unknown tool returns -32602 protocol error', isset($responses[7]['error']['code']) && $responses[7]['error']['code'] === -32602, json_encode($responses[7] ?? null));

$toolError = $responses[8]['result'] ?? [];
protocol_check('tool runtime error returns isError result', ($toolError['isError'] ?? false) === true
    && str_contains($toolError['content'][0]['text'] ?? '', 'Error'), json_encode($responses[8] ?? null, JSON_UNESCAPED_UNICODE));

// กฎตกหล่นเคยเกิดเงียบ ๆ (2026-12-28: 4 จาก 13 ข้อไม่ถึง client ไหนเลย) จึงตรวจกับ KB จริง
require_once __DIR__.'/../tools/agent_rules.php';
$instructions = (string) ($init['instructions'] ?? '');
$listed = $responses[9]['result']['content'][0]['text'] ?? '';
$context = $responses[10]['result']['content'][0]['text'] ?? '';
preg_match_all('/^\s*#(\d+) (.+?) — operations:Agent Rules/mu', $listed, $matches, PREG_SET_ORDER);
if ($matches === []) {
    echo "  SKIP: KB นี้ยังไม่มีกฎใน operations:Agent Rules\n";
} else {
    $chars = mb_strlen($instructions);
    protocol_check('instructions fit every client ('.$chars.'/'.AGENT_INSTRUCTIONS_MAX_CHARS.' chars)',
        $chars <= AGENT_INSTRUCTIONS_MAX_CHARS, 'ย่อกฎ "00 Core" ใน KB ให้สั้นลง');
    $notIndexed = $notInContext = [];
    foreach ($matches as [, $ruleId, $title]) {
        if (str_starts_with($title, AGENT_RULES_CORE_PREFIX)) {
            continue;
        }
        if (!str_contains($instructions, '#'.$ruleId)) {
            $notIndexed[] = $title;
        }
        if (!str_contains($context, "(#$ruleId)\n")) {
            $notInContext[] = $title;
        }
    }
    protocol_check('every active rule is announced at initialize', $notIndexed === [], implode(', ', $notIndexed));
    protocol_check('project_context returns every active rule', $notInContext === []
        && str_contains($context, AGENT_RULES_FULL_END), implode(', ', $notInContext));
}

echo "\nผลการทดสอบ: ผ่าน $pass | ล้มเหลว $fail | รวม ".($pass + $fail)."\n";
exit($fail > 0 ? 1 : 0);
