<?php
/**
 * Admin — DB helper
 * include ไฟล์นี้ใน admin page ทุกหน้า
 */
declare (strict_types = 1);

$cfg = require __DIR__.'/../config.php';
$db = $cfg['db'];

try {
    $pdo = new PDO(
        "mysql:host={$db['host']};port={$db['port']};dbname={$db['dbname']};charset={$db['charset']}",
        $db['user'],
        $db['pass'],
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
        ]
    );
} catch (PDOException $e) {
    die('<div style="color:red;padding:20px">❌ DB Error: '.htmlspecialchars($e->getMessage()).'</div>');
}

// ────── helpers ──────

function q(PDO $pdo, string $sql, array $params = []): array
{
    $st = $pdo->prepare($sql);
    $st->execute($params);
    return $st->fetchAll();
}

/**
 * @param PDO $pdo
 * @param string $sql
 * @param array $params
 * @return mixed
 */
function q1(PDO $pdo, string $sql, array $params = []): array | false
{
    $st = $pdo->prepare($sql);
    $st->execute($params);
    return $st->fetch();
}

/**
 * @param PDO $pdo
 * @param string $sql
 * @param array $params
 * @return mixed
 */
function exec_q(PDO $pdo, string $sql, array $params = []): int
{
    $st = $pdo->prepare($sql);
    $st->execute($params);
    return $st->rowCount();
}

/**
 * @param mixed $v
 */
function h(mixed $v): string
{
    return htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * @param string $page
 * @param array $extra
 * @return mixed
 */
function page_url(string $page, array $extra = []): string
{
    $base = basename($page);
    return $base.($extra ? '?'.http_build_query($extra) : '');
}
