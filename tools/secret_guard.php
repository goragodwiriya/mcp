<?php
/**
 * Secret Guard — กันรหัสผ่านและคีย์ไม่ให้ออกไปกับผลของ tool หรือค้างใน log
 *
 * allowed_paths ครอบทั้งโฟลเดอร์งาน ซึ่งมี settings/database.php ของทุกโปรเจ็คและ .vscode/sftp.json อยู่ด้วย
 * ผลของ tool ถูกส่งให้โมเดลภายนอก จึงต้องกันที่ตัวไฟล์ ไม่ใช่ที่โฟลเดอร์
 */

declare (strict_types = 1);

final class SecretGuard
{
    /** ไฟล์ที่มีไว้เก็บความลับ เทียบกับ path จริงแบบไม่สนตัวพิมพ์ */
    private const SECRET_PATHS = [
        '#/settings/(?:database|config)\.php$#i',
        '#/(?:sftp|auth|credentials)\.json$#i',
        '#/service-account[^/]*\.json$#i',
        '#/\.env(?!\.(?:example|sample|dist)$)[^/]*$#i',
        '#/(?:\.htpasswd|\.npmrc|\.netrc|\.my\.cnf|id_(?:rsa|dsa|ecdsa|ed25519))$#i',
        '#\.(?:pem|key|p12|pfx)$#i'
    ];

    /** ไฟล์ตั้งค่าทั่วไป กันเฉพาะเมื่อมีรหัสผ่านเขียนไว้จริง */
    private const CONFIG_NAME = '#/(?:[^/]*config[^/]*|settings|database|db|connection|local|secrets?)\.(?:php|json|ya?ml|xml|txt|sh)$#i';

    /** ชื่อคีย์ที่ค่าเป็นความลับ รวมคำนำหน้าและต่อท้าย เช่น mysql_password, jwt_secret */
    private const SECRET_KEY = '[\w.\-]*(?:password|passwd|passphrase|secret|api_?key|api_?token|access_?token|auth_?token|private_?key)[\w.\-]*|pass|pwd|db_?pass';

    /** @var array<string, string> ค่าความลับที่รู้แน่ => [hidden] */
    private static array $known = [];

    /**
     * จำค่าความลับใน config ของ server เพื่อบังได้แม้เขียนลอย ๆ เช่น "root:รหัสผ่าน" ในบันทึก
     * ค่าที่สั้นกว่า 6 ตัวไม่จำ เพราะจะไปตรงกับข้อความทั่วไป
     *
     * @param array $config
     */
    public static function remember(array $config): void
    {
        array_walk_recursive($config, static function ($value, $key): void {
            if (is_string($value) && strlen($value) >= 6 && preg_match('/^(?:'.self::SECRET_KEY.')$/i', (string) $key) === 1) {
                self::$known[$value] = '[hidden]';
                self::$known[substr((string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 1, -1)] = '[hidden]';
            }
        });
    }

    /**
     * เหตุผลที่ห้ามอ่านไฟล์นี้ หรือ null เมื่ออ่านได้
     *
     * @param string $path
     * @param string|null $content เนื้อไฟล์ ถ้ามี จะตรวจไฟล์ตั้งค่าทั่วไปด้วย
     */
    public static function denyReason(string $path, ?string $content = null): ?string
    {
        $real = str_replace('\\', '/', realpath($path) ?: $path);
        $denied = $real === str_replace('\\', '/', (string) realpath(dirname(__DIR__).'/config.php'));
        foreach (self::SECRET_PATHS as $pattern) {
            $denied = $denied || preg_match($pattern, $real) === 1;
        }
        $isConfig = preg_match(self::CONFIG_NAME, $real) === 1 && preg_match('#[._-](?:example|sample|dist)\.#i', basename($real)) !== 1;
        if (!$denied && $content !== null && $isConfig) {
            $denied = self::mask($content) !== $content;
        }

        return $denied
            ? "❌ ไม่อนุญาต: ไฟล์นี้เก็บรหัสผ่านหรือคีย์ KB จึงไม่อ่านและไม่นำเข้า: $path"
            : null;
    }

    /**
     * แทนค่าของคีย์ที่เป็นความลับด้วย [hidden]
     * รองรับ PHP array, define(), ตัวแปร, JSON และ JSON ที่ซ้อนอยู่ในสตริง โดย JSON ที่ได้ยัง decode ได้
     *
     * @param string $text
     */
    public static function mask(string $text): string
    {
        $text = strtr($text, self::$known);

        // กลุ่ม 2 = เครื่องหมายคำพูดเปิด (อาจมี \ นำเมื่อซ้อนใน JSON) ค่าจบที่เครื่องหมายเดียวกัน
        // , เป็นตัวคั่นเฉพาะใน define() มิฉะนั้น {"type":"password","name":...} จะเสียชื่อคีย์ถัดไป
        // ห้ามข้าม " ที่ไม่ได้ escape เพื่อไม่ให้หลุดออกนอกสตริง JSON ที่ครอบอยู่
        $pattern = '/((?:(?<![\w.\-])(?:'.self::SECRET_KEY.')(?:\\\\*["\'])?\s*(?:=>|:|=)\s*)'
            .'|(?:\bdefine\s*\(\s*\\\\*["\'](?:'.self::SECRET_KEY.')\\\\*["\']\s*,\s*))(\\\\*["\'])(?!\2)(?!\[hidden\])(?:(?!\2)(?:\\\\.|[^"\\\\\r\n])){1,500}\2/i';

        // ข้อความที่ไม่ใช่ UTF-8 ใช้ /u ไม่ได้ ถ้ายังทำไม่สำเร็จให้ทิ้งข้อความ ดีกว่าปล่อยรหัสผ่านออกไป
        return preg_replace($pattern.'u', '$1$2[hidden]$2', $text)
            ?? preg_replace($pattern, '$1$2[hidden]$2', $text)
            ?? '"[omitted: could not mask]"';
    }
}
