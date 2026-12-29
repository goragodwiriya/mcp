<?php
/**
 * ส่วนของโปรโตคอล MCP ที่ server.php (stdio) และ http.php (HTTP) ใช้ร่วมกัน
 */
declare (strict_types = 1);

const SERVER_VERSION = '1.8.0';

/**
 * echo เวอร์ชันที่ client ขอถ้ารองรับ ไม่งั้นตอบเวอร์ชันล่าสุดที่รองรับ
 *
 * @param string $requested
 */
function negotiateProtocolVersion(string $requested): string
{
    $supported = ['2025-06-18', '2025-03-26', '2024-11-05'];

    return in_array($requested, $supported, true) ? $requested : $supported[0];
}
