# 敏感信息监测聚合平台

> 🛡️ 面向自有资产与授权场景的多平台敏感信息监测系统 —— 一台服务器 + 一条命令，开箱即用

![PHP](https://img.shields.io/badge/PHP-8.2%2B-777BB4?logo=php&logoColor=white)
![License](https://img.shields.io/badge/License-MIT-green)
![数据源](https://img.shields.io/badge/搜索数据源-8个-3565e0)
![部署](https://img.shields.io/badge/Rocky%209-一键部署-orange)

**这是什么？**
在你拥有授权的范围内，持续监测互联网上暴露的 Access Key、Token、密码、数据库配置等敏感信息：同一套关键词跑遍 **GitHub / Sourcegraph / grep.app / SearXNG（聚合 Google·Bing·百度）/ Google / Brave / Gitee / GitCode** 八个数据源，命中统一入库、去重、推送告警，并对指定仓库做提交级监控。

**为什么是它？**
不需要 Cron、不需要消息队列、不需要任何框架与 Composer——一台装好 LNMP 的服务器上 `sudo bash install.sh` 即可上线的单机系统。适合企业安全团队的资产巡检、红队授权测试的数据收集面监测，以及个人在自有代码资产上的泄露自查。

## 界面预览

| 总览仪表盘（服务器资源 + 命中趋势 + 平台分布） | 任务结果（平台筛选 + 命中片段 + 一键导出） |
|:---:|:---:|
| ![总览仪表盘](docs/screenshots/dashboard.png) | ![任务结果](docs/screenshots/results.png) |
| **任务管理**（后台拆分子查询进度可视化） | **任务下发**（多数据源选择 + 预设规则） |
| ![任务管理](docs/screenshots/tasks.png) | ![任务下发](docs/screenshots/search.png) |
| **系统设置**（站点外观 / 验证码 / 代理 / 告警可视化配置） | **登录页**（图形验证码，三档难度后台可调） |
| ![系统设置](docs/screenshots/settings.png) | ![登录页](docs/screenshots/login.png) |

## 项目优势

- **零依赖，单机即跑**——纯 PHP 8.2 + MySQL，无框架、无 Composer、无 Cron、无消息队列。后台任务随页面请求自动触发（`fastcgi_finish_request` + 条件 UPDATE 原子认领，并发不重复抓取），一台服务器装好 LNMP 就是全部
- **插件化多数据源**——8 个数据源开箱即用，覆盖代码级、仓库线索级、全网网页级三类视角；注册表加一条记录、挂一个适配器函数即可接入新源，分页、去重、复查、通知、导出全链路自动复用
- **突破平台 1000 条搜索上限**——命中数超限时自动按 `language` 一级拆分，超大切片再按文件 `size` 二级八等分，实测同一关键词的唯一命中覆盖从 840 条提升到 3400+ 条
- **令牌池负载均衡**——多 Token 按「最久未用」轮转，翻页速度等效叠加各 Token 的搜索配额；限流配额按「数据源 + 令牌」隔离计算，被限流时按平台建议时间自动退避，弱网链路智能超时
- **安全纵深设计**——CSP 脚本 nonce 白名单（内联事件零依赖）、CSRF 全覆盖、SSRF 出站白名单（IPv4/IPv6 内网段全拦截 + A/AAAA 双栈解析校验）、Token 与通知配置 AES-256-GCM 认证加密、bcrypt(cost=12)、图形验证码（三档难度后台可调、一次性使用）、防爆破锁定、审计日志敏感字段脱敏
- **通知不丢不炸**——钉钉 / 企业微信 / 飞书 / SMTP 四渠道，渠道级失败隔离与留痕；令牌失效与服务器资源告警固定模板 + CAS 冷却防轰炸，全渠道失败自动重试，搜索告警与仓库监控模板独立可自定义
- **自托管元搜索，无配额焦虑**——SearXNG 容器一条命令接入，一个数据源聚合 Google / Bing / 百度 / DuckDuckGo 等主流引擎；配合出站代理设置，受限网络环境下也能全源工作
- **开箱的运维观测**——仪表盘实时 CPU / 内存 / 磁盘 / 网络速率（纯 PHP 读 `/proc`，无 shell 调用），阈值告警推送；任务进度、通知发送日志、审计日志全链路留痕；数据保留期自动清理覆盖任务、结果、监控更新与各类日志

## 核心功能

### 多数据源聚合搜索

- **任务下发**：一套关键词选一个数据源发起检索——
  - **代码级**：GitHub（支持 `filename:`、`extension:` 等限定符与命中片段）、Sourcegraph（聚合 GitHub/GitLab/Bitbucket 等托管平台，支持 `file:` 与正则）、grep.app（跨数十万仓库）
  - **仓库线索级**：Gitee、GitCode（匹配仓库名与描述）
  - **全网网页级**：SearXNG（自托管元搜索，聚合 Google/Bing/百度/DuckDuckGo 等主流引擎，无配额）、Google Programmable Search（官方 API）、Brave Search（官方 API）
- **后台分页抓取**：任务提交即返回，抓取在响应后进行，翻页间隔自动遵守平台限速，被限流时按平台建议时间退避
- **令牌负载均衡**：同一用户配置多个 GitHub Token 时按"最久未用"轮转，翻页速度等效叠加各令牌的搜索配额；限流配额按数据源+令牌独立计算；免令牌数据源（Sourcegraph/grep.app/SearXNG）选择即搜
- **大查询自动拆分**：GitHub / Gitee 单次查询只能拿前 1000 条结果，命中超限后自动按 `language` 切分子查询、超大的切片再按文件 `size` 八等分细分，最多可覆盖数千条结果（实测同一关键词从 840 条提升到 3400+ 条唯一命中）
- **自动复查**：任务完成后按可配置间隔复查，只把新增结果入库并推送，存量不重复告警

### 仓库更新监控

- 对指定仓库定期拉取提交，两次检查间的多次提交全部捕获，发现新提交即入库并按需推送
- 平台不一致的令牌自动校验，令牌失效支持在监控列表直接换绑并立即重查

### 推送通知

- 钉钉、企业微信、飞书、SMTP 邮件四类渠道；搜索告警与仓库监控模板分开自定义
- **令牌失效告警**：任一渠道收到平台 401 即推送固定格式的失效告警，指明失效令牌与影响范围，6 小时冷却防轰炸，渠道全失败时下轮自动重试
- **服务器资源告警**：CPU / 内存 / 磁盘使用率阈值可配（0 = 关闭），磁盘支持全部分区或指定分区；每 5 分钟检查，触发后 30 分钟冷却

### 令牌生命周期管理

- **删除有预告**：删除令牌前确认框列出关联的仓库监控与进行中的搜索任务，影响面一目了然
- **失败可自愈**：删除令牌导致失败的搜索任务，在重新添加同平台令牌时自动复活并换绑到新令牌；悬空的仓库监控同样自动换绑并立即重查
- **手动有兜底**：失败任务一键「重试」，绑定令牌已悬空时自动改绑到该平台最新令牌；监控页支持随时手动换绑
- **失效有指引**：监控报令牌错误时，页内直接给出下一步操作（换绑或先去添加令牌）

### 服务器资源监测（总览页）

- 仪表盘实时展示 CPU 使用率、内存占用、各磁盘分区用量、网络上下行速率与累计流量、CPU 型号、核心数、负载与运行时长
- 每 5 秒自动刷新，进度条按水位变色（绿 / 黄 / 红）
- 纯 PHP 读取 `/proc` 实现，无 shell 调用、无额外依赖

### 其他

- **任务结果导出**：CSV / Excel / JSON，逐行流式输出（内存与结果量解耦），自动处理 CSV 公式注入
- **数据保留期**：按天自动清理过期任务、结果、监控更新与各类日志，无需 Cron
- **站点自定义**：主副标题、网站图标（PNG / JPG / ICO / WebP）后台可视化配置，浏览器标签页同步
- **账号安全**：登录图形验证码（三档难度）、登录防爆破锁定、会话不活动超时可配、改密后其他会话自动失效、部署期可用 `.env` 指定管理员用户名
- **亮暗主题**：跟随系统或手动切换，全站适配

## 环境要求

- PHP 8.2+（php-fpm，需 pdo_mysql、curl、openssl、mbstring、**gd**——登录验证码）
- MySQL 5.7+ / MariaDB 10.3+
- nginx 或 Apache（支持 SamWaf 等反代）
- Linux 服务器（服务器资源监测依赖 `/proc`，其余功能不限）

代码托管平台中 GitHub / Gitee / GitCode 需要有效 Token 才能发起对应平台的搜索；Sourcegraph / grep.app 无需令牌，SearXNG 需在「系统设置」配置自托管服务地址，Google / Brave 需在「令牌设置」录入 API Key。

## 快速开始

**方式一：一键脚本（Rocky Linux 9 / AlmaLinux 9 / CentOS 9，推荐）**

```bash
git clone https://github.com/<你的用户名>/github-secret-hunter.git
cd github-secret-hunter
sudo bash install.sh
```

脚本自动完成：LNMP 安装（PHP 8.2 + nginx + MariaDB + gd 验证码扩展）、建库导入、`.env` 随机密钥生成、
php-fpm/nginx 配置与安全加固（session 目录属主、错误日志预建、SELinux 出站放行、防火墙）、冒烟测试。
幂等可重复执行，已有 `.env` 与数据不会被覆盖；交互中可选部署 SearXNG 聚合搜索容器。

**方式二：手动部署（任意 Linux 发行版）**

```bash
git clone https://github.com/<你的用户名>/github-secret-hunter.git
cd github-secret-hunter

# 1. 配置环境变量
cp .env.example .env
vi .env    # 至少填 DB_USER / DB_PASS / APP_ENCRYPTION_KEY，可顺带配置 ADMIN_USER

# 2. 建库并导入表结构
mysql -u root -p -e "CREATE DATABASE github_secret_hunter CHARACTER SET utf8mb4;"
mysql -u root -p github_secret_hunter < sql/schema.sql

# 3. 权限与服务
chown -R www-data:www-data .
chmod 640 .env
systemctl restart php-fpm nginx
```

浏览器访问站点，用 `admin`（或 `.env` 中 `ADMIN_USER` 指定的用户名）/ `Admin@123456` 登录，首次登录强制修改密码。
详细步骤、常见坑（PHP-FPM 运行身份、时区、反代配置）见 [DEPLOY.md](DEPLOY.md)、[DEPLOY_CLOUD.md](DEPLOY_CLOUD.md)。

## 常用配置（.env）

| 配置项 | 说明 | 默认 |
|---|---|---|
| `APP_ENCRYPTION_KEY` | AES-256 密钥，加密存储平台 Token，更换后旧数据不可解密 | 必填 |
| `ADMIN_USER` | 部署时指定初始管理员用户名，替代默认 admin | admin |
| `APP_TIMEZONE` | PHP 时区，需与 MySQL 一致，否则日期统计错位 | Asia/Shanghai |
| `GITHUB_SEARCH_INTERVAL` | 翻页请求最小间隔（秒），过小会触发平台限流 | 7 |
| `RECHECK_INTERVAL_MINUTES` | 任务完成后自动复查新增的间隔（分钟），0 关闭 | 30 |
| `CAPTCHA_DIFFICULTY` | 登录验证码难度：easy / standard（6 位数字+字母，默认）/ hard，后台可动态调整 | standard |
| `CAPTCHA_TTL` | 验证码有效期（秒） | 300 |
| `SSRF_ALLOWED_HOSTS` | 出站请求域名白名单（数据源 API 域名已内置自动生效，此处追加通知渠道/SMTP 域名） | 常用通知域名 |

部署后的运行时配置（SearXNG 服务地址、告警阈值、数据保留期、会话超时、GitHub 代理、站点标题图标等）在「系统设置」页面修改，优先级高于 .env。

## 架构与安全设计

- **数据源注册表**：所有搜索源在 `PlatformSearch::SOURCES` 登记为适配器（名称/令牌模式/分页上限/是否参与拆分），新增数据源只需注册表加一条 + 挂一个适配器方法，分页、去重、复查、通知、导出全链路自动复用
- **后台任务**：页面响应后执行（`fastcgi_finish_request`），任务认领用条件 UPDATE 原子占位，并发请求不会重复抓取
- **全站防御**：预处理语句、输出统一转义、CSRF 全覆盖、CSP 脚本 nonce 白名单（内联事件零依赖）、SSRF 出站白名单、输入类型容错
- **密钥管理**：平台 Token 与通知配置 AES-256-GCM 加密入库，密码 bcrypt(cost=12)，日志中的认证凭据自动脱敏
- **通知可靠性**：渠道级失败隔离与日志留痕，冷却标记在成功送达后写入，避免告警被静默吞掉
- **数据保留期**：统一覆盖任务/结果、监控更新、审计日志、通知日志四类数据

## 常见问题

**需要什么样的网络环境？**
GitHub / Gitee / GitCode 直连即可；Google / Brave / Sourcegraph / grep.app 在受限网络下可在「系统设置」配置出站代理（对全部境外数据源生效）；SearXNG 自托管后由它聚合主流引擎，容器内也可配置引擎出站代理。

**没有添加任何 Token 能用吗？**
能。Sourcegraph、grep.app、SearXNG 三个数据源免令牌，选择即搜；其余平台在「令牌设置」录入 Token / API Key 后即可用。

**搜到的数据可以直接公开吗？**
**不能。** 监测结果仅用于授权范围内的响应与处置（联系泄露方、下架、修补自有配置），对外汇报与截图务必脱敏。

**会消耗平台配额吗？**
会。系统内置每令牌 25 次/分 + 全局 100 次/分限速，被限流时按平台建议时间自动退避；Google / Brave 消耗各自官方 API 配额（免费档 100 次/天、2000 次/月）。

**数据会无限膨胀吗？**
不会。数据保留期默认 90 天，自动清理任务、结果、监控更新、审计与通知日志（0 = 永久保留，可后台调整）。

**忘记管理员密码怎么办？**
有数据库权限时执行 `mysql -u gsh -p github_secret_hunter`，将 `users.password_hash` 更换为新 bcrypt 哈希即可；或重跑 `install.sh` 前删除数据库重建（会清空所有数据）。

## 目录结构

```
├── install.sh       # Rocky 9 一键部署脚本
├── config/          # 应用与数据库配置（从 .env 读取，不硬编码密钥）
├── includes/        # 核心类：认证、安全、验证码、数据源注册表与适配器、任务执行器、通知
├── public/          # Web 入口、验证码端点、状态 API、静态资源
├── docs/screenshots # 界面截图（README 引用）
├── sql/schema.sql   # 全量建表脚本（含默认数据与初始管理员）
├── sql/upgrade_web_search_sources.sql   # 存量部署升级脚本（扩展数据源枚举）
└── DEPLOY*.md       # 部署文档（含 SearXNG 容器部署）
```

## 免责声明

本工具仅用于**授权范围内**的安全审计与自有资产的敏感信息监测。

使用者需自行确保遵守目标平台（GitHub / Gitee / GitCode 等）的服务条款及相关法律法规，不得用于未授权的第三方数据收集。因使用本工具产生的任何后果由使用者自行承担。

## License

[MIT](LICENSE)
