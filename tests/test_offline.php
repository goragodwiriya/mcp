<?php
/**
 * MySQL ล่มแล้ว client ต้องยังได้กฎจากสำเนาล่าสุด
 */
declare (strict_types = 1);

require_once __DIR__.'/../tools/offline.php';

$pass = 0;
$fail = 0;
function check(string $label, bool $ok, string $details = ''): void
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? '  PASS: ' : '  FAIL: ').$label.(!$ok && $details !== '' ? "\n     $details" : '')."\n";
}

$dir = sys_get_temp_dir().'/mcp_offline_'.bin2hex(random_bytes(4));
mkdir($dir);
$cache = $dir.'/cache/rules.json';
// ใช้ config จริงโดยไม่คัดลอกรหัสผ่าน เปลี่ยนเฉพาะที่อยู่ฐานข้อมูลและไฟล์สำเนา
$write = static function (string $name, string $extra) use ($dir, $cache): string {
    $code = '<?php $c = require '.var_export(dirname(__DIR__).'/config.php', true).'; $c["rules_cache"] = '.var_export($cache, true)."; $extra return \$c;";
    file_put_contents("$dir/$name", $code);

    return "$dir/$name";
};
$run = static function (string $configFile): array {
    $requests = [
        ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-03-26', 'capabilities' => [], 'clientInfo' => ['name' => 'offline-test', 'version' => '1']]],
        ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'],
        ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'],
        ['jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/call', 'params' => ['name' => 'project_context', 'arguments' => ['project' => 'offline-test']]],
        ['jsonrpc' => '2.0', 'id' => 4, 'method' => 'tools/call', 'params' => ['name' => 'knowledge_search', 'arguments' => ['query' => 'x']]],
        ['jsonrpc' => '2.0', 'id' => 5, 'method' => 'nope']
    ];
    $process = proc_open([PHP_BINARY, dirname(__DIR__).'/server.php'], [['pipe', 'r'], ['pipe', 'w'], ['file', '/dev/null', 'w']], $pipes,
        null, ['MCP_CONFIG' => $configFile] + getenv());
    fwrite($pipes[0], implode("\n", array_map('json_encode', $requests))."\n");
    fclose($pipes[0]);
    $lines = array_filter(explode("\n", (string) stream_get_contents($pipes[1])));
    $code = proc_close($process);
    $responses = [];
    foreach ($lines as $line) {
        $response = json_decode($line, true);
        $responses[$response['id']] = $response;
    }

    return [$code, $responses];
};
$online = $write('online.php', '');
$offline = $write('offline.php', '$c["db"]["host"] = "127.0.0.1"; $c["db"]["port"] = 1;');

[$code, $responses] = $run($offline);
check('ไม่มีสำเนา server ปิดตัวเหมือนเดิม', $code === 1 && $responses === []);

[$code, $live] = $run($online);
$instructions = $live[1]['result']['instructions'];
$saved = json_decode((string) @file_get_contents($cache), true);
if (!str_contains($live[3]['result']['content'][0]['text'], '=== AGENT RULES')) {
    echo "  SKIP: KB นี้ยังไม่มีกฎ จึงไม่มีสำเนาให้ทดสอบ\n";
} else {
    check('initialize เก็บสำเนากฎ', ($saved['instructions'] ?? '') === $instructions && str_contains($saved['rules'], '=== END AGENT RULES'));
    $stamp = '2000-01-01 00:00:00';
    file_put_contents($cache, json_encode(['saved_at' => $stamp] + $saved, JSON_UNESCAPED_UNICODE));
    $run($online);
    check('กฎไม่เปลี่ยน ไม่เขียนซ้ำ', json_decode((string) file_get_contents($cache), true)['saved_at'] === $stamp);

    [$code, $responses] = $run($offline);
    $text = $responses[1]['result']['instructions'] ?? '';
    check('ออฟไลน์ยัง initialize ได้', $code === 0 && ($responses[1]['result']['protocolVersion'] ?? '') === '2025-03-26');
    check('ออฟไลน์ส่งกฎชุดเดียวกับตอนออนไลน์', str_ends_with($text, $instructions));
    check('บอกชัดว่าออฟไลน์และสำเนาเก่าแค่ไหน', str_starts_with($text, 'KB OFFLINE') && str_contains($text, $stamp));
    check('ข้อความไม่ยาวเกินที่ client รับได้', mb_strlen($text) <= 4096, (string) mb_strlen($text));
    check('เหลือ tool เดียว', array_column($responses[2]['result']['tools'], 'name') === ['project_context']);
    check('project_context คืนกฎฉบับเต็ม', str_contains($responses[3]['result']['content'][0]['text'], '=== END AGENT RULES'));
    check('tool อื่นตอบ error ที่อ่านรู้เรื่อง', $responses[4]['result']['isError'] === true && str_contains($responses[4]['result']['content'][0]['text'], 'MySQL'));
    check('method ที่ไม่รู้จักตอบ -32601', $responses[5]['error']['code'] === -32601);
    saveRulesCache($cache, 'broken', '');
    check('อ่านกฎไม่ได้ ไม่ทับสำเนาเดิม', json_decode((string) file_get_contents($cache), true)['instructions'] === $instructions);
}

foreach (glob("$dir/cache/*") ?: [] as $file) {
    unlink($file);
}
@rmdir("$dir/cache");
array_map('unlink', glob("$dir/*.php"));
rmdir($dir);
echo "\nสรุป: PASS $pass / FAIL $fail\n";
exit($fail > 0 ? 1 : 0);
