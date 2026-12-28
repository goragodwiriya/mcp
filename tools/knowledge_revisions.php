<?php
/**
 * Knowledge Revisions — เก็บฉบับเดิมของ knowledge ก่อนแก้หรือลบ
 *
 * กฎของ AI ทุกตัวอยู่ใน knowledge แถวเดียวต่อข้อ แก้ผิดครั้งเดียวจึงหายไปเลยถ้าไม่มีฉบับเดิม
 * ใช้กับการแก้และลบที่คนหรือ AI สั่ง ไม่ใช้กับ importer ซึ่งสร้างแถวใหม่จากไฟล์ต้นทางได้เสมอ
 */

declare (strict_types = 1);

/** คอลัมน์ที่เก็บ และใช้ตัดสินว่ามีการเปลี่ยนจริง */
const KNOWLEDGE_REVISION_FIELDS = [
    'title', 'content', 'source', 'tags', 'scope_type', 'scope_name', 'area', 'kind',
    'confidence', 'status', 'source_type', 'project_name'
];

/**
 * สร้างตารางเมื่อยังไม่มี ฐานที่ติดตั้งก่อนหน้านี้จึงไม่ต้องรัน schema ใหม่
 *
 * @param PDO $pdo
 */
function knowledgeRevisionsReady(PDO $pdo, bool $create = false): bool
{
    if ($pdo->query("SHOW TABLES LIKE 'knowledge_revisions'")->fetchColumn() !== false) {
        return true;
    }
    if (!$create) {
        return false;
    }
    $schema = (string) file_get_contents(dirname(__DIR__).'/db/schema.sql');
    if (preg_match('/CREATE TABLE IF NOT EXISTS knowledge_revisions\b.*?;/s', $schema, $match) !== 1) {
        throw new RuntimeException('ไม่พบ knowledge_revisions ใน db/schema.sql');
    }
    $pdo->exec($match[0]);

    return true;
}

/**
 * เก็บฉบับปัจจุบันของทุกแถวที่ตรงเงื่อนไข ต้องเรียกก่อน UPDATE หรือ DELETE
 *
 * @param PDO $pdo
 * @param string $action update | delete
 * @param string $where เงื่อนไขบนตาราง knowledge
 * @param array $bind
 *
 * @return int จำนวนฉบับที่เก็บ
 */
function knowledgeKeepRevision(PDO $pdo, string $action, string $where, array $bind): int
{
    knowledgeRevisionsReady($pdo, true);
    $fields = implode(', ', KNOWLEDGE_REVISION_FIELDS);
    $stmt = $pdo->prepare(
        "INSERT INTO knowledge_revisions (knowledge_id, action, $fields)
         SELECT id, ?, $fields FROM knowledge WHERE $where"
    );
    $stmt->execute(array_merge([$action], array_values($bind)));

    return $stmt->rowCount();
}

/**
 * ข้อความรายการฉบับเดิม หรือเนื้อหาของฉบับที่ระบุ
 *
 * @param PDO $pdo
 * @param int $knowledgeId
 * @param int $revision 0 = แสดงรายการ
 */
function knowledgeRevisionText(PDO $pdo, int $knowledgeId, int $revision = 0): string
{
    if (!knowledgeRevisionsReady($pdo)) {
        return "🕘 knowledge ID $knowledgeId ยังไม่มีฉบับเดิม";
    }
    if ($revision > 0) {
        $stmt = $pdo->prepare('SELECT * FROM knowledge_revisions WHERE knowledge_id = ? AND id = ?');
        $stmt->execute([$knowledgeId, $revision]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return "❌ ไม่พบฉบับ $revision ของ knowledge ID $knowledgeId";
        }

        return "🕘 [$knowledgeId] ฉบับ $revision ก่อน {$row['action']} เมื่อ {$row['created_at']}\n"
            ."title: {$row['title']}\ntags: {$row['tags']}\n"
            ."{$row['scope_type']}:{$row['scope_name']} | {$row['kind']} | {$row['confidence']} | {$row['status']}\n\n"
            .$row['content'];
    }

    $stmt = $pdo->prepare(
        'SELECT id, action, title, status, CHAR_LENGTH(content) AS chars, created_at
         FROM knowledge_revisions WHERE knowledge_id = ? ORDER BY id DESC LIMIT 30'
    );
    $stmt->execute([$knowledgeId]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    if (empty($rows)) {
        return "🕘 knowledge ID $knowledgeId ยังไม่มีฉบับเดิม";
    }
    $out = "🕘 ฉบับเดิมของ knowledge ID $knowledgeId (ดูเนื้อหาด้วย revision=<เลขฉบับ>):\n";
    foreach ($rows as $row) {
        $out .= "  • {$row['id']} — ก่อน {$row['action']} {$row['created_at']} | {$row['status']} | {$row['chars']} ตัวอักษร | {$row['title']}\n";
    }

    return rtrim($out);
}
