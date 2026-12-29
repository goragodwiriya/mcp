<?php
/**
 * File Context Tools
 * file_context_get / file_context_search / file_context_summary
 *
 * Security: อ่านได้เฉพาะ path ที่อยู่ใน config allowed_paths
 * ถ้าไม่ config → default ห้ามอ่านทั้งหมด
 * ไฟล์ที่เก็บรหัสผ่านหรือคีย์อ่านไม่ได้ทุกกรณี (tools/secret_guard.php)
 */
declare (strict_types = 1);

require_once __DIR__.'/secret_guard.php';

class FileContextTools
{
    /** @var string[] */
    private array $allowedPaths;

    /** Extensions ที่อนุญาตให้อ่าน */
    private const ALLOWED_EXT = [
        'php', 'js', 'ts', 'jsx', 'tsx', 'css', 'html', 'htm',
        'json', 'sql', 'md', 'txt', 'sh', 'yaml', 'yml', 'xml'
    ];

    /** ขนาดไฟล์สูงสุด (bytes) ที่อ่านได้ — default 512 KB */
    private const MAX_FILE_SIZE = 524288;

    public function __construct(private PDO $pdo, array $config = [])
    {
        $this->allowedPaths = $config['file_context']['allowed_paths'] ?? [];
    }

    public function getToolDefinitions(): array
    {
        return [
            [
                'name' => 'file_context_get',
                'description' =>
                'อ่านไฟล์โค้ดและ return structured context: '.
                'language, line_count, imports, classes, functions, constants พร้อม content. '.
                'AI จะเขียนต่อจากโค้ดเดิมได้โดยไม่ overwrite มั่ว. '.
                'ต้องอยู่ใน allowed_paths ที่ config ไว้',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'path' => ['type' => 'string', 'description' => 'absolute path ของไฟล์'],
                        'preview_lines' => ['type' => 'integer', 'description' => 'จำนวนบรรทัดที่แสดง content (default 100, max 300)'],
                        'start_line' => ['type' => 'integer', 'description' => 'เริ่มแสดงจากบรรทัดนี้ (default 1) ใช้อ่านเฉพาะช่วงของไฟล์ยาว'],
                        'include_full' => ['type' => 'boolean', 'description' => 'true = แสดง content ทั้งหมด (ระวัง token limit)'],
                        'extract_structure' => ['type' => 'boolean', 'description' => 'true = extract classes/functions/imports (default true ยกเว้นเมื่อส่ง start_line)']
                    ],
                    'required' => ['path']
                ]
            ],
            [
                'name' => 'file_context_search',
                'description' =>
                'ค้นหา text/pattern ในไฟล์ภายใต้ directory ที่กำหนด (grep-like). '.
                'ใช้ค้นหา function, class, variable ที่ใช้ใน project',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'directory' => ['type' => 'string', 'description' => 'absolute path ของ directory ที่ค้นหา'],
                        'query' => ['type' => 'string', 'description' => 'text ที่ต้องการค้นหา'],
                        'extension' => ['type' => 'string', 'description' => 'กรองตาม extension เช่น php, js (optional)'],
                        'max_results' => ['type' => 'integer', 'description' => 'จำนวนผลลัพธ์สูงสุด (default 20)'],
                        'context_lines' => ['type' => 'integer', 'description' => 'บรรทัดรอบข้างที่แสดง (default 2)']
                    ],
                    'required' => ['directory', 'query']
                ]
            ],
            [
                'name' => 'file_context_summary',
                'description' =>
                'สรุปโครงสร้าง directory: รายการไฟล์, ขนาด, classes/functions หลัก. '.
                'ใช้ให้ AI เข้าใจ project structure ก่อนเขียนโค้ด',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'directory' => ['type' => 'string', 'description' => 'absolute path ของ directory'],
                        'depth' => ['type' => 'integer', 'description' => 'ความลึก (default 2, max 4)'],
                        'extension' => ['type' => 'string', 'description' => 'กรองตาม extension (optional)']
                    ],
                    'required' => ['directory']
                ]
            ]
        ];
    }

    /**
     * @param string $name
     * @param array $args
     */
    public function handle(string $name, array $args): mixed
    {
        return match ($name) {
            'file_context_get' => $this->get($args),
            'file_context_search' => $this->search($args),
            'file_context_summary' => $this->summary($args),
            default => throw new InvalidArgumentException("Unknown file_context tool: $name"),
        };
    }

    // ─── file_context_get ─────────────────────────────────────────

    /**
     * @param array $args
     * @return mixed
     */
    private function get(array $args): string
    {
        $path = trim($args['path'] ?? '');
        if ($path === '') {
            return '❌ กรุณาระบุ path';
        }

        $check = $this->guardPath($path);
        if ($check !== null) {
            return $check;
        }

        if (!is_file($path)) {
            return "❌ ไม่พบไฟล์: $path";
        }

        $size = filesize($path);
        if ($size > self::MAX_FILE_SIZE) {
            $kb = round($size / 1024);
            return "❌ ไฟล์ใหญ่เกินไป ({$kb} KB) — limit ".(self::MAX_FILE_SIZE / 1024)." KB";
        }

        $content = file_get_contents($path);
        if ($content === false) {
            return "❌ ไม่สามารถอ่านไฟล์ได้: $path";
        }
        if (($denied = SecretGuard::denyReason($path, $content)) !== null) {
            return $denied;
        }

        $lines = explode("\n", $content);
        $lineCount = count($lines);
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $language = $this->detectLanguage($ext);

        $previewLines = max(1, min((int) ($args['preview_lines'] ?? 100), 300));
        $startLine = max(1, min((int) ($args['start_line'] ?? 1), $lineCount));
        $includeFull = (bool) ($args['include_full'] ?? false);
        $extractStruct = ($args['extract_structure'] ?? !isset($args['start_line'])) !== false;

        // ── Build output ──────────────────────────────────────────
        $out = "📄 File Context: $path\n";
        $out .= str_repeat('─', 60)."\n";
        $out .= "Language : $language\n";
        $out .= "Lines    : $lineCount\n";
        $out .= "Size     : ".round($size / 1024, 1)." KB\n";
        $out .= "Modified : ".date('Y-m-d H:i:s', filemtime($path))."\n";

        // ── Structure extraction ──────────────────────────────────
        if ($extractStruct && in_array($ext, ['php', 'js', 'ts', 'jsx', 'tsx'], true)) {
            $struct = $this->extractStructure($content, $ext);

            if (!empty($struct['namespace'])) {
                $out .= "Namespace: {$struct['namespace']}\n";
            }
            if (!empty($struct['imports'])) {
                $out .= "\n📦 Imports/Use (".count($struct['imports'])."):\n";
                foreach (array_slice($struct['imports'], 0, 15) as $imp) {
                    $out .= "  $imp\n";
                }
            }
            if (!empty($struct['classes'])) {
                $out .= "\n🏛️  Classes (".count($struct['classes'])."):\n";
                foreach ($struct['classes'] as $cls) {
                    $out .= "  $cls\n";
                }
            }
            if (!empty($struct['functions'])) {
                $out .= "\n⚙️  Functions/Methods (".count($struct['functions'])."):\n";
                foreach (array_slice($struct['functions'], 0, 20) as $fn) {
                    $out .= "  $fn\n";
                }
                if (count($struct['functions']) > 20) {
                    $out .= "  ... +".(count($struct['functions']) - 20)." more\n";
                }
            }
            if (!empty($struct['constants'])) {
                $out .= "\n📌 Constants (".count($struct['constants'])."):\n";
                foreach (array_slice($struct['constants'], 0, 10) as $c) {
                    $out .= "  $c\n";
                }
            }
        }

        // ── Content preview ───────────────────────────────────────
        $out .= "\n".str_repeat('─', 60)."\n";
        if ($includeFull) {
            $out .= "📝 Full Content:\n";
            $out .= $content;
        } else {
            $endLine = min($startLine + $previewLines - 1, $lineCount);
            $showLines = array_slice($lines, $startLine - 1, $previewLines);
            $out .= "📝 Content (lines $startLine-$endLine of $lineCount):\n";
            foreach ($showLines as $i => $line) {
                $out .= sprintf("%4d | %s\n", $startLine + $i, $line);
            }
            if ($lineCount > $endLine) {
                $out .= "     ... +".($lineCount - $endLine)." more lines\n";
                $out .= "💡 อ่านต่อด้วย start_line=".($endLine + 1)." หรือดูทั้งไฟล์ด้วย include_full=true\n";
            }
        }

        $out .= str_repeat('─', 60)."\n";
        $out .= "💡 ใช้ code_validate เพื่อตรวจโค้ดก่อน แก้ไข\n";

        return $out;
    }

    // ─── file_context_search ─────────────────────────────────────

    /**
     * @param array $args
     * @return mixed
     */
    private function search(array $args): string
    {
        $dir = rtrim(trim($args['directory'] ?? ''), '/');
        $query = trim($args['query'] ?? '');
        $ext = trim($args['extension'] ?? '');
        $max = max(1, min((int) ($args['max_results'] ?? 20), 50));
        $ctx = max(0, min((int) ($args['context_lines'] ?? 2), 5));

        if ($dir === '' || $query === '') {
            return '❌ กรุณาระบุ directory และ query';
        }

        $check = $this->guardPath($dir);
        if ($check !== null) {
            return $check;
        }

        if (!is_dir($dir)) {
            return "❌ ไม่พบ directory: $dir";
        }

        // ── Find files ────────────────────────────────────────────
        $extFilter = $ext !== '' ? '*.'.$ext : null;
        $files = $this->listFilesRecursive($dir, $extFilter, 5000);

        if (empty($files)) {
            return "❌ ไม่พบไฟล์ใน $dir".($ext !== '' ? " (extension: $ext)" : '');
        }

        $results = [];
        $totalFound = 0;
        $secretFiles = 0;

        foreach ($files as $filePath) {
            if ($totalFound >= $max) {
                break;
            }

            $fileSize = filesize($filePath);
            if ($fileSize > self::MAX_FILE_SIZE) {
                continue;
            }

            $fileContent = file_get_contents($filePath);
            if ($fileContent === false) {
                continue;
            }
            if (stripos($fileContent, $query) !== false && SecretGuard::denyReason($filePath, $fileContent) !== null) {
                $secretFiles++;
                continue;
            }

            $fileLines = explode("\n", $fileContent);
            $matches = [];

            foreach ($fileLines as $lineNum => $line) {
                if (stripos($line, $query) !== false) {
                    $start = max(0, $lineNum - $ctx);
                    $end = min(count($fileLines) - 1, $lineNum + $ctx);

                    $ctxLines = [];
                    for ($i = $start; $i <= $end; $i++) {
                        $marker = $i === $lineNum ? '>>>' : '   ';
                        $ctxLines[] = sprintf("%s %4d | %s", $marker, $i + 1, $fileLines[$i]);
                    }

                    $matches[] = [
                        'line' => $lineNum + 1,
                        'context' => implode("\n", $ctxLines)
                    ];

                    $totalFound++;
                    if ($totalFound >= $max) {
                        break;
                    }
                }
            }

            if (!empty($matches)) {
                $relPath = str_replace($dir.'/', '', $filePath);
                $results[] = ['file' => $relPath, 'matches' => $matches];
            }
        }

        $secretNote = $secretFiles > 0 ? "🔒 ข้าม $secretFiles ไฟล์ที่เก็บรหัสผ่านหรือคีย์\n" : '';
        if (empty($results)) {
            return rtrim("🔍 ไม่พบ '$query' ใน $dir\n".$secretNote);
        }

        $out = "🔍 Search: '$query' ใน $dir\n";
        $out .= "พบ $totalFound matches ใน ".count($results)." ไฟล์\n".$secretNote."\n";

        foreach ($results as $r) {
            $out .= "📄 {$r['file']} (".count($r['matches'])." matches)\n";
            foreach ($r['matches'] as $m) {
                $out .= "  line {$m['line']}:\n";
                foreach (explode("\n", $m['context']) as $ctxLine) {
                    $out .= "    $ctxLine\n";
                }
                $out .= "\n";
            }
        }

        return $out;
    }

    // ─── file_context_summary ────────────────────────────────────

    /**
     * @param array $args
     * @return mixed
     */
    private function summary(array $args): string
    {
        $dir = rtrim(trim($args['directory'] ?? ''), '/');
        $depth = max(0, min((int) ($args['depth'] ?? 2), 4));
        $ext = trim($args['extension'] ?? '');

        if ($dir === '') {
            return '❌ กรุณาระบุ directory';
        }

        $check = $this->guardPath($dir);
        if ($check !== null) {
            return $check;
        }

        if (!is_dir($dir)) {
            return "❌ ไม่พบ directory: $dir";
        }

        $out = "📁 Directory Summary: $dir\n";
        $out .= str_repeat('─', 60)."\n";
        $out .= $this->buildTree($dir, $depth, 0, $ext);

        // File stats
        $extFilter = $ext !== '' ? '*.'.$ext : null;
        $allFiles = $this->listFilesRecursive($dir, $extFilter, 1000);
        $totalSize = 0;
        $extCount = [];
        foreach ($allFiles as $f) {
            $totalSize += filesize($f);
            $fext = strtolower(pathinfo($f, PATHINFO_EXTENSION));
            $extCount[$fext] = ($extCount[$fext] ?? 0) + 1;
        }

        $out .= "\n📊 Stats:\n";
        $out .= "  Files : ".count($allFiles)."\n";
        $out .= "  Size  : ".round($totalSize / 1024, 1)." KB\n";
        arsort($extCount);
        foreach (array_slice($extCount, 0, 8, true) as $e => $c) {
            $out .= "  .$e : $c files\n";
        }

        return $out;
    }

    // ─── Helpers ──────────────────────────────────────────────────

    /**
     * ตรวจว่า path อยู่ใน allowed_paths หรือไม่
     * return null = ผ่าน, return string = error message
     */
    private function guardPath(string $path): ?string
    {
        if (empty($this->allowedPaths)) {
            return "❌ file_context ยังไม่ได้ config allowed_paths\n".
                "💡 เพิ่ม 'file_context' => ['allowed_paths' => ['/your/project']] ใน config.php";
        }

        $realPath = realpath($path) ?: $path;

        foreach ($this->allowedPaths as $allowed) {
            $realAllowed = realpath($allowed) ?: $allowed;
            $pathIsAllowed = $realPath === $realAllowed ||
            str_starts_with($realPath, rtrim($realAllowed, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR);
            if ($pathIsAllowed) {
                if (is_file($realPath)) {
                    if (($denied = SecretGuard::denyReason($realPath)) !== null) {
                        return $denied;
                    }
                    // ตรวจ extension
                    $ext = strtolower(pathinfo($realPath, PATHINFO_EXTENSION));
                    if (!in_array($ext, self::ALLOWED_EXT, true)) {
                        return "❌ ไม่อนุญาตให้อ่าน .$ext files";
                    }
                }
                return null; // allowed
            }
        }

        return "❌ Path ไม่ได้รับอนุญาต: $path\n".
            "💡 เพิ่ม path นี้ใน config.php → file_context.allowed_paths";
    }

    /**
     * @param string $ext
     */
    private function detectLanguage(string $ext): string
    {
        return match ($ext) {
            'php' => 'PHP',
            'js', 'jsx' => 'JavaScript',
            'ts', 'tsx' => 'TypeScript',
            'css' => 'CSS',
            'html', 'htm' => 'HTML',
            'sql' => 'SQL',
            'json' => 'JSON',
            'md' => 'Markdown',
            'sh' => 'Shell',
            'yaml', 'yml' => 'YAML',
            'xml' => 'XML',
            default => strtoupper($ext),
        };
    }

    /**
     * @param string $content
     * @param string $ext
     * @return mixed
     */
    private function extractStructure(string $content, string $ext): array
    {
        $result = [
            'namespace' => '',
            'imports' => [],
            'classes' => [],
            'functions' => [],
            'constants' => []
        ];

        if (in_array($ext, ['php'], true)) {
            // namespace
            if (preg_match('/^namespace\s+([\w\\\\]+)/m', $content, $m)) {
                $result['namespace'] = $m[1];
            }
            // use statements
            preg_match_all('/^use\s+([\w\\\\]+(?:\s+as\s+\w+)?);/m', $content, $m);
            $result['imports'] = $m[1] ?? [];
            // classes/interfaces/traits
            preg_match_all('/^\s*(?:abstract\s+|final\s+)?(?:class|interface|trait|enum)\s+(\w+)(?:\s+extends\s+[\w\\\\]+)?(?:\s+implements\s+[\w\\\\, ]+)?/m', $content, $m);
            $result['classes'] = $m[0] ?? [];
            // functions/methods
            preg_match_all('/^\s*(?:public|protected|private|static)?\s*(?:static\s+)?function\s+(\w+)\s*\(([^)]{0,80})\)/m', $content, $m);
            foreach (($m[0] ?? []) as $fn) {
                $result['functions'][] = trim($fn);
            }
            // constants
            preg_match_all('/(?:const|define\s*\()\s*([A-Z_]{2,})/m', $content, $m);
            $result['constants'] = array_unique($m[1] ?? []);
        } elseif (in_array($ext, ['js', 'ts', 'jsx', 'tsx'], true)) {
            // imports
            preg_match_all('/^import\s+.+from\s+[\'"].+[\'"]/m', $content, $m);
            $result['imports'] = $m[0] ?? [];
            // classes
            preg_match_all('/^(?:export\s+)?(?:default\s+)?class\s+(\w+)/m', $content, $m);
            $result['classes'] = $m[0] ?? [];
            // functions
            preg_match_all('/^(?:export\s+)?(?:default\s+)?(?:async\s+)?function\s+(\w+)/m', $content, $m);
            $arrow = [];
            preg_match_all('/^(?:export\s+)?const\s+(\w+)\s*=\s*(?:async\s+)?\(/m', $content, $arrow);
            $result['functions'] = array_merge($m[0] ?? [], $arrow[0] ?? []);
            // constants
            preg_match_all('/^(?:export\s+)?const\s+([A-Z_]{2,})\s*=/m', $content, $m);
            $result['constants'] = $m[1] ?? [];
        }

        return $result;
    }

    /** @return string[] */
    private function listFilesRecursive(string $dir, ?string $extFilter, int $limit): array
    {
        $files = [];
        try {
            $extMatch = $extFilter !== null
                ? strtolower(ltrim(pathinfo($extFilter, PATHINFO_EXTENSION) ?: $extFilter, '.'))
                : null;

            $it = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::LEAVES_ONLY
            );

            foreach ($it as $file) {
                if (count($files) >= $limit) {
                    break;
                }
                if (!$file->isFile()) {
                    continue;
                }
                $fext = strtolower($file->getExtension());
                if (!in_array($fext, self::ALLOWED_EXT, true)) {
                    continue;
                }
                if ($extMatch !== null && $fext !== $extMatch) {
                    continue;
                }
                // skip hidden / vendor / node_modules
                $pathStr = $file->getPathname();
                if (preg_match('#/(\.[^/]+|vendor|node_modules)/#', substr($pathStr, strlen($dir)))) {
                    continue;
                }
                $files[] = $pathStr;
            }
        } catch (\Throwable) {
            // permission error etc — return what we have
        }

        return $files;
    }

    /**
     * @param string $dir
     * @param int $maxDepth
     * @param int $currentDepth
     * @param string $extFilter
     */
    private function buildTree(string $dir, int $maxDepth, int $currentDepth, string $extFilter): string
    {
        if ($currentDepth > $maxDepth) {
            return '';
        }

        $out = '';
        $indent = str_repeat('  ', $currentDepth);
        $items = @scandir($dir);
        if ($items === false) {
            return '';
        }

        foreach ($items as $item) {
            if ($item === '.' || $item === '..' || str_starts_with($item, '.')) {
                continue;
            }
            // skip common non-source dirs
            if (in_array($item, ['vendor', 'node_modules', '.git', 'dist', 'build'], true)) {
                continue;
            }

            $fullPath = $dir.'/'.$item;
            if (is_dir($fullPath)) {
                $out .= "{$indent}📁 {$item}/\n";
                if ($currentDepth < $maxDepth) {
                    $out .= $this->buildTree($fullPath, $maxDepth, $currentDepth + 1, $extFilter);
                }
            } else {
                $fext = strtolower(pathinfo($item, PATHINFO_EXTENSION));
                if (!in_array($fext, self::ALLOWED_EXT, true)) {
                    continue;
                }
                if ($extFilter !== '' && $fext !== $extFilter) {
                    continue;
                }
                $size = @filesize($fullPath);
                $kb = $size !== false ? round($size / 1024, 1).'KB' : '?';
                $out .= "{$indent}  📄 {$item} ({$kb})\n";
            }
        }

        return $out;
    }
}
