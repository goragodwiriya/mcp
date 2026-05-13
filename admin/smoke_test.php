<?php

declare (strict_types = 1);

$serverPath = dirname(__DIR__).'/server.php';

if (!is_file($serverPath)) {
    fwrite(STDERR, "Server file not found: $serverPath\n");
    exit(1);
}

$requests = [
    [
        'jsonrpc' => '2.0',
        'id' => 0,
        'method' => 'initialize',
        'params' => [
            'protocolVersion' => '2024-11-05',
            'capabilities' => new stdClass(),
            'clientInfo' => ['name' => 'smoke-test', 'version' => '1.0']
        ]
    ],
    [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/list',
        'params' => new stdClass()
    ],
    [
        'jsonrpc' => '2.0',
        'id' => 2,
        'method' => 'tools/call',
        'params' => [
            'name' => 'knowledge_report',
            'arguments' => [
                'scope_type' => 'framework',
                'scope_name' => 'Kotchasan'
            ]
        ]
    ],
    [
        'jsonrpc' => '2.0',
        'id' => 3,
        'method' => 'tools/call',
        'params' => [
            'name' => 'security_scan',
            'arguments' => [
                'language' => 'php',
                'code' => '<?php echo $_GET["q"];'
            ]
        ]
    ]
];

$payload = implode("\n", array_map(
    static fn(array $request): string => json_encode($request, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
    $requests
))."\n";

$descriptorSpec = [
    0 => ['pipe', 'r'],
    1 => ['pipe', 'w'],
    2 => ['pipe', 'w']
];

$process = proc_open('php '.escapeshellarg($serverPath), $descriptorSpec, $pipes);

if (!is_resource($process)) {
    fwrite(STDERR, "Unable to start MCP server process\n");
    exit(1);
}

fwrite($pipes[0], $payload);
fclose($pipes[0]);

$stdout = stream_get_contents($pipes[1]);
$stderr = stream_get_contents($pipes[2]);
fclose($pipes[1]);
fclose($pipes[2]);

$exitCode = proc_close($process);

if ($exitCode !== 0) {
    fwrite(STDERR, "Smoke test failed: MCP server exited with code $exitCode\n");
    fwrite(STDERR, $stderr);
    exit($exitCode);
}

$lines = array_values(array_filter(array_map('trim', explode("\n", $stdout)), static fn(string $line): bool => $line !== ''));
if (count($lines) < 4) {
    fwrite(STDERR, "Smoke test failed: expected at least 4 JSON responses\n");
    fwrite(STDERR, "STDERR:\n$stderr\n");
    exit(1);
}

$responses = array_map(static function (string $line): array {
    $decoded = json_decode($line, true);
    if (!is_array($decoded)) {
        throw new RuntimeException('Invalid JSON response: '.$line);
    }

    return $decoded;
}, $lines);

$tools = $responses[1]['result']['tools'] ?? [];
$toolNames = array_column($tools, 'name');

if (($responses[0]['result']['serverInfo']['name'] ?? null) !== 'personal-kb') {
    fwrite(STDERR, "Smoke test failed: initialize response missing expected serverInfo\n");
    exit(1);
}

foreach (['knowledge_report', 'knowledge_search', 'security_scan', 'run_code', 'error_learn', 'cross_project_insight', 'code_mode'] as $expectedTool) {
    if (!in_array($expectedTool, $toolNames, true)) {
        fwrite(STDERR, "Smoke test failed: expected tool not listed: $expectedTool\n");
        exit(1);
    }
}

$reportText = $responses[2]['result']['content'][0]['text'] ?? '';
if (!str_contains($reportText, 'Knowledge Report') || !str_contains($reportText, 'Kotchasan')) {
    fwrite(STDERR, "Smoke test failed: knowledge_report output unexpected\n");
    exit(1);
}

$securityText = $responses[3]['result']['content'][0]['text'] ?? '';
if (!str_contains($securityText, 'Security Scan') || !str_contains($securityText, 'XSS risk')) {
    fwrite(STDERR, "Smoke test failed: security_scan output unexpected\n");
    exit(1);
}

echo "✅ MCP smoke test passed\n";
echo 'Tools listed: '.count($toolNames)."\n";
echo "knowledge_report returned Kotchasan coverage successfully\n";
echo "security_scan detected reflected XSS pattern successfully\n";
