<?php
/**
 * Admin — ด่านหน้าของทุกหน้า admin (โหลดผ่าน _layout.php)
 *
 * หน้า admin ไม่มี login จึงเปิดได้จากเครื่องนี้เท่านั้น และคำขอที่เปลี่ยนข้อมูลต้องมี CSRF token
 */
declare (strict_types = 1);

const ADMIN_CSRF_COOKIE = 'mcp_admin_csrf';
const ADMIN_CSRF_FIELD = '_csrf';

/**
 * คำขอมาจากเครื่องนี้และเรียกด้วยชื่อเครื่องนี้หรือไม่
 * ตรวจ Host ด้วย เพราะเว็บภายนอกชี้โดเมนของตัวเองมาที่ 127.0.0.1 ได้ (DNS rebinding)
 */
function admin_request_is_local(array $server): bool
{
    $loopback = ['127.0.0.1', '::1'];
    if (!in_array($server['REMOTE_ADDR'] ?? '', $loopback, true)) {
        return false;
    }

    // หลัง reverse proxy ในเครื่อง REMOTE_ADDR เป็น loopback เสมอ ต้องดูต้นทางจริงจาก header
    foreach (['HTTP_X_FORWARDED_FOR', 'HTTP_X_REAL_IP'] as $header) {
        foreach (array_filter(array_map('trim', explode(',', $server[$header] ?? ''))) as $ip) {
            if (!in_array($ip, $loopback, true)) {
                return false;
            }
        }
    }

    return preg_match('/^(localhost|127\.0\.0\.1|\[::1\])(:\d+)?$/Di', $server['HTTP_HOST'] ?? '') === 1;
}

/**
 * คำขอที่ไม่ใช่ GET/HEAD ต้องส่ง token ตรงกับ cookie และต้องไม่ถูกส่งมาจากเว็บอื่น
 */
function admin_csrf_is_valid(array $server, array $post, array $cookie): bool
{
    if (in_array($server['REQUEST_METHOD'] ?? '', ['GET', 'HEAD'], true)) {
        return true;
    }
    if (!in_array($server['HTTP_SEC_FETCH_SITE'] ?? 'same-origin', ['same-origin', 'none'], true)) {
        return false;
    }

    $expected = $cookie[ADMIN_CSRF_COOKIE] ?? null;
    $given = $post[ADMIN_CSRF_FIELD] ?? null;

    return is_string($expected) && is_string($given)
    && preg_match('/^[a-f0-9]{64}$/D', $expected) === 1
    && hash_equals($expected, $given);
}

/** hidden input สำหรับฟอร์ม method="post" ทุกฟอร์ม (ห้ามใส่ในฟอร์ม GET เพราะ token จะไปอยู่ใน URL) */
function csrf_field(): string
{
    return '<input type="hidden" name="'.ADMIN_CSRF_FIELD.'" value="'.htmlspecialchars((string) ($_COOKIE[ADMIN_CSRF_COOKIE] ?? ''), ENT_QUOTES, 'UTF-8').'">';
}

function admin_deny(string $message): never
{
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    exit($message);
}

function admin_guard(): void
{
    if (PHP_SAPI === 'cli') {
        return;
    }

    header('X-Frame-Options: DENY');
    header("Content-Security-Policy: frame-ancestors 'none'");

    if (!admin_request_is_local($_SERVER)) {
        admin_deny('หน้า admin เปิดได้จากเครื่องนี้ผ่าน http://localhost เท่านั้น');
    }
    if (!admin_csrf_is_valid($_SERVER, $_POST, $_COOKIE)) {
        admin_deny('ยังไม่ได้ทำรายการ: ไม่พบ token ของฟอร์มหรือ token ไม่ตรง กลับไปโหลดหน้าเดิมใหม่แล้วลองอีกครั้ง');
    }

    // ใช้ cookie แทน session เพื่อให้ฟอร์มที่เปิดค้างไว้นานยังส่งได้
    $token = $_COOKIE[ADMIN_CSRF_COOKIE] ?? null;
    if (!is_string($token) || !preg_match('/^[a-f0-9]{64}$/D', $token)) {
        $token = bin2hex(random_bytes(32));
        setcookie(ADMIN_CSRF_COOKIE, $token, ['path' => '/', 'httponly' => true, 'samesite' => 'Lax']);
        $_COOKIE[ADMIN_CSRF_COOKIE] = $token;
    }
}
