<?php
/**
 * Evolution & Diff Tools
 *
 * auto_promote        — promote snippet/knowledge ที่ใช้บ่อย → pattern อัตโนมัติ
 * evolution_report    — รายงาน candidates ที่ควร promote
 * code_diff           — สร้าง unified diff ระหว่าง original และ new code
 * code_diff_apply     — return โค้ดใหม่แบบ diff-annotated (+ / - lines)
 */
declare (strict_types = 1);

class EvolutionTools
{
    /** usage_count threshold ก่อน promote อัตโนมัติ */
    private const AUTO_PROMOTE_THRESHOLD = 5;

    public function __construct(private PDO $pdo)
    {}

    public function getToolDefinitions(): array
    {
        return [
            [
                'name' => 'auto_promote',
                'description' =>
                'ค้นหา snippet / knowledge ที่มี usage_count >= threshold แล้ว promote เป็น pattern อัตโนมัติ. '.
                'ช่วยให้ knowledge base วิวัฒนาการเองโดยไม่ต้อง manual',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'source' => ['type' => 'string', 'description' => 'snippet, knowledge, หรือ both (default both)'],
                        'threshold' => ['type' => 'integer', 'description' => "usage_count ขั้นต่ำ (default ".self::AUTO_PROMOTE_THRESHOLD.")"],
                        'dry_run' => ['type' => 'boolean', 'description' => 'true = แสดงรายการที่จะ promote แต่ไม่ทำจริง (default false)'],
                        'language' => ['type' => 'string', 'description' => 'กรอง language (optional)'],
                        'max_promote' => ['type' => 'integer', 'description' => 'จำนวนสูงสุดที่ promote ต่อครั้ง (default 10)']
                    ]
                ]
            ],
            [
                'name' => 'evolution_report',
                'description' =>
                'รายงาน candidates ที่ควร promote (usage สูง), patterns ที่ deprecated, '.
                'knowledge ที่ยังเป็น draft นานเกิน และ snippets ที่ไม่เคยใช้เลย',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'threshold' => ['type' => 'integer', 'description' => "usage_count threshold (default ".self::AUTO_PROMOTE_THRESHOLD.")"],
                        'stale_days' => ['type' => 'integer', 'description' => 'นิยาม "นาน" สำหรับ draft = กี่วัน (default 30)']
                    ]
                ]
            ],
            [
                'name' => 'code_diff',
                'description' =>
                'สร้าง unified diff ระหว่าง original_code และ new_code. '.
                'ใช้ก่อน commit เพื่อดูว่า AI เปลี่ยนอะไรบ้าง — ไม่ overwrite ทั้งไฟล์',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'original_code' => ['type' => 'string', 'description' => 'โค้ดเดิม (before)'],
                        'new_code' => ['type' => 'string', 'description' => 'โค้ดใหม่ (after)'],
                        'filename' => ['type' => 'string', 'description' => 'ชื่อไฟล์ (optional, สำหรับ label ใน diff)'],
                        'context_lines' => ['type' => 'integer', 'description' => 'จำนวน context lines รอบ hunk (default 3)']
                    ],
                    'required' => ['original_code', 'new_code']
                ]
            ],
            [
                'name' => 'code_diff_apply',
                'description' =>
                'รับ diff (unified format) แล้ว apply กับ original_code — return โค้ดที่ merge แล้ว. '.
                'ใช้แทนการ rewrite ทั้งไฟล์',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'original_code' => ['type' => 'string', 'description' => 'โค้ดเดิม (before)'],
                        'diff' => ['type' => 'string', 'description' => 'unified diff ที่ได้จาก code_diff']
                    ],
                    'required' => ['original_code', 'diff']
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
            'auto_promote' => $this->autoPromote($args),
            'evolution_report' => $this->evolutionReport($args),
            'code_diff' => $this->codeDiff($args),
            'code_diff_apply' => $this->codeDiffApply($args),
            default => throw new InvalidArgumentException("Unknown evolution tool: $name"),
        };
    }

    // ─── auto_promote ─────────────────────────────────────────────

    /**
     * @param array $args
     * @return mixed
     */
    private function autoPromote(array $args): string
    {
        $source = strtolower(trim($args['source'] ?? 'both'));
        $threshold = max(1, (int) ($args['threshold'] ?? self::AUTO_PROMOTE_THRESHOLD));
        $dryRun = (bool) ($args['dry_run'] ?? false);
        $language = trim($args['language'] ?? '');
        // MariaDB does not accept a bound parameter for LIMIT when native
        // PDO prepares are enabled. Keep the value strictly numeric and
        // bounded before embedding it in the SQL statement.
        $maxProm = max(1, min((int) ($args['max_promote'] ?? 10), 50));

        $candidates = [];

        // ── Snippets ──────────────────────────────────────────────
        if (in_array($source, ['snippet', 'both'], true)) {
            $langCond = $language !== '' ? 'AND language = ?' : '';
            $langBind = $language !== '' ? [$threshold, $language] : [$threshold];

            $stmt = $this->pdo->prepare(
                "SELECT id, name AS title, language, tags, usage_count, content
                 FROM snippets
                 WHERE usage_count >= ? $langCond
                 ORDER BY usage_count DESC
                 LIMIT $maxProm"
            );
            $stmt->execute($langBind);
            foreach ($stmt->fetchAll() as $r) {
                // ข้ามถ้ามี pattern ชื่อนี้อยู่แล้ว
                $pName = 'snippet_'.preg_replace('/[^a-z0-9_]/', '_', strtolower($r['title']));
                $candidates[] = [
                    'source_type' => 'snippet',
                    'source_id' => (int) $r['id'],
                    'pattern_name' => $pName,
                    'title' => $r['title'],
                    'language' => $r['language'] ?? 'unknown',
                    'usage_count' => (int) $r['usage_count'],
                    'content' => $r['content'],
                    'tags' => $r['tags'] ?? ''
                ];
            }
        }

        // ── Knowledge ─────────────────────────────────────────────
        if (in_array($source, ['knowledge', 'both'], true)) {
            $langCond = $language !== '' ? "AND area = ?" : '';
            $langBind = $language !== '' ? [$threshold, $language] : [$threshold];

            $stmt = $this->pdo->prepare(
                "SELECT id, title, area AS language, tags, usage_count, content,
                        kind, confidence
                 FROM knowledge
                 WHERE usage_count >= ? AND status = 'active'
                 AND kind NOT IN ('pattern') $langCond
                 ORDER BY usage_count DESC
                 LIMIT $maxProm"
            );
            $stmt->execute($langBind);
            foreach ($stmt->fetchAll() as $r) {
                $pName = 'kb_'.preg_replace('/[^a-z0-9_]/', '_', strtolower(mb_substr($r['title'], 0, 40)));
                $candidates[] = [
                    'source_type' => 'knowledge',
                    'source_id' => (int) $r['id'],
                    'pattern_name' => $pName,
                    'title' => $r['title'],
                    'language' => $r['language'] ?? '',
                    'usage_count' => (int) $r['usage_count'],
                    'content' => $r['content'],
                    'tags' => $r['tags'] ?? '',
                    'confidence' => $r['confidence'] ?? 'draft'
                ];
            }
        }

        if (empty($candidates)) {
            return "📊 ไม่พบ candidates ที่ usage_count >= $threshold\n".
                "💡 ลด threshold หรือใช้งาน tools ให้มากขึ้นก่อน";
        }

        if ($dryRun) {
            $out = "🔍 Dry Run — Auto Promote candidates (threshold=$threshold):\n\n";
            foreach ($candidates as $i => $c) {
                $out .= sprintf(
                    "  %d. [%s:%d] %s → pattern:'%s' | used=%dx\n",
                    $i + 1, $c['source_type'], $c['source_id'],
                    mb_substr($c['title'], 0, 40),
                    $c['pattern_name'], $c['usage_count']
                );
            }
            $out .= "\n💡 เรียกอีกครั้งโดยไม่ใส่ dry_run=true เพื่อ promote จริง\n";
            return $out;
        }

        // ── ทำ promote จริง ───────────────────────────────────────
        $promoted = 0;
        $skipped = 0;
        $log = [];

        foreach ($candidates as $c) {
            // ตรวจว่ามี pattern ชื่อนี้อยู่แล้วหรือไม่
            $existStmt = $this->pdo->prepare('SELECT id FROM patterns WHERE name = ?');
            $existStmt->execute([$c['pattern_name']]);
            if ($existStmt->fetch()) {
                $skipped++;
                $log[] = "⏭️  skip '{$c['pattern_name']}' (มีอยู่แล้ว)";
                continue;
            }

            $confidence = $c['source_type'] === 'knowledge'
                ? ($c['confidence'] ?? 'draft')
                : 'draft';

            $insertStmt = $this->pdo->prepare(
                'INSERT INTO patterns
                 (name, title, language, example_output, tags, confidence,
                  promoted_from_snippet_id, promoted_from_knowledge_id)
                 VALUES (?,?,?,?,?,?,?,?)'
            );
            $insertStmt->execute([
                $c['pattern_name'],
                $c['title'],
                $c['language'] ?: null,
                mb_substr($c['content'], 0, 65000),
                $c['tags'] ?: null,
                $confidence,
                $c['source_type'] === 'snippet' ? $c['source_id'] : null,
                $c['source_type'] === 'knowledge' ? $c['source_id'] : null
            ]);

            $promoted++;
            $log[] = "✅ promoted '{$c['pattern_name']}' (from {$c['source_type']}:{$c['source_id']}, used={$c['usage_count']}x)";
        }

        $out = "🚀 Auto Promote — threshold=$threshold\n\n";
        $out .= "Promoted : $promoted\n";
        $out .= "Skipped  : $skipped\n\n";
        foreach ($log as $l) {
            $out .= "  $l\n";
        }
        $out .= "\n💡 อัปเดต confidence ด้วย pattern_save name=<name> confidence=source-validated\n";
        return $out;
    }

    // ─── evolution_report ─────────────────────────────────────────

    /**
     * @param array $args
     */
    private function evolutionReport(array $args): string
    {
        $threshold = max(1, (int) ($args['threshold'] ?? self::AUTO_PROMOTE_THRESHOLD));
        $staleDays = max(1, (int) ($args['stale_days'] ?? 30));

        $out = "📈 Evolution Report\n";
        $out .= str_repeat('─', 50)."\n\n";

        // ── 1. Promote candidates (snippets) ──────────────────────
        $stmt = $this->pdo->prepare(
            "SELECT id, name, language, usage_count, last_used_at
             FROM snippets WHERE usage_count >= ?
             ORDER BY usage_count DESC LIMIT 10"
        );
        $stmt->execute([$threshold]);
        $rows = $stmt->fetchAll();
        $out .= "🔺 Snippet Promote Candidates (usage >= $threshold):\n";
        if (empty($rows)) {
            $out .= "  ไม่มี\n";
        } else {
            foreach ($rows as $r) {
                $out .= sprintf("  [%d] %-30s used=%dx | last=%s\n",
                    $r['id'], mb_substr($r['name'], 0, 30),
                    $r['usage_count'], $r['last_used_at'] ?? 'never');
            }
        }

        // ── 2. Promote candidates (knowledge) ────────────────────
        $stmt = $this->pdo->prepare(
            "SELECT id, title, kind, confidence, usage_count, last_used_at
             FROM knowledge WHERE usage_count >= ? AND status = 'active'
             ORDER BY usage_count DESC LIMIT 10"
        );
        $stmt->execute([$threshold]);
        $rows = $stmt->fetchAll();
        $out .= "\n🔺 Knowledge Promote Candidates (usage >= $threshold):\n";
        if (empty($rows)) {
            $out .= "  ไม่มี\n";
        } else {
            foreach ($rows as $r) {
                $out .= sprintf("  [%d] %-30s [%s|%s] used=%dx\n",
                    $r['id'], mb_substr($r['title'], 0, 30),
                    $r['kind'], $r['confidence'], $r['usage_count']);
            }
        }

        // ── 3. Stale drafts ───────────────────────────────────────
        $stmt = $this->pdo->prepare(
            "SELECT id, title, confidence, updated_at
             FROM knowledge
             WHERE confidence = 'draft' AND status = 'active'
             AND updated_at < DATE_SUB(NOW(), INTERVAL ? DAY)
             ORDER BY updated_at ASC LIMIT 10"
        );
        $stmt->execute([$staleDays]);
        $rows = $stmt->fetchAll();
        $out .= "\n🕰️  Stale Drafts (draft > {$staleDays} days):\n";
        if (empty($rows)) {
            $out .= "  ไม่มี\n";
        } else {
            foreach ($rows as $r) {
                $out .= sprintf("  [%d] %-30s | updated=%s\n",
                    $r['id'], mb_substr($r['title'], 0, 30), $r['updated_at']);
            }
        }

        // ── 4. Unused snippets ────────────────────────────────────
        $stmt = $this->pdo->query(
            "SELECT id, name, created_at FROM snippets
             WHERE usage_count = 0
             ORDER BY created_at ASC LIMIT 10"
        );
        $rows = $stmt->fetchAll();
        $out .= "\n💤 Unused Snippets (usage=0):\n";
        if (empty($rows)) {
            $out .= "  ไม่มี\n";
        } else {
            foreach ($rows as $r) {
                $out .= sprintf("  [%d] %-30s | created=%s\n",
                    $r['id'], mb_substr($r['name'], 0, 30), $r['created_at']);
            }
        }

        // ── 5. Top patterns ───────────────────────────────────────
        $stmt = $this->pdo->query(
            "SELECT name, usage_count, confidence FROM patterns
             WHERE status = 'active'
             ORDER BY usage_count DESC LIMIT 5"
        );
        $rows = $stmt->fetchAll();
        $out .= "\n🏆 Top Patterns:\n";
        if (empty($rows)) {
            $out .= "  ยังไม่มี patterns\n";
        } else {
            foreach ($rows as $r) {
                $out .= sprintf("  %-30s used=%dx | %s\n",
                    $r['name'], $r['usage_count'], $r['confidence']);
            }
        }

        $out .= "\n💡 เรียก auto_promote เพื่อ promote candidates อัตโนมัติ\n";
        return $out;
    }

    // ─── code_diff ────────────────────────────────────────────────

    /**
     * @param array $args
     */
    private function codeDiff(array $args): string
    {
        $original = $args['original_code'] ?? '';
        $newCode = $args['new_code'] ?? '';
        $filename = trim($args['filename'] ?? 'file');
        $contextLines = max(0, min((int) ($args['context_lines'] ?? 3), 10));

        if ($original === '' && $newCode === '') {
            return '❌ กรุณาระบุ original_code และ new_code';
        }

        $origLines = explode("\n", $original);
        $newLines = explode("\n", $newCode);

        $diff = $this->computeDiff($origLines, $newLines, $contextLines);

        if ($diff === '') {
            return "✅ ไม่มีความแตกต่าง — โค้ดเหมือนกันทุกประการ";
        }

        $addCount = substr_count($diff, "\n+");
        $delCount = substr_count($diff, "\n-");

        $out = "📊 Code Diff: $filename\n";
        $out .= str_repeat('─', 60)."\n";
        $out .= "+{$addCount} lines added | -{$delCount} lines removed\n";
        $out .= str_repeat('─', 60)."\n";
        $out .= "--- a/$filename\n";
        $out .= "+++ b/$filename\n";
        $out .= $diff;
        $out .= str_repeat('─', 60)."\n";
        $out .= "💡 ใช้ code_diff_apply original_code=... diff=... เพื่อ apply\n";
        $out .= "💡 ใช้ code_validate เพื่อตรวจ new_code ก่อน commit\n";

        return $out;
    }

    // ─── code_diff_apply ─────────────────────────────────────────

    /**
     * @param array $args
     * @return mixed
     */
    private function codeDiffApply(array $args): string
    {
        $original = $args['original_code'] ?? '';
        $diff = trim($args['diff'] ?? '');

        if ($original === '' || $diff === '') {
            return '❌ กรุณาระบุ original_code และ diff';
        }

        $lines = explode("\n", $original);
        $result = $this->applyUnifiedDiff($lines, $diff);

        if ($result === null) {
            return "❌ ไม่สามารถ apply diff ได้ — diff อาจไม่ตรงกับ original_code\n".
                "💡 ตรวจว่า diff มาจาก code_diff ที่ใช้ original_code เดียวกัน";
        }

        $applied = implode("\n", $result);

        $out = "✅ Diff Applied สำเร็จ\n";
        $out .= str_repeat('─', 60)."\n";
        $out .= $applied;
        $out .= "\n".str_repeat('─', 60)."\n";
        $out .= "💡 ใช้ code_validate เพื่อตรวจโค้ดก่อน save\n";

        return $out;
    }

    // ─── Diff helpers ─────────────────────────────────────────────

    /**
     * Simple LCS-based unified diff
     */
    private function computeDiff(array $orig, array $new, int $ctx): string
    {
        $lcs = $this->lcs($orig, $new);
        $hunks = $this->buildHunks($orig, $new, $lcs, $ctx);

        $out = '';
        foreach ($hunks as $hunk) {
            $origStart = $hunk['orig_start'] + 1;
            $origCount = $hunk['orig_count'];
            $newStart = $hunk['new_start'] + 1;
            $newCount = $hunk['new_count'];
            $out .= "@@ -{$origStart},{$origCount} +{$newStart},{$newCount} @@\n";
            foreach ($hunk['lines'] as $line) {
                $out .= $line."\n";
            }
        }
        return $out;
    }

    /**
     * @param array $a
     * @param array $b
     */
    private function lcs(array $a, array $b): array
    {
        $m = count($a);
        $n = count($b);
        $dp = array_fill(0, $m + 1, array_fill(0, $n + 1, 0));

        for ($i = 1; $i <= $m; $i++) {
            for ($j = 1; $j <= $n; $j++) {
                if ($a[$i - 1] === $b[$j - 1]) {
                    $dp[$i][$j] = $dp[$i - 1][$j - 1] + 1;
                } else {
                    $dp[$i][$j] = max($dp[$i - 1][$j], $dp[$i][$j - 1]);
                }
            }
        }

        // backtrack
        $lcs = [];
        $i = $m;
        $j = $n;
        while ($i > 0 && $j > 0) {
            if ($a[$i - 1] === $b[$j - 1]) {
                $lcs[] = [$i - 1, $j - 1];
                $i--;
                $j--;
            } elseif ($dp[$i - 1][$j] > $dp[$i][$j - 1]) {
                $i--;
            } else {
                $j--;
            }
        }
        return array_reverse($lcs);
    }

    /**
     * @param array $orig
     * @param array $new
     * @param array $lcs
     * @param int $ctx
     * @return mixed
     */
    private function buildHunks(array $orig, array $new, array $lcs, int $ctx): array
    {
        // Build edit script
        $edits = [];
        $oi = 0;
        $ni = 0;
        foreach ($lcs as [$lo, $ln]) {
            while ($oi < $lo) {
                $edits[] = ['type' => '-', 'orig' => $oi, 'new' => null, 'text' => $orig[$oi]];
                $oi++;
            }
            while ($ni < $ln) {
                $edits[] = ['type' => '+', 'orig' => null, 'new' => $ni, 'text' => $new[$ni]];
                $ni++;
            }
            $edits[] = ['type' => ' ', 'orig' => $oi, 'new' => $ni, 'text' => $orig[$oi]];
            $oi++;
            $ni++;
        }
        while ($oi < count($orig)) {
            $edits[] = ['type' => '-', 'orig' => $oi, 'new' => null, 'text' => $orig[$oi]];
            $oi++;
        }
        while ($ni < count($new)) {
            $edits[] = ['type' => '+', 'orig' => null, 'new' => $ni, 'text' => $new[$ni]];
            $ni++;
        }

        // Group into hunks with context
        $hunks = [];
        $hunkEdits = [];
        $inHunk = false;
        $lastChanged = -999;

        foreach ($edits as $idx => $edit) {
            $isChange = $edit['type'] !== ' ';
            if ($isChange) {
                if (!$inHunk || ($idx - $lastChanged) > $ctx * 2) {
                    if (!empty($hunkEdits)) {
                        $hunks[] = $hunkEdits;
                    }
                    $hunkEdits = [];
                    $inHunk = true;
                    // add leading context
                    for ($c = max(0, $idx - $ctx); $c < $idx; $c++) {
                        $hunkEdits[] = $edits[$c];
                    }
                }
                $lastChanged = $idx;
            }

            if ($inHunk) {
                $hunkEdits[] = $edit;
                if (!$isChange && ($idx - $lastChanged) >= $ctx) {
                    $hunks[] = $hunkEdits;
                    $hunkEdits = [];
                    $inHunk = false;
                }
            }
        }
        if (!empty($hunkEdits)) {
            $hunks[] = $hunkEdits;
        }

        // Format hunks
        $result = [];
        foreach ($hunks as $hEdits) {
            $origLines = array_values(array_filter($hEdits, fn($e) => $e['type'] !== '+'));
            $newLines = array_values(array_filter($hEdits, fn($e) => $e['type'] !== '-'));

            $origStart = PHP_INT_MAX;
            $newStart = PHP_INT_MAX;
            foreach ($hEdits as $e) {
                if ($e['orig'] !== null) {
                    $origStart = min($origStart, $e['orig']);
                }
                if ($e['new'] !== null) {
                    $newStart = min($newStart, $e['new']);
                }
            }

            $result[] = [
                'orig_start' => $origStart === PHP_INT_MAX ? 0 : $origStart,
                'orig_count' => count($origLines),
                'new_start' => $newStart === PHP_INT_MAX ? 0 : $newStart,
                'new_count' => count($newLines),
                'lines' => array_map(fn($e) => $e['type'].$e['text'], $hEdits)
            ];
        }
        return $result;
    }

    /**
     * Apply unified diff to original lines
     */
    private function applyUnifiedDiff(array $lines, string $diff): ?array
    {
        $diffLines = explode("\n", $diff);
        $result = $lines;
        $offset = 0;

        $i = 0;
        while ($i < count($diffLines)) {
            $line = $diffLines[$i];
            if (str_starts_with($line, '@@')) {
                // parse @@ -start,count +start,count @@
                if (!preg_match('/@@ -(\d+),(\d+) \+(\d+),(\d+) @@/', $line, $m)) {
                    $i++;
                    continue;
                }
                $origStart = (int) $m[1] - 1;
                $origCount = (int) $m[2];
                $i++;

                $removes = [];
                $replacement = [];
                $expected = [];

                while ($i < count($diffLines)) {
                    $dl = $diffLines[$i];
                    if (str_starts_with($dl, '@@') || str_starts_with($dl, '---') || str_starts_with($dl, '+++')) {
                        break;
                    }
                    if (str_starts_with($dl, '-')) {
                        $removes[] = substr($dl, 1);
                        $expected[] = substr($dl, 1);
                    } elseif (str_starts_with($dl, '+')) {
                        $replacement[] = substr($dl, 1);
                    } elseif (str_starts_with($dl, ' ')) {
                        $context = substr($dl, 1);
                        $replacement[] = $context;
                        $expected[] = $context;
                    }
                    $i++;
                }

                // Apply: remove then insert at adjusted position
                $pos = $origStart + $offset;
                $existing = array_slice($result, $pos, $origCount);
                if ($expected !== [] && $existing !== $expected) {
                    return null;
                }

                array_splice($result, $pos, $origCount, $replacement);
                $offset += count($replacement) - $origCount;
            } else {
                $i++;
            }
        }

        return $result;
    }
}
