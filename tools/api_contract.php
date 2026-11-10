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
            'repo_path' => ['type' => 'string', 'description' => 'absolute path ของ repo เช่น /mnt/Server/htdocs/now.js'],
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
                'name' => 'php_contract_check',
                'description' => 'ตรวจเอกสาร PHP (เช่น Kotchasan) — หา Class::method() ในเอกสารที่ไม่มีอยู่จริงในซอร์ส โดยไล่ inheritance และ trait ให้แล้ว (อ่านอย่างเดียว)',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'source_dir' => ['type' => 'string', 'description' => 'absolute path ของโฟลเดอร์ซอร์ส PHP คั่นด้วย comma ได้ เช่น .../Kotchasan,.../Gcms'],
                        'docs_dir' => ['type' => 'string', 'description' => 'absolute path ของโฟลเดอร์เอกสาร'],
                        'limit' => ['type' => 'integer', 'description' => 'จำนวนรายการสูงสุดที่แสดง (default 60)']
                    ],
                    'required' => ['source_dir', 'docs_dir']
                ]
            ],
            [
                'name' => 'api_surface_sync',
                'description' => 'สร้าง/อัปเดตความรู้ "หน้าตา API" หนึ่งรายการต่อคลาส จากซอร์สโดยตรง เก็บเป็น canonical + source-validated — รันซ้ำได้ ข้อมูลมาจากการอ่านซอร์สล้วน ไม่มีการแต่งเนื้อหา',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'repo_path' => ['type' => 'string', 'description' => 'absolute path ของ repo เช่น /mnt/Server/htdocs/now.js'],
                        'profile' => ['type' => 'string', 'enum' => ['nowjs'], 'description' => 'โปรไฟล์ stack (default nowjs)'],
                        'source_dir' => $shared['source_dir'],
                        'docs_dirs' => $shared['docs_dirs'],
                        'confirm' => ['type' => 'boolean', 'description' => 'ต้องเป็น true จึงจะเขียนจริง มิฉะนั้นเป็น dry run']
                    ],
                    'required' => ['repo_path']
                ]
            ],
            [
                'name' => 'docs_worklist',
                'description' => 'คิวงานเอกสารที่ต้องไปเขียนเอง — คลาสที่ยังไม่มีไฟล์เอกสาร, ซอร์สที่ยังไม่มี JSDoc, เมธอดที่ขาดคำอธิบายรายตัว และเอกสารที่เก่ากว่าซอร์ส (อ่านอย่างเดียว)',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'repo_path' => ['type' => 'string', 'description' => 'absolute path ของ repo'],
                        'profile' => ['type' => 'string', 'enum' => ['nowjs'], 'description' => 'โปรไฟล์ stack (default nowjs)'],
                        'limit' => ['type' => 'integer', 'description' => 'จำนวนรายการต่อหมวด (default 15)']
                    ],
                    'required' => ['repo_path']
                ]
            ],
            [
                'name' => 'docs_scaffold',
                'description' => 'สร้างไฟล์เอกสารของคลาสที่ยังไม่มี จากซอร์สโดยตรง — header JSDoc, signature, คำอธิบายต่อเมธอด, data attribute และ dependency รันซ้ำได้เมื่อโค้ดเปลี่ยน',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'repo_path' => ['type' => 'string', 'description' => 'absolute path ของ repo'],
                        'profile' => ['type' => 'string', 'enum' => ['nowjs'], 'description' => 'โปรไฟล์ stack (default nowjs)'],
                        'only' => ['type' => 'string', 'description' => 'ทำเฉพาะคลาสนี้ คั่นด้วย comma (optional)'],
                        'overwrite' => ['type' => 'boolean', 'description' => 'เขียนทับไฟล์ที่มีอยู่ด้วย (default false — สร้างเฉพาะที่ยังไม่มี)'],
                        'confirm' => ['type' => 'boolean', 'description' => 'ต้องเป็น true จึงจะเขียนไฟล์จริง']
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
            'php_contract_check' => $this->phpCheck($args),
            'api_surface_sync' => $this->apiSurfaceSync($args),
            'docs_scaffold' => $this->docsScaffold($args),
            'docs_worklist' => $this->docsWorklist($args),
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

    /**
     * ตรวจเอกสาร PHP ที่อ้างถึงเมธอดแบบ Class::method()
     * ต่างจาก api_contract_check ตรงที่เอกสาร PHP จัดตามหัวข้อ ไม่ใช่ไฟล์ต่อคลาส
     * จึงต้องเทียบจากการอ้างถึงในเนื้อหาแทนหัวข้อ
     *
     * @param array $args
     */
    private function phpCheck(array $args): string
    {
        $sourceDirs = array_filter(array_map('trim', explode(',', (string) $args['source_dir'])));
        foreach (array_merge($sourceDirs, [$args['docs_dir']]) as $path) {
            $guard = $this->guardPath($path);
            if ($guard !== null) {
                return $guard;
            }
        }

        $limit = max(1, (int) ($args['limit'] ?? 60));
        $classes = [];
        foreach ($sourceDirs as $dir) {
            foreach ($this->scanPhpClasses(rtrim($dir, '/')) as $name => $info) {
                if (isset($classes[$name])) {
                    $classes[$name]['methods'] = array_values(array_unique(array_merge($classes[$name]['methods'], $info['methods'])));
                    $classes[$name]['parents'] = array_values(array_unique(array_merge($classes[$name]['parents'], $info['parents'])));
                    continue;
                }
                $classes[$name] = $info;
            }
        }
        if (empty($classes)) {
            return '❌ ไม่พบคลาส PHP ใน '.$args['source_dir'];
        }

        $docs = $this->listDocs(rtrim($args['docs_dir'], '/'), 'md');
        if (empty($docs)) {
            return '❌ ไม่พบไฟล์ .md ใน '.$args['docs_dir'];
        }

        $ok = 0;
        $missing = [];
        $unknownClass = [];
        $unverifiable = [];
        $onSubclass = [];
        $elsewhere = [];

        foreach ($docs as $doc) {
            $text = (string) file_get_contents($doc);
            // จับ namespace นำหน้าด้วย เพื่อแยกคลาสของแอปออกจากคลาสเฟรมเวิร์ก
            if (!preg_match_all('/((?:\\\\?\w+\\\\)*)([A-Z]\w+)::(\w+)\s*\(/', $text, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
                continue;
            }
            foreach ($m as $hit) {
                $ns = $hit[1][0];
                $cls = $hit[2][0];
                $method = $hit[3][0];

                // มี namespace ที่ไม่ใช่ Kotchasan = คลาสของแอป ไม่ใช่ของเฟรมเวิร์ก
                $nsTrim = trim($ns, '\\');
                if ($nsTrim !== '' && !str_starts_with($nsTrim, 'Kotchasan')) {
                    continue;
                }

                // บรรทัดที่เอกสารบอกเองว่าไม่มี — เป็นตัวอย่างสอนว่าอย่าใช้ ไม่ใช่ความผิด
                if ($this->isCounterExample($text, $hit[0][1])) {
                    continue;
                }
                if (!isset($classes[$cls])) {
                    $unknownClass[$cls] = ($unknownClass[$cls] ?? 0) + 1;
                    continue;
                }
                [$methods, $resolved] = $this->resolveMethods($cls, $classes);
                if (in_array($method, $methods, true)) {
                    $ok++;
                    continue;
                }
                if (!$resolved) {
                    // มีบรรพบุรุษหรือ trait ที่หาไม่เจอ / มี __call — ยืนยันไม่ได้ ไม่กล่าวหา
                    $unverifiable["$cls::$method"] = ($unverifiable["$cls::$method"] ?? 0) + 1;
                    continue;
                }
                $child = $this->findOnSubclass($cls, $method, $classes);
                if ($child !== null) {
                    // เอกสารเรียกชื่อคลาสแม่ ทั้งที่เมธอดอยู่ที่คลาสลูก — แก้ชื่อ ไม่ใช่ลบ
                    $key = "$cls::$method|$child";
                    $onSubclass[$key] = ($onSubclass[$key] ?? 0) + 1;
                    continue;
                }
                $others = $this->findOnAnyClass($cls, $method, $classes);
                if (!empty($others)) {
                    // ชื่อเมธอดตรงกับคลาสอื่น — อาจเรียกชื่อคลาสผิด หรือบังเอิญชื่อซ้ำ
                    // ต้องดูความหมายด้วยตา จึงแยกกองไว้ ไม่รวมกับของที่ไม่มีจริง
                    $key = "$cls::$method|".implode(' · ', array_slice($others, 0, 3));
                    $elsewhere[$key] = ($elsewhere[$key] ?? 0) + 1;
                    continue;
                }
                $missing["$cls::$method"] = ($missing["$cls::$method"] ?? 0) + 1;
            }
        }

        arsort($missing);
        arsort($unknownClass);
        arsort($unverifiable);
        arsort($onSubclass);
        arsort($elsewhere);

        $out = "📐 PHP contract — เอกสาร ".count($docs)." ไฟล์ · ซอร์ส ".count($classes)." คลาส\n";
        $out .= "ไล่ inheritance และ trait แล้ว\n\n";
        $out .= "✅ อ้างถึงที่ตรงกับซอร์ส ".$ok." จุด\n";
        $out .= "❌ คลาสมีจริงแต่ไม่มีเมธอดนั้น ".count($missing)." แบบ / ".array_sum($missing)." จุด\n";
        $out .= "🔀 เมธอดอยู่ที่คลาสลูก เอกสารเรียกชื่อคลาสแม่ ".count($onSubclass)." แบบ / ".array_sum($onSubclass)." จุด\n";
        $out .= "🧭 ชื่อเมธอดตรงกับคลาสอื่น อาจเรียกชื่อคลาสผิด ".count($elsewhere)." แบบ / ".array_sum($elsewhere)." จุด\n";
        $out .= "❔ ยืนยันไม่ได้ (บรรพบุรุษหาไม่เจอ หรือคลาสมี __call) ".count($unverifiable)." แบบ\n";
        $out .= "➖ อ้างคลาสที่ไม่มีในซอร์สนี้ ".count($unknownClass)." แบบ (อาจเป็นคลาสระดับแอป)\n";

        if (!empty($missing)) {
            $out .= "\n  ▸ ไม่มีอยู่จริง — แก้หรือลบออกจากเอกสาร\n";
            foreach (array_slice($missing, 0, $limit, true) as $ref => $n) {
                $out .= "    $ref()  ×$n\n";
            }
            if (count($missing) > $limit) {
                $out .= '    … และอีก '.(count($missing) - $limit)."\n";
            }
        }

        if (!empty($onSubclass)) {
            $out .= "\n  ▸ แก้ชื่อคลาสในเอกสาร ไม่ต้องลบ\n";
            foreach (array_slice($onSubclass, 0, $limit, true) as $key => $n) {
                [$ref, $child] = explode('|', $key);
                $out .= "    $ref()  →  $child::".explode('::', $ref)[1]."()  ×$n\n";
            }
        }

        if (!empty($elsewhere)) {
            $out .= "\n  ▸ มีเมธอดชื่อนี้ที่คลาสอื่น — ตรวจความหมายก่อน อย่าเพิ่งลบ\n";
            foreach (array_slice($elsewhere, 0, $limit, true) as $key => $n) {
                [$ref, $where] = explode('|', $key);
                $out .= "    $ref()  ×$n\n        มีที่: $where\n";
            }
        }

        if (!empty($unverifiable)) {
            $out .= "\n  ▸ ยืนยันไม่ได้ ต้องดูด้วยตา\n";
            foreach (array_slice($unverifiable, 0, 15, true) as $ref => $n) {
                $out .= "    $ref()  ×$n\n";
            }
        }

        return $out;
    }

    /**
     * หาคลาสใดก็ได้ที่มีเมธอดชื่อนี้ ไม่จำกัดว่าต้องเป็นคลาสลูก
     *
     * @param string $exclude
     * @param string $method
     * @param array $classes
     *
     * @return array<int, string>
     */
    private function findOnAnyClass(string $exclude, string $method, array $classes): array
    {
        $found = [];
        foreach ($classes as $name => $info) {
            if ($name !== $exclude && in_array($method, $info['methods'], true)) {
                $found[] = $name;
            }
        }
        sort($found);

        return $found;
    }

    /**
     * หาคลาสลูกที่มีเมธอดนี้ — เอกสารมักเรียกชื่อคลาสฐานทั้งที่ของจริงอยู่ที่คลาสที่สืบทอด
     *
     * @param string $base
     * @param string $method
     * @param array $classes
     */
    private function findOnSubclass(string $base, string $method, array $classes): ?string
    {
        foreach ($classes as $name => $info) {
            if ($name === $base || !in_array($method, $info['methods'], true)) {
                continue;
            }
            [$ancestors] = $this->ancestorNames($name, $classes);
            if (in_array($base, $ancestors, true)) {
                return $name;
            }
        }

        return null;
    }

    /**
     * ชื่อบรรพบุรุษทั้งหมดของคลาส
     *
     * @param string $class
     * @param array $classes
     * @param array $seen
     *
     * @return array{0: array<int, string>}
     */
    private function ancestorNames(string $class, array $classes, array $seen = []): array
    {
        if (isset($seen[$class]) || !isset($classes[$class])) {
            return [[]];
        }
        $seen[$class] = true;
        $out = [];
        foreach ($classes[$class]['parents'] as $parent) {
            $out[] = $parent;
            [$up] = $this->ancestorNames($parent, $classes, $seen);
            $out = array_merge($out, $up);
        }

        return [array_values(array_unique($out))];
    }

    /**
     * บรรทัดนั้นเป็นตัวอย่าง "อย่าใช้" หรือไม่
     * เอกสารหลายที่ยกของที่ไม่มีขึ้นมาเพื่อเตือน การนับเป็นความผิดทำให้รายงานมีขยะ
     *
     * @param string $text
     * @param int $offset
     */
    private function isCounterExample(string $text, int $offset): bool
    {
        $head = strrpos(substr($text, 0, $offset), "\n");
        $start = $head === false ? 0 : $head + 1;
        $tail = strpos($text, "\n", $offset);
        $line = substr($text, $start, ($tail === false ? strlen($text) : $tail) - $start);

        // จงใจไม่ใส่คำว่า "ไม่มี" เดี่ยว ๆ — มันกว้างเกินไปจนกลบความผิดจริงที่บรรทัดข้าง ๆ
        // อธิบายว่าอะไรไม่มี ต้องเป็นสัญญาณที่ตั้งใจบอกว่า "อย่าใช้ตัวนี้" เท่านั้น
        foreach (["\u{274C}", 'ไม่รองรับ', 'อย่าใช้', 'ห้ามใช้', 'does not exist', 'no such method', 'deprecated'] as $marker) {
            if (mb_stripos($line, $marker) !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * อ่านคลาส/trait/interface ทั้งหมดในโฟลเดอร์ พร้อมเมธอดสาธารณะและสายสืบทอด
     *
     * @param string $dir
     *
     * @return array<string, array>
     */
    private function scanPhpClasses(string $dir): array
    {
        $classes = [];
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $src = (string) file_get_contents($file->getPathname());

            // ตัดเฉพาะช่วงของแต่ละคลาสด้วยตำแหน่งเริ่มของคลาสถัดไป
            preg_match_all(
            // ต้องอยู่ต้นบรรทัด มิฉะนั้นคำว่า class ในคอมเมนต์จะถูกจับ แล้วกลืนประกาศจริงถัดไป
                '/^[ \t]*(?:abstract\s+|final\s+)?(class|trait|interface)\s+(\w+)([^{]*)\{/m',
                $src, $decls, PREG_OFFSET_CAPTURE | PREG_SET_ORDER
            );
            foreach ($decls as $i => $d) {
                $name = $d[2][0];
                $start = $d[0][1] + strlen($d[0][0]);
                $end = isset($decls[$i + 1]) ? $decls[$i + 1][0][1] : strlen($src);
                $body = substr($src, $start, $end - $start);
                $header = $d[3][0];

                $methods = [];
                // ไม่ระบุ visibility ใน PHP = public
                if (preg_match_all('/(?:^|\s)(?:(public|protected|private)\s+)?(?:static\s+)?function\s+(\w+)\s*\(/', $body, $mm, PREG_SET_ORDER)) {
                    foreach ($mm as $one) {
                        if (($one[1] ?? '') === 'protected' || ($one[1] ?? '') === 'private') {
                            continue;
                        }
                        $methods[] = $one[2];
                    }
                }

                $parents = [];
                if (preg_match('/extends\s+([\w\\\\, ]+)/', $header, $ext)) {
                    foreach (explode(',', $ext[1]) as $one) {
                        $parents[] = $this->shortClassName($one);
                    }
                }
                if (preg_match('/implements\s+([\w\\\\, ]+)/', $header, $imp)) {
                    foreach (explode(',', $imp[1]) as $one) {
                        $parents[] = $this->shortClassName($one);
                    }
                }
                if (preg_match_all('/^\s*use\s+([\w\\\\, ]+);/m', $body, $uses)) {
                    foreach ($uses[1] as $group) {
                        foreach (explode(',', $group) as $one) {
                            $parents[] = $this->shortClassName($one);
                        }
                    }
                }

                if (isset($classes[$name])) {
                    // ชื่อสั้นซ้ำข้าม namespace — รวมกันเพื่อไม่ให้กล่าวหาเกินจริง
                    $classes[$name]['methods'] = array_values(array_unique(array_merge($classes[$name]['methods'], $methods)));
                    $classes[$name]['parents'] = array_values(array_unique(array_merge($classes[$name]['parents'], $parents)));
                    continue;
                }
                $classes[$name] = ['methods' => $methods, 'parents' => array_values(array_filter(array_unique($parents)))];
            }
        }

        return $classes;
    }

    /**
     * @param string $raw
     */
    private function shortClassName(string $raw): string
    {
        $raw = trim($raw);
        $parts = explode('\\', $raw);

        return trim((string) end($parts));
    }

    /**
     * รวมเมธอดของคลาสกับทุกอย่างที่สืบทอดมา
     * คืน [รายชื่อเมธอด, ยืนยันได้ครบหรือไม่]
     *
     * @param string $class
     * @param array $classes
     * @param array $seen
     *
     * @return array{0: array<int, string>, 1: bool}
     */
    private function resolveMethods(string $class, array $classes, array $seen = []): array
    {
        if (isset($seen[$class])) {
            return [[], true];
        }
        $seen[$class] = true;

        if (!isset($classes[$class])) {
            return [[], false];
        }

        $methods = $classes[$class]['methods'];
        $complete = !in_array('__call', $methods, true) && !in_array('__callStatic', $methods, true);

        foreach ($classes[$class]['parents'] as $parent) {
            [$inherited, $ok] = $this->resolveMethods($parent, $classes, $seen);
            $methods = array_merge($methods, $inherited);
            $complete = $complete && $ok;
        }

        return [array_values(array_unique($methods)), $complete];
    }

    /**
     * สร้างความรู้ "หน้าตา API" ต่อคลาส จากการอ่านซอร์สล้วน ๆ
     *
     * ทำไมต้อง generate ไม่ใช่ให้โมเดลสรุป:
     * ปัญหาทั้งหมดที่ KB นี้เจอมาเกิดจากข้อความที่ไม่มีใครตรวจกับซอร์ส
     * รายการที่ tool นี้สร้างจึงมีแต่ข้อเท็จจริงที่อ่านจากไฟล์ได้ และรันซ้ำได้ทุกเมื่อ
     *
     * @param array $args
     */
    private function apiSurfaceSync(array $args): string
    {
        $guard = $this->guardPath($args['repo_path']);
        if ($guard !== null) {
            return $guard;
        }

        $scan = $this->scan($args);
        if (is_string($scan)) {
            return $scan;
        }

        $confirm = !empty($args['confirm']);
        $repo = $scan['repo'];
        $written = 0;
        $preview = [];

        $del = $this->pdo->prepare('DELETE FROM knowledge WHERE source = ?');
        $ins = $this->pdo->prepare(
            'INSERT INTO knowledge (title, content, source, tags, scope_type, scope_name, area, kind, confidence, status, source_type, chunk_index, chunk_total)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, 1)'
        );

        foreach ($scan['sourceMethods'] as $class => $src) {
            $body = $src['body'];
            $isClass = (bool) preg_match('/^(?:export\s+)?class\s+'.preg_quote($class, '/').'\b/m', $body);
            $form = $isClass ? 'ES class' : 'object literal (singleton)';

            // เมธอดสาธารณะ — ตัดตัวที่ขึ้นต้นด้วย _ ซึ่งถือเป็นภายใน
            // ฟังก์ชัน global ของเบราว์เซอร์ที่ถูกเรียกในตัวเมธอด แล้ว regex จับติดมาด้วย
            $globals = [
                'setTimeout', 'clearTimeout', 'setInterval', 'clearInterval',
                'requestAnimationFrame', 'cancelAnimationFrame', 'queueMicrotask',
                'fetch', 'parseInt', 'parseFloat', 'isNaN', 'encodeURIComponent',
                'decodeURIComponent', 'structuredClone'
            ];
            $methods = array_values(array_filter(
                $src['methods'],
                static fn ($m) => !str_starts_with($m, '_')
                    && $m !== 'constructor'
                    && !in_array($m, $globals, true)
            ));

            $langs = [];
            foreach ($scan['docFilesByLang'] as $lang => $files) {
                if (isset($files[$class])) {
                    $langs[] = $lang;
                }
            }

            $lines = substr_count($body, "\n") + 1;
            $md = "# $class\n\n";
            $md .= "หน้าตา API ที่อ่านจากซอร์สโดยตรง — ".date('Y-m-d')."\n\n";
            $md .= "- ไฟล์: `".str_replace($repo.'/', '', $src['path'])."` ($lines บรรทัด)\n";
            $md .= "- รูปแบบ: $form\n";
            $md .= '- เอกสาร: '.(empty($langs) ? '**ยังไม่มี**' : implode(', ', $langs))."\n\n";
            $md .= '## เมธอดสาธารณะ ('.count($methods).")\n\n";
            $md .= empty($methods) ? "ไม่มี\n" : '`'.implode('()` · `', $methods)."()`\n";
            $md .= "\n> รายการนี้ generate จากซอร์ส ถ้าไม่ตรงกับไฟล์แปลว่ารายการเก่า ให้รัน api_surface_sync ใหม่\n";
            $md .= "> ชื่อที่ไม่อยู่ในรายการนี้ ไม่มีอยู่จริง ไม่ว่าเอกสารจะเขียนไว้อย่างไร\n";

            $source = $src['path'].'#api-surface';
            $preview[] = $class.' — '.count($methods).' เมธอด'.(empty($langs) ? ' · ไม่มีเอกสาร' : '');

            if ($confirm) {
                $del->execute([$source]);
                $ins->execute([
                    "$class — หน้าตา API",
                    $md,
                    $source,
                    'nowjs,api-surface,'.strtolower($class).',generated',
                    'framework',
                    'Now.js',
                    'component',
                    'canonical',
                    'source-validated',
                    'active',
                    // อ่านจากซอร์สโดยตรง ไม่ใช่ข้อความที่ generate ขึ้นมาลอย ๆ
                    // ค่า generated จะถูกจัดอันดับไว้ท้ายสุด ทั้งที่นี่คือหน้าตาของซอร์สเอง
                    'source_code'
                ]);
                $written++;
            }
        }

        $out = '📚 API surface — '.count($scan['sourceMethods'])." คลาส จาก $repo\n";
        $out .= $confirm ? "เขียนลง KB แล้ว $written รายการ (canonical · source-validated)\n\n" : "dry run — ยังไม่เขียน\n\n";
        $out .= implode("\n", array_slice($preview, 0, 12))."\n";
        if (count($preview) > 12) {
            $out .= '… และอีก '.(count($preview) - 12)."\n";
        }
        if (!$confirm) {
            $out .= "\n💡 ส่ง confirm=true เพื่อเขียนจริง";
        }

        return $out;
    }

    /**
     * ดึงข้อมูลที่บรรยายคลาสได้ ออกจากซอร์สโดยตรง
     *
     * ทุกอย่างที่คืนมาต้องอ่านได้จากไฟล์ ไม่มีการเดาหรือแต่งเพิ่ม
     * คำอธิบายมาจาก JSDoc ที่คนเขียนไว้ในซอร์สเอง จึงถือเป็นของจริง
     *
     * @param string $body
     * @param array $knownClasses ชื่อคลาสอื่นในรีโป ใช้หา dependency
     *
     * @return array
     */
    private function describeSource(string $body, array $knownClasses): array
    {
        // JSDoc ก้อนแรกของไฟล์ = คำอธิบายรวมของคลาส
        $summary = '';
        if (preg_match('/\A\s*\/\*\*(.*?)\*\//s', $body, $m)) {
            $lines = [];
            foreach (explode("\n", $m[1]) as $line) {
                $line = trim(preg_replace('/^\s*\*+[ \t]?/', '', $line));
                if ($line === '' || str_starts_with($line, '@')) {
                    continue;
                }
                $lines[] = $line;
            }
            $summary = implode(' ', $lines);
        }

        // เมธอดพร้อม signature และ JSDoc ที่อยู่เหนือมัน
        $methods = [];
        $pattern = '/(?:\/\*\*(?<doc>(?:(?!\*\/).)*)\*\/\s*)?^[ \t]{2,4}(?<static>static[ \t]+)?(?<async>async[ \t]+)?(?<name>[a-z][A-Za-z0-9_]*)[ \t]*\((?<args>[^)]*)\)[ \t]*\{/ms';
        if (preg_match_all($pattern, $body, $mm, PREG_SET_ORDER)) {
            foreach ($mm as $one) {
                $name = $one['name'];
                if (str_starts_with($name, '_') || in_array($name, ['for', 'if', 'while', 'switch', 'catch', 'constructor'], true)) {
                    continue;
                }
                $desc = '';
                if (!empty($one['doc'])) {
                    $parts = [];
                    foreach (explode("\n", $one['doc']) as $line) {
                        $line = trim(preg_replace('/^\s*\*+[ \t]?/', '', $line));
                        if ($line === '' || str_starts_with($line, '@')) {
                            continue;
                        }
                        $parts[] = $line;
                    }
                    $desc = implode(' ', $parts);
                }
                $args = trim(preg_replace('/\s+/', ' ', $one['args']));
                // ชื่อเดียวกันโผล่ได้หลายที่ เช่น local.get กับ session.get
                // ตัวที่มีคำอธิบายต้องชนะ มิฉะนั้นตัวท้ายสุดที่ไม่มี doc จะไปทับตัวที่มี
                if (isset($methods[$name]) && $methods[$name]['desc'] !== '' && $desc === '') {
                    continue;
                }
                $methods[$name] = [
                    'signature' => trim(($one['static'] ?? '').($one['async'] ?? '')).($one['static'] || $one['async'] ? ' ' : '').$name.'('.$args.')',
                    'desc' => $desc
                ];
            }
        }
        ksort($methods);

        // data attribute ที่คลาสนี้อ่าน
        $attrs = [];
        if (preg_match_all('/[\'"](data-[a-z0-9-]+)[\'"]/', $body, $am)) {
            $attrs = $am[1];
        }
        if (preg_match_all('/dataset\.([a-zA-Z0-9]+)/', $body, $dm)) {
            foreach ($dm[1] as $camel) {
                $attrs[] = 'data-'.strtolower(preg_replace('/([A-Z])/', '-$1', $camel));
            }
        }
        $attrs = array_values(array_unique($attrs));
        sort($attrs);

        // คลาสอื่นในรีโปที่ถูกอ้างถึง
        $deps = [];
        foreach ($knownClasses as $other) {
            if (preg_match('/(?<![A-Za-z0-9_$])'.preg_quote($other, '/').'\./', $body)) {
                $deps[] = $other;
            }
        }
        sort($deps);

        return ['summary' => $summary, 'methods' => $methods, 'attrs' => $attrs, 'deps' => $deps];
    }

    /** ข้อความที่ปรากฏเฉพาะในไฟล์ที่ tool นี้สร้าง ใช้แยกจากเอกสารที่คนเขียน */
    private const GENERATED_MARKER = 'docs_scaffold';

    /**
     * ประกอบเนื้อหาเอกสารหนึ่งไฟล์
     *
     * @param string $class
     * @param array $info
     * @param array $meta
     * @param string $lang
     */
    private function renderDocPage(string $class, array $info, array $meta, string $lang): string
    {
        $th = $lang === 'th';
        $md = "# $class\n\n";
        if ($info['summary'] !== '') {
            $md .= $info['summary']."\n\n";
        }
        $md .= '> '.($th
            ? "หน้านี้สร้างจากซอร์สโดยตรงเมื่อ ".date('Y-m-d')." คำอธิบายมาจาก JSDoc ในไฟล์\n> รันซ้ำได้ด้วย `docs_scaffold` เมื่อโค้ดเปลี่ยน อย่าแก้ด้วยมือถ้าตั้งใจให้ generate ต่อ"
            : "Generated from source on ".date('Y-m-d').". Descriptions come from JSDoc in the file.\n> Re-run `docs_scaffold` when the code changes; hand edits are lost on regeneration")."\n\n";

        $md .= '## '.($th ? 'ที่มา' : 'Source')."\n\n";
        $md .= '- '.($th ? 'ไฟล์' : 'File').": `{$meta['path']}` ({$meta['lines']} ".($th ? 'บรรทัด' : 'lines').")\n";
        $md .= '- '.($th ? 'รูปแบบ' : 'Form').": {$meta['form']}\n\n";

        $md .= '## '.($th ? 'เมธอดสาธารณะ' : 'Public methods').' ('.count($info['methods']).")\n\n";
        if (empty($info['methods'])) {
            $md .= ($th ? 'ไม่มี' : 'None')."\n\n";
        } else {
            foreach ($info['methods'] as $name => $one) {
                $md .= "### `{$one['signature']}`\n\n";
                $md .= ($one['desc'] !== '' ? $one['desc'] : '_'.($th ? 'ยังไม่มีคำอธิบายในซอร์ส' : 'No description in source').'_')."\n\n";
            }
        }

        if (!empty($info['attrs'])) {
            $md .= '## '.($th ? 'Data attribute ที่ใช้' : 'Data attributes used')."\n\n";
            $md .= '`'.implode('` · `', $info['attrs'])."`\n\n";
        }

        if (!empty($info['deps'])) {
            $md .= '## '.($th ? 'พึ่งพาคลาสอื่น' : 'Depends on')."\n\n";
            $md .= '`'.implode('` · `', $info['deps'])."`\n\n";
        }

        return $md;
    }

    /**
     * สร้างไฟล์เอกสารของคลาสที่ยังไม่มี
     *
     * @param array $args
     */
    private function docsScaffold(array $args): string
    {
        $guard = $this->guardPath($args['repo_path']);
        if ($guard !== null) {
            return $guard;
        }

        $scan = $this->scan($args);
        if (is_string($scan)) {
            return $scan;
        }

        $confirm = !empty($args['confirm']);
        $overwrite = !empty($args['overwrite']);
        $only = [];
        if (!empty($args['only'])) {
            $only = array_filter(array_map('trim', explode(',', (string) $args['only'])));
        }

        $known = array_keys($scan['sourceMethods']);
        $langs = array_keys($scan['docFilesByLang']);
        $written = [];
        $skipped = 0;
        $coverage = [];
        $handWritten = [];

        foreach ($scan['sourceMethods'] as $class => $src) {
            if (!empty($only) && !in_array($class, $only, true)) {
                continue;
            }
            $missing = [];
            foreach ($langs as $lang) {
                $existing = $scan['docFilesByLang'][$lang][$class] ?? null;
                if ($existing === null) {
                    $missing[] = $lang;
                    continue;
                }
                if (!$overwrite) {
                    continue;
                }
                // overwrite ทับได้เฉพาะไฟล์ที่ tool นี้สร้างเอง
                // เอกสารที่คนเขียนต้องไม่ถูกกลืนหายเพราะสั่งผิดครั้งเดียว
                if (str_contains((string) file_get_contents($existing), self::GENERATED_MARKER)) {
                    $missing[] = $lang;
                } else {
                    $handWritten[] = $lang.'/'.$class.'.md';
                }
            }
            if (empty($missing)) {
                $skipped++;
                continue;
            }

            $body = $src['body'];
            $isClass = (bool) preg_match('/^(?:export\s+)?class\s+'.preg_quote($class, '/').'\b/m', $body);
            $info = $this->describeSource($body, array_diff($known, [$class]));
            $meta = [
                'path' => str_replace($scan['repo'].'/', '', $src['path']),
                'lines' => substr_count($body, "\n") + 1,
                'form' => $isClass ? 'ES class' : 'object literal (singleton)'
            ];

            foreach ($missing as $lang) {
                $target = $scan['repo'].'/docs/'.$lang.'/'.$class.'.md';
                if ($confirm) {
                    file_put_contents($target, $this->renderDocPage($class, $info, $meta, $lang));
                }
                $written[] = $lang.'/'.$class.'.md';
            }

            // คุณภาพของหน้าขึ้นกับ JSDoc ในซอร์ส บอกไว้ว่าตรงไหนยังว่าง
            $total = count($info['methods']);
            $described = 0;
            foreach ($info['methods'] as $one) {
                if ($one['desc'] !== '') {
                    $described++;
                }
            }
            if ($total > 0 && $described < $total) {
                $coverage[$class] = "$described/$total";
            }
        }

        $out = '📝 docs scaffold — '.($confirm ? 'เขียนไฟล์แล้ว' : 'dry run — ยังไม่เขียน')."\n";
        $out .= 'สร้าง '.count($written).' ไฟล์ · ข้ามที่มีอยู่แล้ว '.$skipped." คลาส\n";
        if (!empty($handWritten)) {
            $out .= '🛡️ ไม่แตะเอกสารที่คนเขียน '.count($handWritten)." ไฟล์ แม้สั่ง overwrite\n";
        }
        $out .= "\n";
        $out .= implode("\n", array_slice($written, 0, 20));
        if (count($written) > 20) {
            $out .= "\n… และอีก ".(count($written) - 20);
        }
        if (!empty($coverage)) {
            uasort($coverage, static function ($a, $b) {
                [$da, $ta] = array_map('intval', explode('/', $a));
                [$db, $tb] = array_map('intval', explode('/', $b));

                return ($da / max($ta, 1)) <=> ($db / max($tb, 1));
            });
            $out .= "\n\n⚠️ ซอร์สยังไม่มี JSDoc ครบ หน้าที่สร้างจึงมีแต่ signature\n";
            $out .= "   เขียน JSDoc ในซอร์สแล้วรัน docs_scaffold ซ้ำ เอกสารจะดีขึ้นเอง\n";
            foreach (array_slice($coverage, 0, 12, true) as $class => $ratio) {
                $out .= "   $class  $ratio\n";
            }
            if (count($coverage) > 12) {
                $out .= '   … และอีก '.(count($coverage) - 12)."\n";
            }
        }

        if (!$confirm) {
            $out .= "\n💡 ส่ง confirm=true เพื่อเขียนจริง · overwrite=true เพื่อสร้างใหม่ทับของเดิม";
        }

        return $out;
    }

    /**
     * คิวงานเอกสารที่คนหรือ AI ต้องไปเขียน
     *
     * ตัวแสกนเขียนเอกสารแทนคนไม่ได้ — มันอ่านได้แค่สิ่งที่มีอยู่ในไฟล์
     * และผลิตได้ภาษาเดียวเท่าที่ซอร์สเขียนไว้ หน้าที่ที่มันทำได้ดีกว่าคือ
     * ชี้ให้ชัดว่าตรงไหนยังขาด แล้วให้คนหรือ AI ไปเขียนของจริง
     *
     * @param array $args
     */
    private function docsWorklist(array $args): string
    {
        $guard = $this->guardPath($args['repo_path']);
        if ($guard !== null) {
            return $guard;
        }

        $scan = $this->scan($args);
        if (is_string($scan)) {
            return $scan;
        }

        $limit = max(1, (int) ($args['limit'] ?? 15));
        $known = array_keys($scan['sourceMethods']);
        $langs = array_keys($scan['docFilesByLang']);

        $noDocs = [];
        $noJsdoc = [];
        $partial = [];
        $stale = [];
        $totalMethods = 0;
        $totalMissing = 0;

        foreach ($scan['sourceMethods'] as $class => $src) {
            $info = $this->describeSource($src['body'], array_diff($known, [$class]));
            $methods = $info['methods'];
            $count = count($methods);
            $undocumented = [];
            foreach ($methods as $name => $one) {
                if ($one['desc'] === '') {
                    $undocumented[] = $name;
                }
            }
            $totalMethods += $count;
            $totalMissing += count($undocumented);

            $missingLangs = [];
            foreach ($langs as $lang) {
                if (!isset($scan['docFilesByLang'][$lang][$class])) {
                    $missingLangs[] = $lang;
                }
            }
            if (!empty($missingLangs)) {
                $noDocs[$class] = $missingLangs;
            } else {
                // เอกสารเก่ากว่าซอร์ส = โค้ดเปลี่ยนหลังเขียนเอกสารครั้งล่าสุด
                $srcTime = (int) filemtime($src['path']);
                foreach ($langs as $lang) {
                    $docPath = $scan['docFilesByLang'][$lang][$class];
                    if ((int) filemtime($docPath) < $srcTime) {
                        $stale[$class][] = $lang;
                    }
                }
            }

            if ($count > 0 && count($undocumented) === $count) {
                $noJsdoc[$class] = ['path' => $src['path'], 'count' => $count];
            } elseif (!empty($undocumented)) {
                $partial[$class] = ['path' => $src['path'], 'names' => $undocumented, 'count' => $count];
            }
        }

        uasort($noJsdoc, static fn ($a, $b) => $a['count'] <=> $b['count']);
        uasort($partial, static fn ($a, $b) => count($a['names']) <=> count($b['names']));

        $pct = $totalMethods > 0 ? round(100 * ($totalMethods - $totalMissing) / $totalMethods) : 100;
        $out = "🗂️ คิวงานเอกสาร — {$scan['repo']}\n";
        $out .= 'เมธอดสาธารณะ '.$totalMethods.' · มีคำอธิบายในซอร์ส '.($totalMethods - $totalMissing)." ($pct%)\n\n";

        if (!empty($noDocs)) {
            $out .= '① ยังไม่มีไฟล์เอกสาร — '.count($noDocs)." คลาส\n";
            foreach (array_slice($noDocs, 0, $limit, true) as $class => $ls) {
                $out .= "   $class  ขาด: ".implode(', ', $ls)."\n";
            }
            $out .= "\n";
        }

        if (!empty($noJsdoc)) {
            $out .= '② ซอร์สไม่มี JSDoc เลย เขียนเพิ่มแล้วเอกสารจะดีขึ้นเอง — '.count($noJsdoc)." คลาส\n";
            $out .= "   เริ่มจากตัวเล็กก่อน จะได้เห็นผลเร็ว\n";
            foreach (array_slice($noJsdoc, 0, $limit, true) as $class => $one) {
                $out .= '   '.str_replace($scan['repo'].'/', '', $one['path']).'  '.$one['count']." เมธอด\n";
            }
            if (count($noJsdoc) > $limit) {
                $out .= '   … และอีก '.(count($noJsdoc) - $limit)."\n";
            }
            $out .= "\n";
        }

        if (!empty($partial)) {
            $out .= '③ มี JSDoc บางส่วน — '.count($partial)." คลาส\n";
            foreach (array_slice($partial, 0, $limit, true) as $class => $one) {
                $names = array_slice($one['names'], 0, 6);
                $more = count($one['names']) - count($names);
                $out .= '   '.str_replace($scan['repo'].'/', '', $one['path']).'  ขาด '.count($one['names']).'/'.$one['count'].": ".implode(', ', $names).($more > 0 ? " +$more" : '')."\n";
            }
            if (count($partial) > $limit) {
                $out .= '   … และอีก '.(count($partial) - $limit)."\n";
            }
            $out .= "\n";
        }

        if (!empty($stale)) {
            $out .= '④ เอกสารเก่ากว่าซอร์ส ควรทบทวน — '.count($stale)." คลาส\n";
            foreach (array_slice($stale, 0, $limit, true) as $class => $ls) {
                $out .= "   $class  (".implode(', ', $ls).")\n";
            }
            if (count($stale) > $limit) {
                $out .= '   … และอีก '.(count($stale) - $limit)."\n";
            }
            $out .= "\n";
        }

        $out .= "💡 เขียน JSDoc ลงซอร์สเป็นภาษาอังกฤษ แล้วรัน docs_scaffold ซ้ำ\n";
        $out .= "   ซอร์สเป็นที่เดียวที่ต้องแก้ เอกสารตามมาเอง";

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
