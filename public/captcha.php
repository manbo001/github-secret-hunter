<?php
declare(strict_types=1);

/**
 * 登录验证码图片输出端点（公开访问：登录页使用）
 * 生成 → 存 session（哈希+过期）→ 输出 PNG；每次请求都生成新码（覆盖旧值，天然支持「换一张」）
 * 防滥用：同 IP 每分钟最多 30 次（GD 渲染有 CPU 成本）
 */
require_once __DIR__ . '/../includes/bootstrap.php';

// 限流：每 IP 每分钟 30 次
if (!Security::rateLimit('captcha_' . client_ip(), 30, 60)) {
    http_response_code(429);
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store, max-age=0');
    exit('Too Many Requests');
}

try {
    $code = Captcha::generateCode();
    Captcha::store($code);
    $png = Captcha::renderImage($code);
} catch (Throwable $e) {
    error_log('captcha render failed: ' . $e->getMessage());
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store, max-age=0');
    exit('Captcha Unavailable');
}

header('Content-Type: image/png');
header('Cache-Control: no-store, max-age=0');
header('Pragma: no-cache');
header('X-Content-Type-Options: nosniff');
echo $png;
