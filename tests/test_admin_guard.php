<?php
/**
 * Unit test — admin/_guard.php (จำกัดเครื่อง + CSRF) และตรวจว่าฟอร์ม POST ทุกฟอร์มมี token
 */
declare (strict_types = 1);

require_once __DIR__.'/../admin/_guard.php';

$pass = $fail = 0;
function check(string $label, bool $ok): void
{
    global $pass, $fail;
    echo $ok ? "  ✅ PASS: $label\n" : "  ❌ FAIL: $label\n";
    $ok ? $pass++ : $fail++;
}

$local = ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'localhost'];
check('localhost ผ่าน', admin_request_is_local($local));
check('มี port ผ่าน', admin_request_is_local(['HTTP_HOST' => '127.0.0.1:8080'] + $local));
check('IPv6 loopback ผ่าน', admin_request_is_local(['REMOTE_ADDR' => '::1', 'HTTP_HOST' => '[::1]:80']));
check('proxy ในเครื่องที่ส่งต่อคำขอจากเครื่องนี้ผ่าน', admin_request_is_local($local + ['HTTP_X_FORWARDED_FOR' => '127.0.0.1']));
check('IP เครื่องอื่นไม่ผ่าน', !admin_request_is_local(['REMOTE_ADDR' => '192.168.1.50'] + $local));
check('เครื่องอื่นผ่าน proxy ไม่ผ่าน', !admin_request_is_local($local + ['HTTP_X_FORWARDED_FOR' => '192.168.1.50']));
check('X-Real-IP ของเครื่องอื่นไม่ผ่าน', !admin_request_is_local($local + ['HTTP_X_REAL_IP' => '192.168.1.50']));
check('DNS rebinding ไม่ผ่าน', !admin_request_is_local(['HTTP_HOST' => 'evil.example'] + $local));
check('Host ที่ขึ้นต้นด้วย localhost ไม่ผ่าน', !admin_request_is_local(['HTTP_HOST' => 'localhost.evil.example'] + $local));
check('ไม่มี REMOTE_ADDR/Host ไม่ผ่าน', !admin_request_is_local([]));

$token = str_repeat('ab', 32);
$cookie = [ADMIN_CSRF_COOKIE => $token];
$form = [ADMIN_CSRF_FIELD => $token];
$post = ['REQUEST_METHOD' => 'POST'];
check('GET ไม่ต้องมี token', admin_csrf_is_valid(['REQUEST_METHOD' => 'GET'], [], []));
check('POST ที่ token ตรงผ่าน', admin_csrf_is_valid($post + ['HTTP_SEC_FETCH_SITE' => 'same-origin'], $form, $cookie));
check('POST ไม่มี token ไม่ผ่าน', !admin_csrf_is_valid($post, [], $cookie));
check('POST ไม่มี cookie ไม่ผ่าน', !admin_csrf_is_valid($post, $form, []));
check('token ไม่ตรงไม่ผ่าน', !admin_csrf_is_valid($post, [ADMIN_CSRF_FIELD => str_repeat('cd', 32)], $cookie));
check('token ว่างทั้งคู่ไม่ผ่าน', !admin_csrf_is_valid($post, [ADMIN_CSRF_FIELD => ''], [ADMIN_CSRF_COOKIE => '']));
check('token เป็น array ไม่ผ่าน', !admin_csrf_is_valid($post, [ADMIN_CSRF_FIELD => [$token]], $cookie));
check('คำขอข้ามเว็บไม่ผ่านแม้ token ตรง', !admin_csrf_is_valid($post + ['HTTP_SEC_FETCH_SITE' => 'cross-site'], $form, $cookie));
check('method อื่นต้องมี token', !admin_csrf_is_valid(['REQUEST_METHOD' => 'DELETE'], [], $cookie));

foreach (glob(__DIR__.'/../admin/[!_]*.php') as $file) {
    $source = file_get_contents($file);
    $forms = preg_match_all('/<form\b[^\n]*method="post"/i', $source);
    if ($forms > 0) {
        check(basename($file)." มี csrf_field ครบ $forms ฟอร์ม", substr_count($source, 'csrf_field()') === $forms);
    }
    // HTML ซ้อนฟอร์มไม่ได้: เบราว์เซอร์รวม input ของฟอร์มในเข้ากับฟอร์มนอก ทำให้ลบผิดรายการ
    preg_match_all('/<(\/?)form\b/i', $source, $tags);
    $depth = $deepest = 0;
    foreach ($tags[1] as $slash) {
        $depth += $slash === '' ? 1 : -1;
        $deepest = max($deepest, $depth);
    }
    if ($tags[0]) {
        check(basename($file).' ไม่มีฟอร์มซ้อนกัน', $deepest === 1 && $depth === 0);
    }
    if (str_contains($source, 'layout_head(')) {
        $layout = strpos($source, '/_layout.php');
        $input = strpos($source, '$_POST');
        check(basename($file).' โหลด guard ก่อนอ่าน $_POST', $layout !== false && ($input === false || $layout < $input));
    }
}

echo "\nผลการทดสอบ: ผ่าน $pass | ล้มเหลว $fail | รวม ".($pass + $fail)."\n";
exit($fail > 0 ? 1 : 0);
