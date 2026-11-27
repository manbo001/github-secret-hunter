<?php
declare(strict_types=1);

/**
 * 登录验证码（GD 纯 PHP 实现，无外部依赖）
 *
 * 难度可调（后台「系统设置 → 登录验证码」动态调整，优先级高于 .env）：
 *  - easy     ：4 位纯数字，轻噪声
 *  - standard ：6 位数字 + 小写字母（默认），中噪声
 *  - hard     ：6 位大小写字母 + 数字，区分大小写，强噪声
 * 字符集均剔除易混淆字符（0/O、1/l/I）。
 *
 * 安全设计：
 *  - 答案只以 sha256 哈希存入 session，不落明文
 *  - 一次性使用：无论对错，校验后立即失效，需刷新图片重取
 *  - 有效期 TTL（.env CAPTCHA_TTL，默认 300 秒）
 */
class Captcha
{
    /** 难度预设：长度 / 字符集 / 噪声强度(1-3) / 是否区分大小写 */
    private const PRESETS = [
        'easy' => [
            'label' => '简单（4 位数字）', 'length' => 4,
            'charset' => '0123456789', 'noise' => 1, 'case_sensitive' => false,
        ],
        'standard' => [
            'label' => '标准（6 位数字+字母）', 'length' => 6,
            'charset' => '23456789abcdefghjkmnpqrstuvwxyz', 'noise' => 2, 'case_sensitive' => false,
        ],
        'hard' => [
            'label' => '困难（6 位大小写字母+数字，区分大小写）', 'length' => 6,
            'charset' => '23456789ABCDEFGHJKLMNPQRSTUVWXYZabcdefghjkmnpqrstuvwxyz',
            'noise' => 3, 'case_sensitive' => true,
        ],
    ];

    /**
     * 当前生效难度：后台设置（app_settings.captcha_difficulty）优先，回退 .env 默认值
     */
    public static function difficulty(): string {
        $d = Settings::get('captcha_difficulty', '');
        if ($d === '') {
            $d = (string)($GLOBALS['config']['captcha']['difficulty'] ?? 'standard');
        }
        return isset(self::PRESETS[$d]) ? $d : 'standard';
    }

    public static function label(string $difficulty): string {
        return self::PRESETS[$difficulty]['label'] ?? $difficulty;
    }

    /** 当前难度是否区分大小写（登录框提示文案用） */
    public static function isCaseSensitive(): bool {
        return !empty(self::PRESETS[self::difficulty()]['case_sensitive']);
    }

    public static function ttl(): int {
        return max(60, (int)($GLOBALS['config']['captcha']['ttl'] ?? 300));
    }

    /**
     * 按当前难度生成随机验证码
     */
    public static function generateCode(): string {
        $p = self::PRESETS[self::difficulty()];
        $charset = (string)$p['charset'];
        $len = strlen($charset) - 1;
        $code = '';
        for ($i = 0; $i < (int)$p['length']; $i++) {
            $code .= $charset[random_int(0, $len)];
        }
        return $code;
    }

    /**
     * 存入 session（sha256 哈希 + 过期时间），生成图片前调用
     */
    public static function store(string $code): void {
        $caseSensitive = !empty(self::PRESETS[self::difficulty()]['case_sensitive']);
        $_SESSION['captcha'] = [
            'hash'    => hash('sha256', $caseSensitive ? $code : strtolower($code)),
            'case'    => $caseSensitive ? 1 : 0,
            'expires' => time() + self::ttl(),
        ];
    }

    /**
     * 校验输入（一次性：无论对错立即失效，防重放/穷举同一张图）
     */
    public static function verify(string $input): bool {
        $st = $_SESSION['captcha'] ?? null;
        unset($_SESSION['captcha']);
        if (!is_array($st) || !isset($st['hash'], $st['expires'])) {
            return false;
        }
        if ((int)$st['expires'] < time()) {
            return false; // 已过期
        }
        $input = trim($input);
        if ($input === '') {
            return false;
        }
        $normalized = !empty($st['case']) ? $input : strtolower($input);
        return hash_equals((string)$st['hash'], hash('sha256', $normalized));
    }

    /**
     * 渲染验证码 PNG（GD），返回图片二进制
     * 字符逐个随机旋转/着色，噪声强度按难度递增；优先 TTF 字体，缺失时回退内置位图字体
     */
    public static function renderImage(string $code): string {
        if (!function_exists('imagecreatetruecolor')) {
            throw new RuntimeException('PHP GD 扩展未安装，无法渲染验证码（dnf install php-gd）。');
        }
        $p = self::PRESETS[self::difficulty()];
        $noise = (int)$p['noise'];
        $len = mb_strlen($code, 'UTF-8');

        $charW = 26;
        $W = $len * $charW + 24;
        $H = 52;
        $img = imagecreatetruecolor($W, $H);

        // 浅色背景（每张随机微调），前后景对比保持可读性
        $bg = imagecolorallocate($img, 240 + random_int(0, 12), 240 + random_int(0, 12), 244 + random_int(0, 10));
        imagefilledrectangle($img, 0, 0, $W, $H, $bg);

        // 噪声：干扰弧线与噪点（难度越高越多）
        for ($i = 0; $i < $noise * 2; $i++) {
            $c = imagecolorallocate($img, random_int(150, 210), random_int(150, 210), random_int(150, 210));
            imagearc($img, random_int(0, $W), random_int(0, $H), random_int(20, 90), random_int(12, 50), random_int(0, 180), random_int(181, 360), $c);
        }
        for ($i = 0; $i < $noise * 40; $i++) {
            $c = imagecolorallocate($img, random_int(120, 220), random_int(120, 220), random_int(120, 220));
            imagesetpixel($img, random_int(0, $W - 1), random_int(0, $H - 1), $c);
        }

        // 逐字符绘制：随机颜色 + 随机旋转 + 纵向抖动
        $font = self::findTtfFont();
        $x = 16;
        for ($i = 0; $i < $len; $i++) {
            $ch = mb_substr($code, $i, 1, 'UTF-8');
            $color = imagecolorallocate($img, random_int(20, 110), random_int(20, 110), random_int(130, 210));
            $angle = (float)random_int(-22, 22);
            $yJitter = random_int(-4, 4);
            if ($font !== null) {
                $size = 20;
                $box = imagettfbbox($size, $angle, $font, $ch);
                $cw = is_array($box) ? abs((int)($box[4] - $box[0])) : 14;
                $cx = $x + (int)(($charW - $cw) / 2);
                $cy = 36 + $yJitter;
                imagettftext($img, $size, $angle, max(2, $cx), max(20, $cy), $color, $font, $ch);
            } else {
                // 内置位图字体回退：独立小图绘制后旋转再贴合。
                // 旋转补底色必须与画布背景同色（truecolor 下直接复用 $bg 颜色值），
                // 否则默认黑底会在画布上留下黑块
                $tile = imagecreatetruecolor(24, 32);
                imagefilledrectangle($tile, 0, 0, 24, 32, $bg);
                imagestring($tile, 5, 8, 8, $ch, $color);
                $rot = imagerotate($tile, $angle, $bg);
                imagecopy(
                    $img,
                    $rot,
                    $x - (int)((imagesx($rot) - 24) / 2),
                    10 + $yJitter - (int)((imagesy($rot) - 32) / 2),
                    0,
                    0,
                    imagesx($rot),
                    imagesy($rot)
                );
                imagedestroy($tile);
                imagedestroy($rot);
            }
            $x += $charW;
        }

        ob_start();
        imagepng($img);
        $png = (string)ob_get_clean();
        imagedestroy($img);
        return $png;
    }

    /** 查找可用的 TTF 字体文件（无则返回 null，走位图回退） */
    private static function findTtfFont(): ?string {
        static $cached = null;
        if ($cached !== null) {
            return $cached ?: null;
        }
        $candidates = [
            '/usr/share/fonts/dejavu/DejaVuSans-Bold.ttf',
            '/usr/share/fonts/dejavu/DejaVuSans.ttf',
            '/usr/share/fonts/liberation-sans/LiberationSans-Bold.ttf',
            '/usr/share/fonts/google-noto-sans-fonts/NotoSans-Bold.ttf',
            'C:\\Windows\\Fonts\\arialbd.ttf',
            'C:\\Windows\\Fonts\\arial.ttf',
        ];
        foreach ($candidates as $f) {
            if (is_file($f)) {
                $cached = $f;
                return $f;
            }
        }
        $cached = '';
        return null;
    }
}
