<?php
/**
 * Offline mode — ยังส่งกฎให้ client ได้เมื่อ MySQL ล่ม
 *
 * กฎอยู่ในฐานข้อมูลที่เดียว ถ้า server ปิดตัวเพราะต่อฐานไม่ได้ AI จะทำงานต่อโดยไม่มีกฎเลย
 * จึงเก็บสำเนาล่าสุดเป็นไฟล์ทุกครั้งที่ initialize สำเร็จ แล้วใช้ไฟล์นั้นแทนจนกว่าจะเปิด session ใหม่
 */

declare (strict_types = 1);

/**
 * @param array $config
 */
function rulesCacheFile(array $config): string
{
    return (string) ($config['rules_cache'] ?? dirname(__DIR__).'/cache/agent_rules.json');
}

/**
 * เขียนเฉพาะเมื่อกฎเปลี่ยน และไม่ทำให้ initialize ล้มถ้าเขียนไม่ได้
 *
 * @param string $file
 * @param string $instructions
 * @param string $rules
 */
function saveRulesCache(string $file, string $instructions, string $rules): void
{
    if ($rules === '') {
        return; // อ่านกฎไม่ได้หรือยังไม่มีกฎ อย่าทับสำเนาที่ใช้ได้
    }
    $old = is_file($file) ? json_decode((string) @file_get_contents($file), true) : null;
    if (is_array($old) && ($old['instructions'] ?? '') === $instructions && ($old['rules'] ?? '') === $rules) {
        return;
    }
    if (!is_dir(dirname($file)) && !@mkdir(dirname($file), 0775, true) && !is_dir(dirname($file))) {
        return;
    }
    $json = json_encode(
        ['saved_at' => date('Y-m-d H:i:s'), 'instructions' => $instructions, 'rules' => $rules],
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT
    );
    // หลาย session เขียนพร้อมกันได้ ผู้อ่านต้องไม่เจอไฟล์ครึ่งเดียว
    $temp = $file.'.'.getmypid().'.tmp';
    if (@file_put_contents($temp, $json) !== false && !@rename($temp, $file)) {
        @unlink($temp);
    }
}

/**
 * ตอบ client ด้วยสำเนากฎจนกว่าจะปิด stdin คืน false เมื่อไม่มีสำเนาให้ใช้
 *
 * @param string $file
 */
function runOfflineServer(string $file): bool
{
    $cache = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
    if (!is_array($cache) || empty($cache['instructions']) || empty($cache['rules'])) {
        return false;
    }
    $notice = "KB OFFLINE: MySQL is not reachable. The rules below are a copy saved at {$cache['saved_at']} and still apply. "
        .'Only `project_context` works, and it returns the rules without project data. '
        .'Tell the user to start MySQL and open a new session.';
    fwrite(STDERR, "[MCP] OFFLINE MODE: rules from $file\n");

    while (($line = fgets(STDIN)) !== false) {
        $request = json_decode(trim($line), true);
        if (!is_array($request) || !array_key_exists('id', $request)) {
            continue;
        }
        $id = $request['id'];
        $params = is_array($request['params'] ?? null) ? $request['params'] : [];
        switch ($request['method'] ?? '') {
        case 'initialize':
            sendResult($id, [
                'protocolVersion' => negotiateProtocolVersion((string) ($params['protocolVersion'] ?? '')),
                'capabilities' => ['tools' => ['listChanged' => false]],
                'serverInfo' => ['name' => 'personal-kb', 'version' => SERVER_VERSION],
                'instructions' => $notice."\n\n".$cache['instructions']
            ]);
            break;
        case 'ping':
            sendResult($id, []);
            break;
        case 'tools/list':
            sendResult($id, ['tools' => [[
                'name' => 'project_context',
                'description' => 'KB ออฟไลน์: คืนกฎฉบับเต็มจากสำเนาล่าสุด ไม่มีข้อมูลโปรเจกต์',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => ['project' => ['type' => 'string', 'description' => 'ชื่อโปรเจกต์']],
                    'required' => ['project'],
                    'additionalProperties' => false
                ],
                'annotations' => ['readOnlyHint' => true, 'destructiveHint' => false]
            ]]]);
            break;
        case 'tools/call':
            $isContext = in_array($params['name'] ?? '', ['project_context', 'project_bootstrap'], true);
            sendResult($id, [
                'content' => [['type' => 'text', 'text' => $isContext ? $notice."\n\n".$cache['rules'] : 'Error: '.$notice]],
                'isError' => !$isContext
            ]);
            break;
        default:
            sendError($id, -32601, 'Method not found: '.($request['method'] ?? ''));
        }
    }

    return true;
}
