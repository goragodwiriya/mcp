<?php
/**
 * Importer Tools — นำเข้าไฟล์/โฟลเดอร์เข้า Knowledge Base
 */

declare (strict_types = 1);

require_once __DIR__.'/secret_guard.php';

class ImporterTools
{
    private int $chunkSize;
    private int $chunkOverlap;
    private array $allowedExt;
    private array $defaults;
    private array $allowedScopeNames;
    private array $allowedPaths;

    /**
     * @param PDO $pdo
     * @param array $config
     */
    public function __construct(private PDO $pdo, array $config)
    {
        $this->chunkSize = $config['chunk_size'] ?? 10000;
        $this->chunkOverlap = $config['chunk_overlap'] ?? 200;
        $this->allowedExt = $config['allowed_extensions'] ?? ['php', 'md', 'txt', 'js', 'css', 'html', 'json', 'sql'];
        $this->defaults = $config['knowledge_defaults'] ?? [
            'scope_type' => 'project',
            'scope_name' => 'default',
            'area' => 'general',
            'kind' => 'reference',
            'confidence' => 'draft',
            'status' => 'active',
            'source_type' => 'imported_file'
        ];
        $this->allowedScopeNames = $config['allowed_scope_names'] ?? ['Kotchasan', 'Now.js'];

        $this->allowedPaths = $config['file_context']['allowed_paths'] ?? [];

        if ($this->chunkOverlap >= $this->chunkSize) {
            throw new InvalidArgumentException(
                "chunk_overlap ({$this->chunkOverlap}) ต้องน้อยกว่า chunk_size ({$this->chunkSize})"
            );
        }
    }

    public function getToolDefinitions(): array
    {
        return [
            [
                'name' => 'import_file',
                'description' => 'อ่านไฟล์จาก filesystem แล้วเก็บเข้า knowledge base (รองรับ .php .md .txt .js .css .html .json .sql .xml .yaml)',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'path' => ['type' => 'string', 'description' => 'absolute path ของไฟล์'],
                        'tags' => ['type' => 'string', 'description' => 'comma-separated tags (optional)'],
                        'scope_type' => ['type' => 'string', 'enum' => ['framework', 'project', 'operations'], 'description' => 'ขอบเขตความรู้'],
                        'scope_name' => ['type' => 'string', 'description' => 'เช่น Kotchasan, Now.js, project name'],
                        'area' => ['type' => 'string', 'description' => 'เช่น routing, docs, css, build'],
                        'kind' => ['type' => 'string', 'enum' => ['reference', 'canonical', 'pattern', 'runbook'], 'description' => 'ชนิดความรู้ (default reference)'],
                        'confidence' => ['type' => 'string', 'enum' => ['draft', 'doc-based', 'source-validated', 'runtime-verified'], 'description' => 'ระดับความเชื่อมั่น (default draft)'],
                        'project_name' => ['type' => 'string', 'description' => 'ชื่อโปรเจกต์ (optional)'],
                        'source_type' => ['type' => 'string', 'description' => 'default imported_file']
                    ],
                    'required' => ['path']
                ]
            ],
            [
                'name' => 'import_directory',
                'description' => 'Scan โฟลเดอร์แล้ว import ไฟล์ทั้งหมดเข้า knowledge base',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'path' => ['type' => 'string', 'description' => 'absolute path ของโฟลเดอร์'],
                        'pattern' => ['type' => 'string', 'description' => 'glob pattern เช่น *.md, *.php (optional — default: ทุกไฟล์ที่รองรับ)'],
                        'tags' => ['type' => 'string', 'description' => 'comma-separated tags (optional)'],
                        'recursive' => ['type' => 'boolean', 'description' => 'ค้นหาใน sub-folder ด้วยหรือไม่ (default true)'],
                        'scope_type' => ['type' => 'string', 'enum' => ['framework', 'project', 'operations'], 'description' => 'ขอบเขตความรู้'],
                        'scope_name' => ['type' => 'string', 'description' => 'เช่น Kotchasan, Now.js, project name'],
                        'area' => ['type' => 'string', 'description' => 'เช่น docs, routing, css, build'],
                        'kind' => ['type' => 'string', 'enum' => ['reference', 'canonical', 'pattern', 'runbook'], 'description' => 'ชนิดความรู้ (default reference)'],
                        'confidence' => ['type' => 'string', 'enum' => ['draft', 'doc-based', 'source-validated', 'runtime-verified'], 'description' => 'ระดับความเชื่อมั่น (default draft)'],
                        'project_name' => ['type' => 'string', 'description' => 'ชื่อโปรเจกต์ (optional)'],
                        'source_type' => ['type' => 'string', 'description' => 'default imported_file']
                    ],
                    'required' => ['path']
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
            'import_file' => $this->importFile($args),
            'import_directory' => $this->importDirectory($args),
            default => throw new InvalidArgumentException("Unknown import tool: $name"),
        };
    }

    // ─── import_file ────────────────────────────────────────────────────────────

    /**
     * @param array $args
     * @return mixed
     */
    private function importFile(array $args): string
    {
        $path = $args['path'];
        $meta = $this->normalizeMetadata($args);

        if (($denied = $this->guardPath($path)) !== null) {
            return $denied;
        }

        if (!file_exists($path)) {
            return "❌ ไม่พบไฟล์: $path";
        }

        if (!is_file($path)) {
            return "❌ ไม่ใช่ไฟล์: $path";
        }

        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if (!in_array($ext, $this->allowedExt)) {
            return "❌ นามสกุล .$ext ไม่รองรับ (allowed: ".implode(', ', $this->allowedExt).")";
        }

        $content = file_get_contents($path);
        if ($content === false) {
            return "❌ อ่านไฟล์ไม่ได้: $path";
        }

        if (trim($content) === '') {
            return "⚠️ ไฟล์ว่างเปล่า: $path";
        }
        if (($denied = SecretGuard::denyReason($path, $content)) !== null) {
            return $denied;
        }

        $title = basename($path);
        $result = $this->storeContent($path, $title, $content, $args['tags'] ?? null, $meta);

        return $result;
    }

    // ─── import_directory ───────────────────────────────────────────────────────

    /**
     * @param array $args
     * @return mixed
     */
    private function importDirectory(array $args): string
    {
        $dirPath = rtrim($args['path'], '/');
        $pattern = $args['pattern'] ?? null;
        $meta = $this->normalizeMetadata($args);
        $recursive = $args['recursive'] ?? true;

        if (($denied = $this->guardPath($dirPath)) !== null) {
            return $denied;
        }

        if (!is_dir($dirPath)) {
            return "❌ ไม่พบโฟลเดอร์: $dirPath";
        }

        // ตรวจทีละไฟล์ด้วย เพราะ symlink ในโฟลเดอร์อาจชี้ออกนอก allowed_paths
        $files = array_filter(
            $this->scanDir($dirPath, $pattern, $recursive),
            fn(string $file): bool => $this->guardPath($file) === null
        );
        if (empty($files)) {
            return "⚠️ ไม่พบไฟล์ที่รองรับใน $dirPath";
        }

        $imported = 0;
        $skipped = 0;
        $errors = [];
        $log = [];

        foreach ($files as $path) {
            $content = file_get_contents($path);
            if ($content === false || trim($content) === '') {
                $skipped++;
                continue;
            }
            if (($denied = SecretGuard::denyReason($path, $content)) !== null) {
                $errors[] = $denied;
                continue;
            }

            $title = basename($path);
            $result = $this->storeContent($path, $title, $content, $args['tags'] ?? null, $meta);

            if (str_starts_with($result, '❌')) {
                $errors[] = $result;
            } else {
                $imported++;
                // เก็บเฉพาะ summary สั้นๆ
                $log[] = "  ✅ ".basename($path);
            }
        }

        $out = "📥 Import สำเร็จ $imported ไฟล์";
        if ($skipped) {
            $out .= ", ข้าม $skipped ไฟล์ (ว่างเปล่า)";
        }

        if ($errors) {
            $out .= ", ผิดพลาด ".count($errors)." ไฟล์";
        }

        $out .= " จาก $dirPath\n\n";
        $out .= implode("\n", array_slice($log, 0, 50)); // แสดงสูงสุด 50 รายการ
        if (count($log) > 50) {
            $out .= "\n  ...และอีก ".(count($log) - 50)." ไฟล์";
        }

        if ($errors) {
            $out .= "\n\nErrors:\n".implode("\n", array_slice($errors, 0, 5));
        }

        return $out;
    }

    // ─── Helpers ────────────────────────────────────────────────────────────────

    /**
     * ตรวจว่านำเข้า path นี้ได้หรือไม่ — คืน null เมื่อผ่าน หรือข้อความ error
     * ผู้เรียกที่ลบข้อมูลเดิมก่อนนำเข้าต้องเรียกเมธอดนี้ก่อนลบ
     */
    public function guardPath(string $path): ?string
    {
        if (empty($this->allowedPaths)) {
            return "❌ importer ยังไม่ได้ config allowed_paths\n".
                "💡 เพิ่ม 'file_context' => ['allowed_paths' => ['/your/project']] ใน config.php";
        }

        $realPath = realpath($path) ?: $path;

        // ไฟล์ที่เก็บความลับห้ามเข้า KB แม้อยู่ใต้ allowed_paths
        if (!is_dir($realPath) && ($denied = SecretGuard::denyReason($realPath)) !== null) {
            return $denied;
        }

        foreach ($this->allowedPaths as $allowed) {
            $realAllowed = rtrim(realpath($allowed) ?: $allowed, '/');
            if ($realPath === $realAllowed || str_starts_with($realPath, $realAllowed.'/')) {
                return null;
            }
        }

        return "❌ Path ไม่ได้รับอนุญาต: $path\n".
            "💡 เพิ่ม path นี้ใน config.php → file_context.allowed_paths";
    }

    /**
     * เก็บ content เข้า DB — แบ่ง chunk ถ้าใหญ่เกิน, update ถ้า source ซ้ำ
     */
    private function storeContent(string $source, string $title, string $content, ?string $tags, array $meta): string
    {
        // ลบ chunks เดิมที่ importer สร้างจาก source นี้ (re-import = update)
        // เฉพาะแถวที่ title เป็นชื่อไฟล์ — บันทึกที่คนเขียนแล้วตั้ง source เป็นไฟล์เดียวกันต้องไม่หาย
        $del = $this->pdo->prepare('DELETE FROM knowledge WHERE source = ? AND (title = ? OR title LIKE ?)');
        $del->execute([$source, $title, addcslashes($title, '%_\\').' (ส่วนที่ %']);
        $deleted = $del->rowCount();

        $chunks = $this->splitIntoChunks($content);
        $total = count($chunks);
        $ins = $this->pdo->prepare(
            'INSERT INTO knowledge (title, content, source, tags, scope_type, scope_name, area, kind, confidence, status, source_type, project_name, chunk_index, chunk_total)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );

        foreach ($chunks as $i => $chunk) {
            $chunkTitle = $total > 1 ? "$title (ส่วนที่ ".($i + 1)."/$total)" : $title;
            $ins->execute([
                $chunkTitle,
                $chunk,
                $source,
                $tags,
                $meta['scope_type'],
                $meta['scope_name'],
                $meta['area'],
                $meta['kind'],
                $meta['confidence'],
                $meta['status'],
                $meta['source_type'],
                $meta['project_name'],
                $i,
                $total
            ]);
        }

        $action = $deleted > 0 ? 'อัปเดต' : 'เพิ่ม';
        $suffix = $total > 1 ? " ($total chunks)" : '';
        return "✅ $action '$title'$suffix สำเร็จ [{$meta['scope_type']}:{$meta['scope_name']}]";
    }

    /**
     * @param array $args
     * @return mixed
     */
    private function normalizeMetadata(array $args): array
    {
        $meta = [
            'scope_type' => $args['scope_type'] ?? $this->defaults['scope_type'],
            'scope_name' => $args['scope_name'] ?? $this->defaults['scope_name'],
            'area' => $args['area'] ?? $this->defaults['area'],
            'kind' => $args['kind'] ?? $this->defaults['kind'],
            'confidence' => $args['confidence'] ?? $this->defaults['confidence'],
            'status' => $args['status'] ?? $this->defaults['status'],
            'source_type' => $args['source_type'] ?? 'imported_file',
            'project_name' => $args['project_name'] ?? null
        ];

        if ($meta['scope_type'] === 'framework' && !in_array($meta['scope_name'], $this->allowedScopeNames)) {
            throw new InvalidArgumentException('framework scope_name ต้องเป็น Now.js หรือ Kotchasan เท่านั้น');
        }

        return $meta;
    }

    /**
     * แบ่ง text เป็น chunks ที่มี overlap
     */
    private function splitIntoChunks(string $text): array
    {
        if (mb_strlen($text) <= $this->chunkSize) {
            return [$text];
        }

        $chunks = [];
        $len = mb_strlen($text);
        $start = 0;

        while ($start < $len) {
            $end = min($start + $this->chunkSize, $len);
            $chunks[] = mb_substr($text, $start, $end - $start);
            if ($end >= $len) {
                break; // ถึงท้าย string แล้ว — หยุด (ป้องกัน infinite loop)
            }
            $start = $end - $this->chunkOverlap;
        }

        return $chunks;
    }

    /**
     * Scan directory และคืน absolute paths ของไฟล์ที่ตรง pattern
     */
    private function scanDir(string $dir, ?string $pattern, bool $recursive): array
    {
        $files = [];

        if ($recursive) {
            $iter = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::SELF_FIRST
            );
        } else {
            $iter = new DirectoryIterator($dir);
        }

        foreach ($iter as $file) {
            if (!$file->isFile()) {
                continue;
            }

            $ext = strtolower($file->getExtension());
            if (!in_array($ext, $this->allowedExt)) {
                continue;
            }

            if ($pattern) {
                if (!fnmatch($pattern, $file->getFilename())) {
                    continue;
                }

            }

            $files[] = $file->getRealPath();
        }

        sort($files);
        return $files;
    }
}
