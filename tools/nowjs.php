<?php
declare(strict_types=1);

/** Read-only bridge to the CLI built by the sibling Now.js Toolkit project. */
final class NowjsTools
{
    private const ALIASES = [
        'nowjs_project_context' => 'nowjs_inspect',
        'nowjs_api_lookup' => 'nowjs_api',
        'nowjs_check_project' => 'nowjs_check',
        'nowjs_check_language' => 'nowjs_language',
        'nowjs_check_impact' => 'nowjs_impact',
    ];
    private const COMMANDS = [
        'nowjs_design_module' => ['design', 'ข้อมูลและข้อกำหนดออกแบบโมดูลตามโจทย์', 'goal'],
        'nowjs_find_example' => ['example', 'ค้นโมดูลจากชื่อ โปรเจ็คและชื่อ controller', 'query'],
        'nowjs_get_guide' => ['guide', 'ค้นหัวข้อคู่มือใน adminframework', 'topic'],
        'nowjs_validate_code' => ['validate', 'ตรวจโค้ดก่อนเขียน ใช้ path แบบ modules/demo/admin.js หรือ templates/demo/form.html', 'path'],
        'nowjs_inspect' => ['inspect', 'สำรวจโมดูล ภาษาและโครงสร้างโปรเจ็ค'],
        'nowjs_api' => ['api', 'ดูสมาชิกของ Now.js global หรือ Kotchasan class จาก adminframework', 'name'],
        'nowjs_check' => ['check', 'ตรวจ API กฎ ภาษา สำเนา และ template ทั้งโปรเจ็ค'],
        'nowjs_language' => ['language', 'ค้นคีย์ภาษาที่ขาด พร้อมภาษาและตำแหน่ง'],
        'nowjs_module_check' => ['module', 'ตรวจโมดูลและ template ที่เกี่ยวข้อง', 'module'],
        'nowjs_impact' => ['impact', 'ค้นจุดอ้างอิงแบบข้อความของ API หรือ endpoint ในโปรเจ็ค', 'symbol'],
        'nowjs_check_changes' => ['changes', 'ตรวจ working tree รวมไฟล์ใหม่และลบ เทียบกับ HEAD หรือ base commit']
    ];

    public function __construct(private array $config)
    {
    }

    public function getToolDefinitions(): array
    {
        $tools = [];
        $commands = self::COMMANDS;
        foreach (self::ALIASES as $alias => $canonical) {
            $commands[$alias] = self::COMMANDS[$canonical];
        }
        foreach ($commands as $name => $spec) {
            $props = ['project' => ['type' => 'string', 'description' => 'ชื่อโฟลเดอร์ใต้ now.js เช่น booking']];
            $required = ['project'];
            if (isset($spec[2])) {
                $props[$spec[2]] = ['type' => 'string'];
                if ($spec[0] !== 'impact') $required[] = $spec[2];
            }
            if ($spec[0] === 'validate') {
                $props['code'] = ['type' => 'string'];
                $required[] = 'code';
            }
            if (in_array($spec[0], ['changes', 'impact'], true)) {
                $props['base'] = ['type' => 'string', 'description' => 'Git commit hash สำหรับ CI'];
            }
            if (in_array($spec[0], ['module', 'changes', 'impact', 'check', 'language'], true)) {
                $props['limit'] = ['type' => 'integer', 'minimum' => 1, 'maximum' => 1000, 'default' => 200];
                $props['offset'] = ['type' => 'integer', 'minimum' => 0, 'default' => 0];
            }
            $tools[] = [
                'name' => $name,
                'description' => $spec[1],
                'inputSchema' => ['type' => 'object', 'properties' => $props, 'required' => $required, 'additionalProperties' => false]
            ];
        }
        return $tools;
    }

    public function handle(string $name, array $args): array
    {
        $spec = self::COMMANDS[self::ALIASES[$name] ?? $name] ?? throw new InvalidArgumentException('Unknown Now.js tool');
        $options = $this->config['nowjs'] ?? [];
        $root = realpath($options['root'] ?? dirname(__DIR__, 2).'/now.js');
        $project = $args['project'] ?? '';
        if (!$root || !preg_match('/^[\w][\w. -]*$/D', $project) || !is_dir($root.'/'.$project)) {
            throw new InvalidArgumentException('ชื่อโปรเจ็ค Now.js ไม่ถูกต้อง');
        }
        $allowed = false;
        foreach ($this->config['file_context']['allowed_paths'] ?? [] as $path) {
            $dir = realpath($path);
            if ($dir && str_starts_with($root.'/', rtrim($dir, '/').'/')) {
                $allowed = true;
                break;
            }
        }
        if (!$allowed || is_link($root.'/'.$project) || is_link($root.'/adminframework')) {
            throw new RuntimeException('ตรวจสอบ nowjs.root และ file_context.allowed_paths');
        }
        $cli = $options['cli'] ?? $root.'/vscode/dist/nowjs.js';
        if (!is_file($cli)) {
            throw new RuntimeException('ไม่พบ Now.js CLI กรุณา build ด้วย npm run build ใน vscode');
        }
        $cmd = [$options['node'] ?? 'node', $cli, $spec[0], '--root='.$root, '--project='.$project];
        foreach (['limit', 'offset', 'base'] as $option) {
            if (isset($args[$option])) {
                $cmd[] = '--'.$option.'='.$args[$option];
            }
        }
        if (isset($spec[2], $args[$spec[2]])) {
            $cmd[] = '--';
            $cmd[] = $args[$spec[2]];
        }
        return $this->run($cmd, $args['code'] ?? '');
    }

    private function run(array $cmd, string $code): array
    {
        if (strlen($code) > 1024 * 1024) throw new InvalidArgumentException('code เกิน 1 MB');
        $input = tmpfile();
        if (!$input || fwrite($input, $code) !== strlen($code) || !rewind($input)) {
            throw new RuntimeException('เตรียม stdin ของ CLI ไม่สำเร็จ');
        }
        $process = proc_open($cmd, [
            0 => $input,
            1 => ['pipe', 'w'],
            2 => ['file', '/dev/null', 'w']
        ], $pipes, __DIR__);
        fclose($input);
        if (!is_resource($process)) {
            throw new RuntimeException('เริ่ม Now.js CLI ไม่ได้');
        }
        $stdout = '';
        $deadline = microtime(true) + 60;
        stream_set_blocking($pipes[1], false);
        try {
            while (!feof($pipes[1])) {
                if (microtime(true) > $deadline || strlen($stdout) > 8 * 1024 * 1024) {
                    throw new RuntimeException('Now.js CLI ใช้เวลาเกิน 60 วินาที หรือผลลัพธ์เกิน 8 MB');
                }
                $read = [$pipes[1]];
                $write = $except = null;
                if (stream_select($read, $write, $except, 1) === false) {
                    throw new RuntimeException('อ่านผล Now.js CLI ไม่ได้');
                }
                $stdout .= fread($pipes[1], 65536);
            }
        } catch (Throwable $e) {
            proc_terminate($process, 9);
            throw $e;
        } finally {
            fclose($pipes[1]);
            $exit = proc_close($process);
        }
        if ($stdout === '') {
            throw new RuntimeException('Now.js CLI ไม่มีผลลัพธ์ ตรวจสอบ nowjs.node และไฟล์ build');
        }
        $result = json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
        // Exit 1 is a successful scan with warnings. The AI needs the findings.
        if (!in_array($exit, [0, 1], true) || isset($result['error'])) {
            throw new RuntimeException($result['error'] ?? 'Now.js CLI failed');
        }
        return $result;
    }
}
