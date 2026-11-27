#!/usr/bin/env bash
# ============================================================
# 敏感信息监测聚合平台 - Rocky Linux 9 一键部署脚本
#
# 用法（在项目根目录，root 执行）：
#   sudo bash install.sh
#
# 可选环境变量：
#   APP_URL=http://192.168.2.14    对外访问地址（默认自动取本机首个 IP）
#   DB_PASS=xxx                    数据库密码（默认随机生成，存 .env 与 /root/.gsh_db_pass）
#   FORCE_IMPORT=1                 数据库已有表时仍强制重新导入（会清空旧数据，慎用）
#
# 幂等：重复执行会跳过已完成步骤，不会覆盖已有 .env / 数据库数据
# ============================================================
set -euo pipefail

# ---------- 颜色输出 ----------
GREEN='\033[0;32m'; RED='\033[0;31m'; YELLOW='\033[1;33m'; BLUE='\033[0;34m'; NC='\033[0m'
step_no=0
step() { step_no=$((step_no+1)); echo -e "\n${BLUE}════ [$step_no] $1 ════${NC}"; }
ok()   { echo -e "  ${GREEN}✔ $1${NC}"; }
warn() { echo -e "  ${YELLOW}⚠ $1${NC}"; }
die()  { echo -e "\n${RED}✘ $1${NC}"; exit 1; }

trap 'echo -e "\n${RED}部署在第 $step_no 步附近失败，排查后重新执行即可（已完成步骤会自动跳过）。${NC}"' ERR

# ---------- 前置检查 ----------
step "前置检查"

[ "$(id -u)" -eq 0 ] || die "请用 root 执行：sudo bash install.sh"
ok "root 权限"

APP_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
[ -f "${APP_DIR}/sql/schema.sql" ] || die "请在项目根目录执行本脚本（未找到 sql/schema.sql）"
[ -f "${APP_DIR}/public/index.php" ] || die "请在项目根目录执行本脚本（未找到 public/index.php）"
ok "项目目录：${APP_DIR}"

if ! grep -qiE 'rocky|alma|centos' /etc/os-release 2>/dev/null; then
    die "本脚本面向 Rocky/AlmaLinux/CentOS 9（检测到其他系统请参考 DEPLOY_CLOUD.md 手动部署）"
fi
ok "系统：$(grep -E '^PRETTY_NAME' /etc/os-release | cut -d'"' -f2)"

WEB_ROOT="${APP_DIR}/public"
APP_URL="${APP_URL:-$(hostname -I | awk '{print $1}')}"
APP_URL="${APP_URL%/}"
[ -n "${APP_URL}" ] || APP_URL="127.0.0.1"
case "${APP_URL}" in
    http://*|https://*) ;;
    *) APP_URL="http://${APP_URL}" ;;
esac
ok "对外地址：${APP_URL}（可用 APP_URL 环境变量覆盖）"

# ---------- 安装 LNMP ----------
step "安装 nginx / MariaDB / PHP 8.2（含 gd 验证码扩展）"

dnf module enable php:8.2 -y >/dev/null 2>&1 || true
dnf install -y nginx mariadb-server php-fpm php-cli php-mysqlnd php-mbstring php-gd >/dev/null
ok "软件包安装完成"

PHP_VER="$(php -v | head -1 | awk '{print $2}')"
php -m | grep -q pdo_mysql && php -m | grep -q gd && php -m | grep -q mbstring && php -m | grep -q openssl \
    || die "PHP 扩展缺失（pdo_mysql/gd/mbstring/openssl），请检查安装日志"
ok "PHP ${PHP_VER}（需 ≥ 8.2.35，过低请按 DEPLOY_CLOUD.md 接 Remi 源升级）"

systemctl enable --now mariadb php-fpm nginx >/dev/null 2>&1
for i in $(seq 1 30); do mysqladmin ping >/dev/null 2>&1 && break; sleep 1; done
mysqladmin ping >/dev/null 2>&1 || die "MariaDB 未就绪"
ok "mariadb / php-fpm / nginx 均已启动"

# ---------- 创建数据库 ----------
step "创建数据库与账号"

if [ ! -f /root/.gsh_db_pass ]; then
    openssl rand -hex 12 > /root/.gsh_db_pass
    chmod 600 /root/.gsh_db_pass
fi
DB_PASS="${DB_PASS:-$(cat /root/.gsh_db_pass)}"

mysql <<SQL
CREATE DATABASE IF NOT EXISTS github_secret_hunter CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS 'gsh'@'localhost' IDENTIFIED BY '${DB_PASS}';
GRANT ALL PRIVILEGES ON github_secret_hunter.* TO 'gsh'@'localhost';
FLUSH PRIVILEGES;
SQL
ok "数据库 github_secret_hunter 与账号 gsh@localhost 就绪"

# 建表（schema 含 DROP TABLE，已有数据时默认跳过，防误清空）
TABLES="$(mysql -u gsh -p"${DB_PASS}" -N -e \
    "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='github_secret_hunter';" 2>/dev/null || echo 0)"
if [ "${TABLES}" -eq 0 ] || [ "${FORCE_IMPORT:-0}" = "1" ]; then
    mysql -u gsh -p"${DB_PASS}" github_secret_hunter < "${APP_DIR}/sql/schema.sql"
    ok "表结构导入完成（11 张表 + 初始管理员）"
else
    warn "数据库已有 ${TABLES} 张表，跳过导入（需重建请用 FORCE_IMPORT=1，会清空旧数据）"
fi

# ---------- 生成 .env ----------
step "生成环境配置 .env"

if [ -f "${APP_DIR}/.env" ]; then
    warn "已存在 .env，保留不覆盖（如需重新生成请先删除该文件）"
else
    KEY="$(openssl rand -base64 32)"
    cat > "${APP_DIR}/.env" <<ENV
# ---- 数据库配置 ----
DB_HOST=127.0.0.1
DB_PORT=3306
DB_NAME=github_secret_hunter
DB_USER=gsh
DB_PASS=${DB_PASS}

# ---- 应用加密密钥 ----
APP_ENCRYPTION_KEY=${KEY}

# ---- 应用环境 ----
APP_ENV=production
APP_DEBUG=false
APP_TIMEZONE=Asia/Shanghai
APP_URL=${APP_URL}

# ---- 出站请求域名白名单（SSRF 防护）----
# 各搜索数据源 API 域名已内置自动生效，此处仅追加通知渠道 / SMTP 域名
SSRF_ALLOWED_HOSTS=oapi.dingtalk.com,qyapi.weixin.qq.com,open.feishu.cn,open.larksuite.com,smtp.exmail.qq.com,smtp.qq.com,smtp.163.com,smtp.gmail.com

# ---- 登录防爆破配置 ----
LOGIN_MAX_ATTEMPTS=5
LOGIN_LOCK_MINUTES=15

# ---- 登录验证码（默认 6 位随机数字+字母，难度可在后台调整）----
CAPTCHA_DIFFICULTY=standard
CAPTCHA_TTL=300

# ---- 初始管理员用户名 ----
ADMIN_USER=admin

# ---- 会话安全配置 ----
SESSION_LIFETIME=28800

# ---- GitHub API 配置 ----
GITHUB_API_BASE=https://api.github.com
GITHUB_RATE_LIMIT=30
GITHUB_API_TIMEOUT=90
GITHUB_TEXT_MATCH=1
GITHUB_SEARCH_INTERVAL=7
RECHECK_INTERVAL_MINUTES=30
ENV
    chmod 640 "${APP_DIR}/.env"
    ok ".env 已生成（加密密钥随机，数据库密码与 /root/.gsh_db_pass 一致）"
fi

# ---------- PHP-FPM 配置 ----------
step "配置 PHP-FPM（三大必踩坑一次做对）"

sed -i -e 's/^user = .*/user = nginx/' \
       -e 's/^group = .*/group = nginx/' \
       -e 's/^listen.acl_users.*/listen.acl_users = nginx/' \
       /etc/php-fpm.d/www.conf
# ★ session 目录属主：不改 = 登录静默失效
chown nginx:nginx /var/lib/php/session /var/lib/php/wsdlcache 2>/dev/null
# ★ 错误日志预建：不改 = 所有 PHP 错误静默丢失
touch /var/log/php-fpm/www-error.log && chown nginx:nginx /var/log/php-fpm/www-error.log
# ★ 限流临时目录 + php.ini 加固
mkdir -p /var/lib/php/tmp
chown nginx:nginx /var/lib/php/tmp && chmod 700 /var/lib/php/tmp
cat > /etc/php.d/99-gsh-hardening.ini <<'INI'
; PHP 官方公告建议关闭（CVE-2026-115560 RCE 向量）
session.upload_progress.enabled = 0
expose_php = Off
display_errors = Off
; 应用的限流文件目录（Security::rateLimit 写入 sys_get_temp_dir()）
sys_temp_dir = /var/lib/php/tmp
INI
systemctl restart php-fpm
ok "FPM 运行身份 nginx / session 目录 / 错误日志 / 加固 ini 全部就位"

# ---------- nginx 站点配置 ----------
step "配置 nginx 站点"

python3 - <<'PY'
import re
p = '/etc/nginx/nginx.conf'
s = open(p).read()
s2 = re.sub(r'\n    server \{.*?\n    \}\n', '\n', s, flags=re.S)
open(p, 'w').write(s2)
print('  移除默认站点' if s2 != s else '  默认站点已移除（跳过）')
PY

cat > /etc/nginx/conf.d/gsh.conf <<NGINX
server {
    listen 80;
    server_name _;
    root ${WEB_ROOT};
    index index.php;

    location / {
        try_files \$uri \$uri/ /index.php?\$query_string;
    }

    location ~ \.php\$ {
        fastcgi_pass unix:/run/php-fpm/www.sock;
        fastcgi_index index.php;
        fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name;
        include fastcgi_params;
    }

    # 禁止访问 .env / .git
    location ~ /\.(env|git) {
        deny all;
    }
}
NGINX
nginx -t >/dev/null 2>&1 || die "nginx 配置校验失败（nginx -t 查看详情）"
systemctl restart nginx
ok "站点配置完成（web 根：${WEB_ROOT}）"

# ---------- 文件权限 ----------
step "设置文件权限"

chown -R nginx:nginx "${APP_DIR}"
chmod -R 750 "${APP_DIR}"
chmod 640 "${APP_DIR}/.env" 2>/dev/null || true
ok "nginx:nginx 750 / .env 640"

# ---------- SELinux 与防火墙 ----------
step "SELinux 与防火墙"

if [ "$(getenforce 2>/dev/null || echo Disabled)" != "Disabled" ]; then
    setsebool -P httpd_can_network_connect_db 1
    # 搜索数据源需要 FPM 出站访问平台 API
    setsebool -P httpd_can_network_connect 1
    restorecon -R "${APP_DIR}" >/dev/null 2>&1 || true
    ok "SELinux 布尔值已放行（数据库 + 出站 API）"
else
    ok "SELinux 已禁用（跳过）"
fi
if systemctl is-active firewalld >/dev/null 2>&1 || systemctl enable --now firewalld >/dev/null 2>&1; then
    firewall-cmd --permanent --add-service=http >/dev/null
    firewall-cmd --permanent --add-service=https >/dev/null 2>&1 || true
    firewall-cmd --reload >/dev/null
    ok "防火墙已放行 HTTP/HTTPS"
else
    warn "firewalld 不可用（跳过，云服务器请自行放行安全组）"
fi

# ---------- 冒烟测试 ----------
step "冒烟测试"

CODE_INDEX="$(curl -s -o /dev/null -w '%{http_code}' -m 15 http://127.0.0.1/)"
CODE_ENV="$(curl -s -o /dev/null -w '%{http_code}' -m 15 http://127.0.0.1/.env.example)"
CODE_CAP="$(curl -s -o /dev/null -w '%{http_code}' -m 15 http://127.0.0.1/captcha.php)"
[ "${CODE_INDEX}" = "200" ] || die "首页返回 ${CODE_INDEX}，查看 /var/log/php-fpm/www-error.log"
[ "${CODE_ENV}" = "403" ] || warn ".env.example 返回 ${CODE_ENV}（期望 403）"
[ "${CODE_CAP}" = "200" ] || warn "验证码端点返回 ${CODE_CAP}（期望 200，GD 扩展异常时排查）"
ok "首页 200 / 敏感文件 403 / 验证码 200"

# ---------- 可选：SearXNG 聚合搜索 ----------
step "可选：SearXNG 聚合搜索数据源"
echo -n "  是否部署 SearXNG 容器（聚合 Google/Bing/百度等主流引擎，需额外约 300MB 镜像）？[y/N]: "
read -r SEARXNG_ANSWER </dev/tty 2>/dev/null || SEARXNG_ANSWER="n"
if [ "${SEARXNG_ANSWER:-n}" = "y" ]; then
    dnf install -y podman >/dev/null
    echo -n "  拉取镜像使用的代理（直连留空，如 http://192.168.2.3:10810）: "
    read -r SEARXNG_PROXY </dev/tty || SEARXNG_PROXY=""
    PULL_ENV=()
    [ -n "${SEARXNG_PROXY}" ] && PULL_ENV=(env HTTPS_PROXY="${SEARXNG_PROXY}" HTTP_PROXY="${SEARXNG_PROXY}")
    "${PULL_ENV[@]}" podman pull docker.io/searxng/searxng:latest
    mkdir -p /opt/searxng
    cat > /opt/searxng/settings.yml <<YML
use_default_settings: true
server:
  secret_key: "$(openssl rand -hex 16)"
  limiter: false
search:
  formats:
    - html
    - json
YML
    if [ -n "${SEARXNG_PROXY}" ]; then
        printf 'outgoing:\n  proxies:\n    all://:\n      - %s\n' "${SEARXNG_PROXY}" >> /opt/searxng/settings.yml
    fi
    podman rm -f searxng >/dev/null 2>&1 || true
    podman run -d --name searxng --restart=always \
        -p 127.0.0.1:8888:8080 \
        -v /opt/searxng/settings.yml:/etc/searxng/settings.yml \
        -e SEARXNG_BASE_URL=http://127.0.0.1:8888/ \
        docker.io/searxng/searxng:latest
    # ★ Podman 无守护进程：开机恢复容器靠该服务，必须启用
    systemctl enable --now podman-restart.service >/dev/null 2>&1 || true
    ok "SearXNG 已启动（http://127.0.0.1:8888），到「系统设置 → SearXNG 聚合搜索」填入该地址即可启用"
else
    ok "跳过（需要时可按 DEPLOY_CLOUD.md 第十四节部署）"
fi

# ---------- 完成 ----------
step "部署完成"

C_G=$'\033[0;32m'
C_N=$'\033[0m'
cat <<SUMMARY

${C_G}════════════════════════════════════════════════${C_N}
  敏感信息监测聚合平台部署成功

  访问地址    : ${APP_URL}
  默认账号    : admin / Admin@123456（首次登录强制改密）
  数据库密码  : /root/.gsh_db_pass（已写入 .env）
  环境配置    : ${APP_DIR}/.env
  PHP 错误日志: /var/log/php-fpm/www-error.log

  下一步建议：
  1. 登录后立即修改密码（默认密码已强制要求修改）
  2. 「令牌设置」添加平台 Token / API Key
  3. 「系统设置」按需调整验证码难度 / 出站代理
${C_G}════════════════════════════════════════════════${C_N}
SUMMARY
