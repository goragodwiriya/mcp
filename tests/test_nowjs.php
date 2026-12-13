<?php
declare(strict_types=1);

require_once __DIR__.'/../dispatcher.php';
require_once __DIR__.'/../tools/agent_rules.php';

$pdo = new class extends PDO {
    public function __construct()
    {
    }
};
$root = dirname(__DIR__, 2).'/now.js';
$config = [
    'tools' => ['enabled_groups' => ['nowjs']],
    'file_context' => ['allowed_paths' => [$root]]
];
$dispatcher = new Dispatcher($pdo, $config);
$tools = $dispatcher->listTools();
if (!str_contains(serverInstructions(null, array_column($tools, 'name')), 'nowjs_check_changes')) {
    throw new RuntimeException('Expected agent workflow for Now.js');
}
$disabled = new Dispatcher($pdo, ['tools' => ['disabled_groups' => ['nowjs']]]);
$names = array_column($disabled->listTools(), 'name');
if (in_array('nowjs_check', $names, true) || str_contains(serverInstructions(null, $names), 'nowjs_check_changes')) {
    throw new RuntimeException('Disabled group still advertised');
}
if (count($tools) !== 16 || array_filter($tools, fn ($tool) => !$tool['annotations']['readOnlyHint'])) {
    throw new RuntimeException('Expected 16 read-only Now.js tools');
}
try {
    $dispatcher->callTool('nowjs_inspect', ['project' => '../mcp']);
    throw new RuntimeException('Invalid project accepted');
} catch (InvalidArgumentException $e) {
    // Expected.
}
if (is_file($root.'/vscode/dist/nowjs.js')) {
    $response = $dispatcher->callTool('nowjs_inspect', ['project' => 'vscode']);
    $report = json_decode($response['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR);
    if (!$report['ok'] || $report['project'] !== 'vscode') {
        throw new RuntimeException('Unexpected CLI result');
    }
    $config['file_context']['allowed_paths'] = [];
    try {
        (new Dispatcher($pdo, $config))->callTool('nowjs_inspect', ['project' => 'vscode']);
        throw new RuntimeException('Root outside allowed_paths accepted');
    } catch (RuntimeException $e) {
        if (!str_contains($e->getMessage(), 'file_context.allowed_paths')) throw $e;
    }
}
echo "Now.js dispatcher tests passed\n";
