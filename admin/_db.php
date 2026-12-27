<?php
/**
 * Admin — DB helper
 * include ไฟล์นี้ใน admin page ทุกหน้า
 */
declare (strict_types = 1);

require_once __DIR__.'/_connection.php';

$cfg = require __DIR__.'/../config.php';

try {
    $pdo = admin_database_connection($cfg['db']);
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
 * @param string $page
 * @param array $extra
 * @return mixed
 */
function page_url(string $page, array $extra = []): string
{
    $base = basename($page);
    return $base.($extra ? '?'.http_build_query($extra) : '');
}
