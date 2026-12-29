<?php
/**
 * Integration test — MCP ผ่าน HTTP (http.php): ใครเรียกได้ และเห็นอะไรบ้าง
 */
declare (strict_types = 1);

$pass = $fail = 0;
function check(string $label, bool $ok, mixed $details = null): void
{
    global $pass, $fail;
    echo $ok ? "  ✅ PASS: $label\n" : "  ❌ FAIL: $label\n     ".json_encode($details, JSON_UNESCAPED_UNICODE)."\n";
    $ok ? $pass++ : $fail++;
}

$root = sys_get_temp_dir().'/mcp-http-'.bin2hex(random_bytes(4));
mkdir("$root/shop/settings", 0700, true);
file_put_contents("$root/shop/long.php", "<?php\n".implode("\n", array_map(static fn(int $i): string => "// line $i", range(2, 400))));
file_put_contents("$root/shop/settings/database.php", "<?php return ['password' => 'leak-db'];");

$token = bin2hex(random_bytes(24));
$serve = static function (array $http) use ($root): array {
    static $n = 0;
    $file = $root.'/config'.++$n.'.php';
    file_put_contents($file, '<?php return '.var_export(['http' => $http] + (require __DIR__.'/../config.php'), true).';');
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $address = stream_socket_get_name($socket, false);
    fclose($socket);
    $process = proc_open([PHP_BINARY, '-S', $address, '-t', dirname(__DIR__)], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null, ['MCP_CONFIG' => $file] + getenv());
    for ($i = 0; $i < 50 && !@stream_socket_client("tcp://$address"); $i++) {
        usleep(50000);
    }

    return [$process, "http://$address/http.php"];
};
$send = static function (string $url, mixed $body, array $headers = [], string $method = 'POST'): array {
    $context = stream_context_create(['http' => [
        'method' => $method, 'ignore_errors' => true, 'timeout' => 30,
        'header' => array_merge(['Content-Type: application/json'], $headers),
        'content' => is_string($body) ? $body : json_encode($body)
    ]]);
    $text = file_get_contents($url, false, $context);
    preg_match('/ (\d{3})/', $http_response_header[0], $m);

    return [(int) $m[1], json_decode((string) $text, true), implode("\n", $http_response_header)];
};
$ask = static fn(string $method, array $params = [], int $id = 1): array=> ['jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => (object) $params];

[$server, $url] = $serve(['token' => $token, 'allowed_paths' => [$root]]);
[$closed, $closedUrl] = $serve(['token' => 'short']);
$auth = ['Authorization: Bearer '.$token];

echo "=== [1] ใครเรียกได้ ===\n";
check('ไม่ได้ตั้ง token ที่ยาวพอ = ปิด', $send($closedUrl, $ask('ping'), ['Authorization: Bearer short'])[0] === 403);
check('ไม่มี token', $send($url, $ask('ping'))[0] === 401);
check('token ผิด', $send($url, $ask('ping'), ['Authorization: Bearer '.str_repeat('0', 48)])[0] === 401);
check('คำขอจากหน้าเว็บ แม้ token ถูก', $send($url, $ask('ping'), [...$auth, 'Origin: http://localhost'])[0] === 403);
check('ชื่อโฮสต์อื่น', $send($url, $ask('ping'), [...$auth, 'Host: evil.example'])[0] === 403);
check('ส่งต่อมาจากเครื่องอื่น', $send($url, $ask('ping'), [...$auth, 'X-Forwarded-For: 192.168.1.50'])[0] === 403);
check('GET', $send($url, '', $auth, 'GET')[0] === 405);

echo "\n=== [2] โปรโตคอล ===\n";
check('JSON เสีย', $send($url, '{', $auth)[1]['error']['code'] === -32700);
check('ไม่ใช่ JSON-RPC', $send($url, [1], $auth)[1]['error']['code'] === -32600);
[$status, $body] = $send($url, ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'], $auth);
check('notification ได้ 202 ไม่มีเนื้อหา', $status === 202 && $body === null);
[$status, $body, $headers] = $send($url, $ask('initialize', ['protocolVersion' => '2025-03-26', 'clientInfo' => ['name' => 'http-test', 'version' => '1']]), $auth);
check('initialize', $status === 200 && $body['result']['protocolVersion'] === '2025-03-26' && preg_match('/Mcp-Session-Id: [a-f0-9]{32}/i', $headers) === 1, $body);
check('บอกโฟลเดอร์ที่อ่านได้', str_contains($body['result']['instructions'], $root));
check('method ที่ไม่มี', $send($url, $ask('resources/list'), $auth)[1]['error']['code'] === -32601);

echo "\n=== [3] tool ===\n";
$tools = array_column($send($url, $ask('tools/list'), $auth)[1]['result']['tools'], null, 'name');
check('มี tool อ่านโค้ดและฐานข้อมูล', isset($tools['file_context_get'], $tools['db_query']));
$writes = array_filter($tools, static fn(array $t): bool => !empty($t['annotations']['destructiveHint']));
check('ไม่มี tool ที่เขียนหรือลบ', !$writes && !isset($tools['knowledge_add'], $tools['run_code'], $tools['snippet_delete']), array_keys($writes));
$call = static fn(string $name, array $args = []): array=> $send($url, $ask('tools/call', ['name' => $name, 'arguments' => (object) $args]), $auth)[1];
foreach (['run_code', 'knowledge_add', 'no_such_tool'] as $name) {
    check("เรียก $name ไม่ได้", ($call($name)['error']['code'] ?? 0) === -32602);
}
$text = $call('file_context_get', ['path' => "$root/shop/long.php", 'start_line' => 200, 'preview_lines' => 3])['result']['content'][0]['text'];
check('อ่านเฉพาะช่วงบรรทัด', str_contains($text, 'lines 200-202 of 400') && str_contains($text, ' 200 | // line 200') && !str_contains($text, '// line 203') && str_contains($text, 'start_line=203'), $text);
$text = $call('file_context_get', ['path' => "$root/shop/long.php", 'start_line' => 9999])['result']['content'][0]['text'];
check('เกินบรรทัดสุดท้าย ได้บรรทัดสุดท้าย', str_contains($text, 'lines 400-400 of 400'), $text);
check('ไฟล์รหัสผ่านอ่านไม่ได้', !str_contains(json_encode($call('file_context_get', ['path' => "$root/shop/settings/database.php"])), 'leak-db'));
check('นอกโฟลเดอร์ที่อนุญาตอ่านไม่ได้', str_contains($call('file_context_get', ['path' => __FILE__])['result']['content'][0]['text'], 'ไม่ได้รับอนุญาต'));
$bad = $call('db_query', ['query' => 'DELETE FROM x', 'schema' => 'mcp_kb'])['result'];
check('SQL ที่แก้ข้อมูลเป็นข้อผิดพลาดของ tool', ($bad['isError'] ?? false) === true, $bad);

foreach ([$server, $closed] as $process) {
    proc_terminate($process);
}
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $item) {
    $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
}
rmdir($root);
echo "\nสรุป: PASS $pass / FAIL $fail\n";
exit($fail > 0 ? 1 : 0);
