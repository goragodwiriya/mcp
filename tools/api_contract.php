<?php
/**
 * API Contract Tools — ตรวจว่าเอกสารยังตรงกับซอร์สจริงหรือไม่
 *
 * เหตุผลที่ tool นี้อยู่ใน MCP ไม่ใช่ในรีโปใดรีโปหนึ่ง:
 * โฟลเดอร์สาย Now.js / Kotchasan ในเครื่องมีหลายสิบตัว การก๊อปสคริปต์ตรวจ
 * ไปไว้ทีละที่คือการสร้างความจริงชุดที่สองแบบเดียวกับที่กำลังจะแก้
 *
 * Security: อ่านได้เฉพาะ path ที่อยู่ใน config file_context.allowed_paths
 */

declare (strict_types = 1);

class ApiContractTools
{
    /** โปรไฟล์สำเร็จรูปต่อ stack — ไม่ต้องระบุ source_dir/docs_dir เอง */
    private const PROFILES = [
        'nowjs' => [
            'source_dir' => 'Now/js',
            'source_ext' => 'js',
            'docs_dirs' => ['docs/th', 'docs/en'],
            'docs_ext' => 'md'
        ],
        'kotchasan' => [
            'source_dir' => 'Kotchasan',
            'source_ext' => 'php',
            'docs_dirs' => ['docs/th', 'docs/en'],
            'docs_ext' => 'md'
        ]
    ];

    private array $allowedPaths;

    /**
     * @param PDO $pdo
     * @param array $config
     */
    public function __construct(private PDO $pdo, array $config = [])
    {
        $this->allowedPaths = $config['file_context']['allowed_paths'] ?? [];
    }

    public function getToolDefinitions(): array
    {
        $shared = [
            'repo_path' => ['type' => 'string', 'description' => 'absolute path ของ repo เช่น /mnt/Server/htdocs/nowjs'],
            'profile' => ['type' => 'string', 'enum' => ['nowjs', 'kotchasan'], 'description' => 'โปรไฟล์ stack (default nowjs)'],
            'source_dir' => ['type' => 'string', 'description' => 'override โฟลเดอร์ซอร์ส (optional)'],
            'docs_dirs' => ['type' => 'string', 'description' => 'override โฟลเดอร์เอกสาร คั่นด้วย comma (optional)']
        ];

        return [
            [
                'name' => 'api_contract_check',
                'description' => 'ตรวจว่าเอกสารยังตรงกับซอร์สหรือไม่ — คืนเมธอดที่เอกสารอ้างแต่ซอร์สไม่มี, คลาสที่ไม่มีเอกสาร, และไฟล์ที่แต่ละภาษาไม่ตรงกัน (อ่านอย่างเดียว)',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => $shared + [
                        'section' => ['type' => 'string', 'enum' => ['all', 'ghost', 'undocumented', 'lang'], 'description' => 'เลือกดูเฉพาะบางส่วน (default all)'],
                        'limit' => ['type' => 'integer', 'description' => 'จำกัดจำนวนบรรทัดต่อส่วน (default 200)']
                    ],
                    'required' => ['repo_path']
                ]
            ],
            [
                'name' => 'api_contract_kb_impact',
                'description' => 'ดูว่า knowledge chunk ไหนใน KB มีเนื้อหาอ้างเมธอดที่ซอร์สไม่มีอยู่จริง (อ่านอย่างเดียว ไม่แก้ข้อมูล)',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => $shared + [
                        'kb_source_prefix' => ['type' => 'string', 'description' => 'จำกัดเฉพาะ chunk ที่ source ขึ้นต้นด้วย prefix นี้ (default = repo_path)'],
                        'limit' => ['type' => 'integer', 'description' => 'จำนวน chunk สูงสุดที่แสดง (default 100)']
                    ],
                    'required' => ['repo_path']
                ]
            ],
            [
                'name' => 'api_contract_sync',
                'description' => 'เปลี่ยน knowledge chunk ที่อ้างเมธอดซึ่งซอร์สไม่มี ให้เป็น deprecated — ย้อนกลับได้ด้วย knowledge_update ต้องส่ง confirm=true',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => $shared + [
                        'kb_source_prefix' => ['type' => 'string', 'description' => 'จำกัดเฉพาะ chunk ที่ source ขึ้นต้นด้วย prefix นี้ (default = repo_path)'],
                        'confirm' => ['type' => 'boolean', 'description' => 'ต้องเป็น true จึงจะเขียนจริง มิฉะนั้นเป็น dry run']
                    ],
                    'required' => ['repo_path']
                ]
            ]
        ];
    }

    public function handle(string $name, array $args): mixed
    {
        return match ($name) {
            'api_contract_check' => $this->check($args),
            'api_contract_kb_impact' => $this->kbImpact($args, false),
            'api_contract_sync' => $this->kbImpact($args, true),
            default => throw new InvalidArgumentException("Unknown api_contract tool: $name"),
        };
    }

    // ───────────────────────────── tools ─────────────────────────────

    /**
     * @param array $args
     */
    private function check(array $args): string
    {
        $guard = $this->guardPath($args['repo_path']);
        if ($guard !== null) {
            return $guard;
        }

        $section = $args['section'] ?? 'all';
        $limit = max(1, (int) ($args['limit'] ?? 200));
        $scan = $this->scan($args);
        if (is_string($scan)) {
            return $scan;
        }

        $out = "📐 API contract — {$scan['repo']}\n";
        $out .= "โปรไฟล์ {$scan['profile']} · ซอร์ส ".count($scan['sourceMethods'])." คลาส · เอกสาร ".count($scan['docFiles'])." ไฟล์\n\n";

        if ($section === 'all' || $section === 'ghost') {
            $out .= $this->renderGhosts($scan, $limit);
        }
        if ($section === 'all' || $section === 'undocumented') {
            $out .= $this->renderUndocumented($scan, $limit);
        }
        if ($section === 'all' || $section === 'lang') {
            $out .= $this->renderLangGaps($scan, $limit);
        }

        $out .= "\nℹ️ การตรวจนี้เทียบเฉพาะ *ชื่อ* เมธอดที่เอกสารประกาศเป็นหัวข้อ ไม่ได้เทียบ signature\n";
        $out .= "   ถ้าเมธอดถูกเรียกที่ไหนสักแห่งในไฟล์ซอร์ส จะไม่ถูกนับว่าหาย — ตั้งใจให้พลาดฝั่งไม่กล่าวหาเกินจริง\n";

        return $out;
    }

    /**
     * @param array $args
     * @param bool $write เขียนจริงหรือแค่รายงาน
     */
    private function kbImpact(array $args, bool $write): string
    {
        $guard = $this->guardPath($args['repo_path']);
        if ($guard !== null) {
            return $guard;
        }

        $scan = $this->scan($args);
        if (is_string($scan)) {
            return $scan;
        }

        $ghosts = $scan['ghosts'];
        if (empty($ghosts)) {
            return "✅ ไม่พบเมธอดที่เอกสารอ้างแต่ซอร์สไม่มี — ไม่มีอะไรต้องทำกับ KB";
        }

        $prefix = rtrim((string) ($args['kb_source_prefix'] ?? $scan['repo']), '/');
        $limit = max(1, (int) ($args['limit'] ?? 100));
        $confirm = !empty($args['confirm']);

        $hits = $this->findAffectedChunks($ghosts, $prefix);

        if (empty($hits)) {
            $ghostCount = 0;
            foreach ($ghosts as $methods) {
                $ghostCount += count($methods);
            }

            return "✅ พบเมธอดที่ไม่มีในซอร์ส $ghostCount รายการ".
                "\n   แต่ไม่มี knowledge chunk ใดที่ source ขึ้นต้นด้วย '$prefix' อ้างถึงเมธอดเหล่านั้น".
                "\n💡 ถ้า KB import มาจากรีโปอื่น ให้ส่ง kb_source_prefix ของรีโปนั้นแทน";
        }

        $mode = $write ? ($confirm ? 'เขียนจริง' : 'dry run — ยังไม่เขียน') : 'รายงานอย่างเดียว';
        $out = "🎯 KB impact — prefix '$prefix' · $mode\n";
        $out .= "chunk ที่ได้รับผลกระทบ ".count($hits)." รายการ\n\n";

        $shown = 0;
        foreach ($hits as $hit) {
            if ($shown++ >= $limit) {
                $out .= "… และอีก ".(count($hits) - $limit)." รายการ\n";
                break;
            }
            $out .= "[{$hit['id']}] {$hit['title']}\n";
            $out .= "    {$hit['kind']} | {$hit['confidence']} | {$hit['status']}\n";
            $out .= "    🔗 {$hit['source']}\n";
            $out .= "    อ้างถึง: ".implode(', ', array_map(static fn ($m) => $m.'()', $hit['methods']))."\n";
        }

        if (!$write) {
            $out .= "\n💡 เรียก api_contract_sync พร้อม confirm=true เพื่อเปลี่ยน chunk เหล่านี้เป็น deprecated";
            return $out;
        }

        if (!$confirm) {
            $out .= "\n⚠️ ยังไม่ได้เขียน — ส่ง confirm=true เพื่อยืนยัน";
            return $out;
        }

        $stmt = $this->pdo->prepare(
            "UPDATE knowledge SET status = 'deprecated', last_verified_at = NOW() WHERE id = ? AND status = 'active'"
        );
        $changed = 0;
        foreach ($hits as $hit) {
            $stmt->execute([$hit['id']]);
            $changed += $stmt->rowCount();
        }

        $out .= "\n🗃️ เปลี่ยนเป็น deprecated แล้ว $changed รายการ";
        $out .= "\n↩️ ย้อนกลับได้ด้วย knowledge_update โดยตั้ง status=active";
        return $out;
    }

    // ───────────────────────────── core ─────────────────────────────

    /**
     * สแกนซอร์สและเอกสารของ repo แล้วคืนโครงสร้างเปรียบเทียบ
     *
     * @param array $args
     *
     * @return array|string array เมื่อสำเร็จ, string เมื่อมีข้อผิดพลาด
     */
    private function scan(array $args): array|string
    {
        $repo = rtrim($args['repo_path'], '/');
        $profileName = $args['profile'] ?? 'nowjs';
        $profile = self::PROFILES[$profileName] ?? self::PROFILES['nowjs'];

        $sourceDir = $repo.'/'.trim($args['source_dir'] ?? $profile['source_dir'], '/');
        $docsDirs = [];
        if (!empty($args['docs_dirs'])) {
            foreach (explode(',', $args['docs_dirs']) as $d) {
                $docsDirs[] = $repo.'/'.trim(trim($d), '/');
            }
        } else {
            foreach ($profile['docs_dirs'] as $d) {
                $docsDirs[] = $repo.'/'.$d;
            }
        }

        if (!is_dir($sourceDir)) {
            return "❌ ไม่พบโฟลเดอร์ซอร์ส: $sourceDir\n💡 ระบุ source_dir เองถ้าโครงสร้างต่างจากโปรไฟล์ '$profileName'";
        }

        $sourceMethods = [];
        foreach (glob($sourceDir.'/*.'.$profile['source_ext']) ?: [] as $file) {
            $class = basename($file, '.'.$profile['source_ext']);
            $body = (string) file_get_contents($file);
            $sourceMethods[$class] = [
                'path' => $file,
                'body' => $body,
                'methods' => $this->extractSourceMethods($body)
            ];
        }

        // เอกสารของแต่ละภาษา: lang => [ชื่อไฟล์ => path]
        $docFilesByLang = [];
        foreach ($docsDirs as $dir) {
            $lang = basename($dir);
            $docFilesByLang[$lang] = [];
            if (!is_dir($dir)) {
                continue;
            }
            foreach ($this->listDocs($dir, $profile['docs_ext']) as $path) {
                $docFilesByLang[$lang][basename($path, '.'.$profile['docs_ext'])] = $path;
            }
        }

        // รวมรายชื่อไฟล์เอกสารทุกภาษา
        $docFiles = [];
        foreach ($docFilesByLang as $files) {
            foreach ($files as $name => $path) {
                $docFiles[$name] = true;
            }
        }

        // หาเมธอดผี: เอกสารประกาศไว้เป็นหัวข้อ แต่ซอร์สไม่มี
        $ghosts = [];
        foreach ($sourceMethods as $class => $src) {
            foreach ($docFilesByLang as $lang => $files) {
                if (!isset($files[$class])) {
                    continue;
                }
                $documented = $this->extractDocumentedMethods((string) file_get_contents($files[$class]), $class);
                foreach ($documented as $method) {
                    if (!$this->sourceMentions($src['body'], $method)) {
                        $ghosts[$class][$method][] = $lang;
                    }
                }
            }
        }
        foreach ($ghosts as $class => $methods) {
            foreach ($methods as $method => $langs) {
                $ghosts[$class][$method] = array_values(array_unique($langs));
            }
            ksort($ghosts[$class]);
        }
        ksort($ghosts);

        // คลาสที่ไม่มีเอกสารสักภาษา
        $undocumented = [];
        foreach (array_keys($sourceMethods) as $class) {
            if (!isset($docFiles[$class])) {
                $undocumented[] = $class;
            }
        }
        sort($undocumented);

        // ไฟล์ที่มีในภาษาหนึ่งแต่ขาดอีกภาษา
        $langGaps = [];
        $langs = array_keys($docFilesByLang);
        foreach ($docFiles as $name => $_) {
            $missing = [];
            foreach ($langs as $lang) {
                if (!isset($docFilesByLang[$lang][$name])) {
                    $missing[] = $lang;
                }
            }
            if (!empty($missing) && count($missing) < count($langs)) {
                $langGaps[$name] = $missing;
            }
        }
        ksort($langGaps);

        return [
            'repo' => $repo,
            'profile' => $profileName,
            'sourceMethods' => $sourceMethods,
            'docFiles' => $docFiles,
            'docFilesByLang' => $docFilesByLang,
            'ghosts' => $ghosts,
            'undocumented' => $undocumented,
            'langGaps' => $langGaps
        ];
    }

    /**
     * ดึงชื่อเมธอดที่เอกสารประกาศเป็นหัวข้อ เช่น "### TableManager.setData(" หรือ "### setData("
     *
     * @param string $markdown
     * @param string $class
     *
     * @return array<int, string>
     */
    private function extractDocumentedMethods(string $markdown, string $class): array
    {
        $pattern = '/^#{2,4}[ \t]+`?(?:'.preg_quote($class, '/').'\.)?([a-z_][A-Za-z0-9_]*)[ \t]*\(/m';
        if (!preg_match_all($pattern, $markdown, $m)) {
            return [];
        }
        return array_values(array_unique($m[1]));
    }

    /**
     * ดึงชื่อเมธอดสาธารณะจากซอร์ส — รองรับทั้ง object literal และ ES class
     * ตัดตัวที่ขึ้นต้นด้วย _ ออก เพราะถือเป็นภายใน
     *
     * @param string $body
     *
     * @return array<int, string>
     */
    private function extractSourceMethods(string $body): array
    {
        if (!preg_match_all('/^[ \t]{2,4}(?:static[ \t]+)?(?:async[ \t]+)?([a-z][A-Za-z0-9_]*)[ \t]*\(/m', $body, $m)) {
            return [];
        }

        // คำสงวนที่ตามด้วยวงเล็บและอยู่ระดับย่อหน้าเดียวกับเมธอด — ไม่ใช่ชื่อเมธอด
        $keywords = ['for', 'if', 'while', 'switch', 'catch', 'do', 'else', 'return', 'with'];
        $names = array_values(array_diff(array_unique($m[1]), $keywords));
        sort($names);

        return $names;
    }

    /**
     * เดาว่าเมธอดผีน่าจะหมายถึงตัวไหนในซอร์ส
     * คืน [ชื่อที่เดา, เหตุผล] หรือ [null, ''] เมื่อไม่มีอะไรใกล้พอ
     *
     * @param string $ghost
     * @param array<int, string> $real
     *
     * @return array{0: ?string, 1: string}
     */
    private function suggestRename(string $ghost, array $real): array
    {
        $lower = strtolower($ghost);

        // ชื่อจริงที่ขึ้นต้นด้วยชื่อในเอกสาร เช่น start → startLoading
        // เลือกตัวที่ยาวเกินมาน้อยที่สุด มิฉะนั้น cancel จะไปได้ cancelAllOperations แทน cancelLoading
        $prefixed = null;
        foreach ($real as $name) {
            if ($name === $ghost || !str_starts_with(strtolower($name), $lower)) {
                continue;
            }
            if ($prefixed === null || strlen($name) < strlen($prefixed)) {
                $prefixed = $name;
            }
        }
        if ($prefixed !== null) {
            return [$prefixed, 'ชื่อจริงขึ้นต้นด้วยชื่อในเอกสาร'];
        }

        // คำใกล้เคียงที่สุด โดยต้องขึ้นต้นด้วยตัวอักษรชุดเดียวกัน
        // กันไม่ให้ setValues ไปเดาว่าเป็น getValues ซึ่งความหมายตรงข้าม
        $stem = substr($lower, 0, 3);
        $best = null;
        $bestScore = PHP_INT_MAX;
        $budget = max(2, (int) floor(strlen($ghost) / 3));
        foreach ($real as $name) {
            if (!str_starts_with(strtolower($name), $stem)) {
                continue;
            }
            $d = levenshtein($lower, strtolower($name));
            if ($d < $bestScore) {
                $bestScore = $d;
                $best = $name;
            }
        }

        if ($best !== null && $bestScore <= $budget) {
            return [$best, "ต่างกัน $bestScore ตัวอักษร"];
        }

        return [null, ''];
    }

    /**
     * ซอร์สกล่าวถึงเมธอดนี้หรือไม่ — จงใจหลวมเพื่อไม่ให้กล่าวหาเกินจริง
     * นับว่ามี ถ้าเจอ name ตามด้วย ( หรือ : หรือ = ที่ไม่ได้เป็นส่วนของ identifier อื่น
     *
     * @param string $body
     * @param string $method
     */
    private function sourceMentions(string $body, string $method): bool
    {
        return (bool) preg_match(
            '/(?<![A-Za-z0-9_$])'.preg_quote($method, '/').'\s*[:(=]/',
            $body
        );
    }

    /**
     * ไล่ไฟล์เอกสารรวม sub-folder เช่น docs/th/form-elements
     *
     * @param string $dir
     * @param string $ext
     *
     * @return array<int, string>
     */
    private function listDocs(string $dir, string $ext): array
    {
        $found = glob($dir.'/*.'.$ext) ?: [];
        foreach (glob($dir.'/*', GLOB_ONLYDIR) ?: [] as $sub) {
            $found = array_merge($found, $this->listDocs($sub, $ext));
        }
        return $found;
    }

    /**
     * หา knowledge chunk ที่มาจากไฟล์เอกสารของคลาสนั้น และเนื้อหาอ้างเมธอดผี
     *
     * @param array $ghosts class => method => langs
     * @param string $prefix
     *
     * @return array<int, array>
     */
    private function findAffectedChunks(array $ghosts, string $prefix): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT id, title, source, content, kind, confidence, status
             FROM knowledge
             WHERE status = 'active' AND (source = ? OR source LIKE ?) AND source LIKE ?"
        );

        // ต่อ '/' ท้าย prefix เสมอ มิฉะนั้น '/htdocs/nowjs' จะแมตช์ '/htdocs/nowjs-parts' ด้วย
        $prefixDir = $prefix.'/%';

        $hits = [];
        foreach ($ghosts as $class => $methods) {
            $stmt->execute([$prefix, $prefixDir, '%'.$class.'.md']);
            foreach ($stmt->fetchAll() as $row) {
                $matched = [];
                foreach (array_keys($methods) as $method) {
                    // ต้องเจอในรูป Class.method( หรือ .method( จึงถือว่าเอกสารสอน API นี้จริง
                    if (preg_match('/(?<![A-Za-z0-9_$])'.preg_quote($class, '/').'\.'.preg_quote((string) $method, '/').'\s*\(/', (string) $row['content'])) {
                        $matched[] = (string) $method;
                    }
                }
                if (!empty($matched)) {
                    $row['methods'] = $matched;
                    unset($row['content']);
                    $hits[(int) $row['id']] = $row;
                }
            }
        }

        ksort($hits);
        return array_values($hits);
    }

    // ───────────────────────────── render ─────────────────────────────

    /**
     * @param array $scan
     * @param int $limit
     */
    private function renderGhosts(array $scan, int $limit): string
    {
        $total = 0;
        foreach ($scan['ghosts'] as $methods) {
            $total += count($methods);
        }

        if ($total === 0) {
            return "✅ เอกสารไม่ได้อ้างเมธอดที่ซอร์สไม่มี\n\n";
        }

        // แยกเป็นสองกอง: เปลี่ยนชื่อได้ กับไม่มีของเทียบ — คนละการตัดสินใจกันคนละแบบ
        $renamable = [];
        $missing = [];
        foreach ($scan['ghosts'] as $class => $methods) {
            $real = $scan['sourceMethods'][$class]['methods'] ?? [];
            foreach ($methods as $method => $langs) {
                [$guess, $why] = $this->suggestRename((string) $method, $real);
                $row = [$class, (string) $method, $langs, $guess, $why];
                if ($guess !== null) {
                    $renamable[] = $row;
                } else {
                    $missing[] = $row;
                }
            }
        }

        $out = "❌ เมธอดที่เอกสารอ้างแต่ซอร์สไม่มี — $total รายการ\n";
        $out .= "   เปลี่ยนชื่อน่าจะพอ ".count($renamable)." · ไม่มีของเทียบเลย ".count($missing)."\n";

        if (!empty($renamable)) {
            $out .= "\n  ▸ น่าจะแค่เปลี่ยนชื่อ — ตรวจ signature ก่อนแก้\n";
            foreach (array_slice($renamable, 0, $limit) as [$class, $method, $langs, $guess, $why]) {
                $out .= "    $class.$method()  →  $guess()\n";
                $out .= "        [".implode(', ', $langs)."] $why\n";
            }
        }

        if (!empty($missing)) {
            $out .= "\n  ▸ ไม่มีอะไรใกล้เคียงในซอร์ส — เอกสารบรรยายของที่ไม่เคยมี\n";
            $out .= "    ต้องเลือกว่าจะลบหัวข้อออก หรือถือเป็นฟีเจอร์ที่ยังไม่ได้ทำ\n";
            foreach (array_slice($missing, 0, $limit) as [$class, $method, $langs]) {
                $out .= "    $class.$method()  [".implode(', ', $langs)."]\n";
            }
        }

        return $out."\n";
    }

    /**
     * @param array $scan
     * @param int $limit
     */
    private function renderUndocumented(array $scan, int $limit): string
    {
        $list = $scan['undocumented'];
        if (empty($list)) {
            return "✅ ทุกคลาสมีเอกสาร\n\n";
        }
        $out = "⚠️ คลาสที่ไม่มีเอกสาร — ".count($list)." จาก ".count($scan['sourceMethods'])."\n";
        foreach (array_slice($list, 0, $limit) as $class) {
            $out .= "    · $class\n";
        }
        if (count($list) > $limit) {
            $out .= "    … และอีก ".(count($list) - $limit)."\n";
        }
        return $out."\n";
    }

    /**
     * @param array $scan
     * @param int $limit
     */
    private function renderLangGaps(array $scan, int $limit): string
    {
        $gaps = $scan['langGaps'];
        if (empty($gaps)) {
            return "✅ เอกสารทุกภาษามีไฟล์ครบเท่ากัน\n\n";
        }
        $out = "🌐 เอกสารที่มีไม่ครบทุกภาษา — ".count($gaps)." ไฟล์\n";
        $i = 0;
        foreach ($gaps as $name => $missing) {
            if ($i++ >= $limit) {
                $out .= "    … และอีก ".(count($gaps) - $limit)."\n";
                break;
            }
            $out .= "    · $name — ขาดใน ".implode(', ', $missing)."\n";
        }
        return $out."\n";
    }

    // ───────────────────────────── guard ─────────────────────────────

    /**
     * ตรวจว่า path อยู่ใน allowed_paths หรือไม่ — คืน null เมื่อผ่าน
     *
     * @param string $path
     */
    private function guardPath(string $path): ?string
    {
        if (empty($this->allowedPaths)) {
            return "❌ api_contract ยังไม่ได้ config allowed_paths\n".
                "💡 เพิ่ม 'file_context' => ['allowed_paths' => ['/your/root']] ใน config.php";
        }

        $realPath = realpath($path) ?: $path;
        foreach ($this->allowedPaths as $allowed) {
            $realAllowed = realpath($allowed) ?: $allowed;
            if (str_starts_with($realPath, rtrim($realAllowed, '/').'/') || $realPath === $realAllowed) {
                return null;
            }
        }

        return "❌ path อยู่นอก allowed_paths: $path\n".
            "💡 เพิ่ม path นี้ใน config.php → file_context.allowed_paths";
    }
}
