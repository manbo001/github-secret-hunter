<?php
declare(strict_types=1);

/**
 * 多数据源搜索聚合（数据源注册表 + 适配器）
 *
 * 新增数据源只需两步：
 *  1. 在 SOURCES 注册表登记条目（label / kind / token / 各项上限）
 *  2. 在 search() 的 match 中挂一个适配器方法，把响应归一化为统一 items 结构
 * 任务分页、去重、复查、通知、导出全部复用既有链路。
 *
 * kind 说明：
 *  - code : 代码级搜索（GitHub / Sourcegraph / grep.app），结果含仓库、文件路径、命中片段
 *  - repo : 仓库线索级（Gitee / GitCode），匹配仓库名与描述
 *  - web  : 网页级搜索（SearXNG / Google CSE / Brave），结果为网页标题、URL、摘要；
 *           入库映射：repo_full_name=站点域名，file_path=页面标题，match_snippet=摘要
 *
 * token 说明（令牌模式）：
 *  - required : 必须绑定令牌/Key（GitHub、Gitee、GitCode、Google CSE、Brave）
 *  - optional : 可绑定令牌提升配额，也可匿名搜索（Sourcegraph；代码支持绑定，界面默认匿名）
 *  - none     : 无需令牌（grep.app、SearXNG）
 *
 * 统一返回结构：{total_count:int, items:array, error:?string, retry_after:int}
 * items 统一归一化：repository.full_name / path / html_url / text_matches(片段) / score
 */
class PlatformSearch
{
    /**
     * 数据源注册表
     * max_total：单查询可获取的结果上限（0 = 平台无硬上限）；split：命中超上限时是否参与大查询拆分
     * monitor：是否支持仓库提交监控（须有 commits API）
     */
    public const SOURCES = [
        'github' => [
            'label' => 'GitHub', 'kind' => 'code', 'token' => 'required',
            'base' => 'https://api.github.com', 'per_page_cap' => 100,
            'max_pages' => 10, 'max_total' => 1000, 'split' => true, 'monitor' => true,
        ],
        'gitee' => [
            'label' => 'Gitee', 'kind' => 'repo', 'token' => 'required',
            'base' => 'https://gitee.com/api/v5', 'per_page_cap' => 100,
            'max_pages' => 10, 'max_total' => 1000, 'split' => true, 'monitor' => true,
        ],
        'gitcode' => [
            'label' => 'GitCode', 'kind' => 'repo', 'token' => 'required',
            'base' => 'https://api.gitcode.com/api/v5', 'per_page_cap' => 50,
            'max_pages' => 100, 'max_total' => 0, 'split' => false, 'monitor' => true,
        ],
        'sourcegraph' => [
            'label' => 'Sourcegraph', 'kind' => 'code', 'token' => 'optional',
            'base' => 'https://sourcegraph.com', 'per_page_cap' => 100,
            'max_pages' => 10, 'max_total' => 1000, 'split' => false, 'monitor' => false,
        ],
        'grepapp' => [
            'label' => 'grep.app', 'kind' => 'code', 'token' => 'none',
            'base' => 'https://grep.app', 'per_page_cap' => 100,
            'max_pages' => 10, 'max_total' => 1000, 'split' => false, 'monitor' => false,
        ],
        'searxng' => [
            'label' => 'SearXNG 聚合', 'kind' => 'web', 'token' => 'none',
            'base' => '', // 自托管，运行时从 app_settings.searxng_url 读取
            'per_page_cap' => 20,
            'max_pages' => 10, 'max_total' => 0, 'split' => false, 'monitor' => false,
        ],
        'google_cse' => [
            'label' => 'Google 搜索', 'kind' => 'web', 'token' => 'required',
            'base' => 'https://www.googleapis.com', 'per_page_cap' => 10,
            'max_pages' => 10, 'max_total' => 100, 'split' => false, 'monitor' => false,
        ],
        'brave' => [
            'label' => 'Brave 搜索', 'kind' => 'web', 'token' => 'required',
            'base' => 'https://api.search.brave.com', 'per_page_cap' => 20,
            // Brave 官方限制 offset ≤ 9（结果序号，非页号）→ 单查询实际可取回约 29 条
            'max_pages' => 10, 'max_total' => 30, 'split' => false, 'monitor' => false,
        ],
    ];

    /** 需要令牌的代码托管平台（令牌页/仓库监控可选的平台） */
    public static function tokenedSources(): array {
        return array_filter(self::SOURCES, static fn(array $s): bool => $s['token'] === 'required');
    }

    /** 支持仓库提交监控的平台 */
    public static function monitorSources(): array {
        return array_filter(self::SOURCES, static fn(array $s): bool => !empty($s['monitor']));
    }

    public static function source(string $platform): ?array {
        return self::SOURCES[$platform] ?? null;
    }

    public static function label(string $platform): string {
        return self::SOURCES[$platform]['label'] ?? $platform;
    }

    public static function perPageCap(string $platform): int {
        return (int)(self::SOURCES[$platform]['per_page_cap'] ?? 100);
    }

    /** 单查询页数上限 */
    public static function maxPages(string $platform): int {
        return (int)(self::SOURCES[$platform]['max_pages'] ?? 10);
    }

    /** 单查询结果总数上限（0 = 无硬上限，如 GitCode） */
    public static function maxTotal(string $platform): int {
        return (int)(self::SOURCES[$platform]['max_total'] ?? 1000);
    }

    /** 命中超上限时是否参与 language 拆分（拆分语法仅 GitHub/Gitee 支持） */
    public static function supportsSplit(string $platform): bool {
        return !empty(self::SOURCES[$platform]['split']);
    }

    /** 令牌模式：required / optional / none */
    public static function tokenMode(string $platform): string {
        return (string)(self::SOURCES[$platform]['token'] ?? 'required');
    }

    /** 是否支持仓库提交监控 */
    public static function canMonitor(string $platform): bool {
        return !empty(self::SOURCES[$platform]['monitor']);
    }

    /**
     * 内置平台 API 域名白名单（固定常量，非用户输入）。
     * Security::getAllowedHosts 会把 .env 白名单与本列表合并，
     * 使新增数据源开箱可用，无需用户手改 .env。
     */
    public static function builtinApiHosts(): array {
        $hosts = [];
        foreach (self::SOURCES as $src) {
            $host = strtolower((string)parse_url((string)$src['base'], PHP_URL_HOST));
            if ($host !== '') {
                $hosts[] = $host;
            }
        }
        return $hosts;
    }

    /**
     * 统一搜索入口
     */
    public static function search(string $platform, string $token, string $query, int $perPage, int $page): array {
        return match ($platform) {
            'gitee', 'gitcode' => self::v5Search(self::SOURCES[$platform]['base'], $token, $query, $perPage, $page, $platform),
            'sourcegraph' => self::sourcegraphSearch($token, $query, $perPage, $page),
            'grepapp' => self::grepAppSearch($query, $perPage, $page),
            'searxng' => self::searxngSearch($query, $perPage, $page),
            'google_cse' => self::googleCseSearch($token, $query, $perPage, $page),
            'brave' => self::braveSearch($token, $query, $perPage, $page),
            default => (new GitHubClient($token))->searchCode($query, $perPage, $page),
        };
    }

    /**
     * 出站代理 curl 选项（app_settings.github_proxy，JSON；密码 AES 加密）。
     * 作用于 GitHub 与全部境外数据源（Sourcegraph/grep.app/Google/Brave）；
     * Gitee/GitCode（国内站）与 SearXNG（自托管）始终直连。
     */
    public static function proxyCurlOptions(): array {
        $opts = [];
        try {
            $cfg = Settings::get('github_proxy', '');
        } catch (Throwable $e) {
            return $opts;
        }
        if ($cfg === '') {
            return $opts;
        }
        $p = json_decode($cfg, true);
        if (!is_array($p) || ($p['type'] ?? 'none') === 'none' || empty($p['host']) || empty($p['port'])) {
            return $opts;
        }
        $scheme = match ($p['type']) {
            'socks5' => 'socks5h://',   // 域名解析也走代理，避免本地 DNS 污染
            'https'  => 'https://',
            default  => 'http://',
        };
        $opts[CURLOPT_PROXY] = $scheme . $p['host'] . ':' . (int)$p['port'];
        if (!empty($p['user'])) {
            $opts[CURLOPT_PROXYAUTH] = CURLAUTH_BASIC;
            $pass = '';
            if (!empty($p['pass_enc'])) {
                try {
                    $pass = Crypto::decrypt($p['pass_enc']);
                } catch (Throwable $e) {
                    $pass = '';
                }
            }
            $opts[CURLOPT_PROXYUSERPWD] = $p['user'] . ':' . $pass;
        }
        return $opts;
    }

    /**
     * 统一最近 N 条提交（新→旧，仓库监控用；仅 monitor 平台会调用）
     * 返回：{commits:array, error:?string, retry_after:int}
     * commits 每项：{sha, message, author, committed_at, html_url}
     */
    public static function recentCommits(string $platform, string $token, string $repo, int $limit = 10): array {
        return match ($platform) {
            'gitee', 'gitcode' => self::v5RecentCommits(self::SOURCES[$platform]['base'], $token, $repo, $limit, $platform),
            default => (new GitHubClient($token))->getRecentCommits($repo, $limit),
        };
    }

    // ================================================================
    // Sourcegraph 适配器（公共代码搜索，聚合 GitHub/GitLab/Bitbucket 等）
    // API: GET /-.api/search/stream?q=...（SSE 流式响应）
    // 分页：查询串内嵌 count:N offset:M 限定符
    // ================================================================
    private static function sourcegraphSearch(string $token, string $query, int $perPage, int $page): array {
        $fail = fn(string $err, int $retryAfter = 0, bool $authFailed = false) => ['total_count' => 0, 'items' => [], 'error' => $err, 'retry_after' => $retryAfter, 'auth_failed' => $authFailed];

        $perPage = max(1, min(100, $perPage));
        $offset = (max(1, $page) - 1) * $perPage;
        // Sourcegraph 查询语法：count/offset 作为查询限定符内嵌在 q 中
        $q = $query . ' count:' . $perPage . ' offset:' . $offset;
        $url = self::SOURCES['sourcegraph']['base'] . '/.api/search/stream?' . http_build_query(['q' => $q]);

        if (!Security::isAllowedHost($url)) {
            return $fail('目标域名不在白名单内。');
        }

        $headers = ['Accept: text/event-stream'];
        if ($token !== '') {
            $headers[] = 'Authorization: Bearer ' . $token;
        }

        $resp = self::httpGet($url, self::SOURCES['sourcegraph']['base'], $headers, false, true);
        if ($resp['error'] !== null) {
            return $fail($resp['error'], $resp['retry_after'], (bool)($resp['auth_failed'] ?? false));
        }

        // 解析 SSE：event: matches（结果）/ event: progress（计数）/ event: done
        $items = [];
        $matchCount = 0;
        $pending = 0;
        foreach (preg_split('/\r?\n\r?\n/', $resp['body']) as $block) {
            $event = '';
            $data = '';
            foreach (preg_split('/\r?\n/', $block) as $line) {
                if (str_starts_with($line, 'event:')) {
                    $event = trim(substr($line, 6));
                } elseif (str_starts_with($line, 'data:')) {
                    $data .= trim(substr($line, 5));
                }
            }
            if ($data === '') {
                continue;
            }
            if ($event === 'matches') {
                $arr = json_decode($data, true);
                if (!is_array($arr)) {
                    continue;
                }
                foreach ($arr as $m) {
                    if (!is_array($m)) {
                        continue;
                    }
                    $repo = (string)($m['repository'] ?? '');
                    $path = (string)($m['path'] ?? '');
                    if ($repo === '' || $path === '') {
                        continue;
                    }
                    // 命中行预览作为片段（比整段 hunk 内容精准且小）
                    $snippet = '';
                    $lineNo = 0;
                    foreach (($m['lineMatches'] ?? []) as $lm) {
                        if (!is_array($lm)) {
                            continue;
                        }
                        $snippet .= (string)($lm['preview'] ?? '') . "\n";
                        if ($lineNo === 0) {
                            $lineNo = (int)($lm['lineNumber'] ?? 0) + 1; // lineNumber 0 基
                        }
                    }
                    // 源码页深链：https://sourcegraph.com/{repo}/-/blob/{path}?L{line}
                    $urlPath = implode('/', array_map('rawurlencode', explode('/', $repo)))
                        . '/-/blob/'
                        . implode('/', array_map('rawurlencode', explode('/', $path)));
                    $items[] = [
                        'repository'   => ['full_name' => $repo],
                        'path'         => $path,
                        'html_url'     => 'https://sourcegraph.com/' . $urlPath . ($lineNo > 0 ? '?L' . $lineNo : ''),
                        'text_matches' => [['fragment' => $snippet]],
                        'score'        => null,
                    ];
                }
            } elseif ($event === 'progress') {
                $p = json_decode($data, true);
                if (is_array($p)) {
                    $p = $p[0] ?? $p;
                    $matchCount = (int)($p['matchCount'] ?? $matchCount);
                    $pending = (int)($p['pendingCount'] ?? $pending);
                }
            }
        }

        // total 估算：本页累计命中 + 待处理批次数（pending>0 表示后端还有结果未吐出）
        $totalCount = $offset + $matchCount + ($pending > 0 ? $pending : 0);
        return ['total_count' => $totalCount, 'items' => $items, 'error' => null, 'retry_after' => 0];
    }

    // ================================================================
    // grep.app 适配器（公共代码搜索，跨数十万 GitHub 仓库）
    // API: GET /api/search?q=...&page=N；响应兼容两种形态：
    //   旧版 {hits:{hits:[{repo:{raw},path:{raw},content:{raw}}]},total}
    //   新版字段可能为扁平字符串，解析时统一做取值容错
    // ================================================================
    private static function grepAppSearch(string $query, int $perPage, int $page): array {
        $fail = fn(string $err, int $retryAfter = 0, bool $authFailed = false) => ['total_count' => 0, 'items' => [], 'error' => $err, 'retry_after' => $retryAfter, 'auth_failed' => $authFailed];

        // 取一页原始数据再本地截断（接口无 per_page 参数，按其默认页大小返回）
        $url = self::SOURCES['grepapp']['base'] . '/api/search?' . http_build_query([
            'q'    => $query,
            'page' => max(1, $page),
        ]);

        if (!Security::isAllowedHost($url)) {
            return $fail('目标域名不在白名单内。');
        }

        $resp = self::httpGet($url, self::SOURCES['grepapp']['base'], [], false, true);
        if ($resp['error'] !== null) {
            return $fail($resp['error'], $resp['retry_after'], (bool)($resp['auth_failed'] ?? false));
        }

        $data = json_decode($resp['body'], true);
        if (!is_array($data)) {
            return $fail('平台 API 响应格式错误。');
        }

        // 字段取值容错：{raw: x} 包装或扁平字符串
        $rawOf = static function ($field): string {
            if (is_array($field)) {
                return (string)($field['raw'] ?? '');
            }
            return (string)$field;
        };

        $hits = $data['hits'] ?? [];
        $list = is_array($hits) ? ($hits['hits'] ?? []) : [];
        if (!is_array($list)) {
            $list = [];
        }

        $items = [];
        foreach (array_slice($list, 0, max(1, $perPage)) as $h) {
            if (!is_array($h)) {
                continue;
            }
            $repo = $rawOf($h['repo'] ?? '');
            $path = $rawOf($h['path'] ?? '');
            if ($repo === '' || $path === '') {
                continue;
            }
            // 片段：命中行预览优先，回退内容摘要（去掉高亮标记）
            $snippet = '';
            if (isset($h['line_matches']) && is_array($h['line_matches'])) {
                foreach ($h['line_matches'] as $lm) {
                    $snippet .= (is_array($lm) ? ($lm['preview'] ?? '') : (string)$lm) . "\n";
                }
            }
            if ($snippet === '') {
                $content = $rawOf($h['content'] ?? '');
                $snippet = mb_substr(strip_tags($content), 0, 500);
            }
            // 深链到源仓库文件（grep.app 索引 GitHub 仓库，HEAD 分支稳定可用）；
            // html_url 同时充当 (task_id, html_url) 唯一索引的去重键，必须逐条唯一
            $items[] = [
                'repository'   => ['full_name' => $repo],
                'path'         => $path,
                'html_url'     => 'https://github.com/' . $repo . '/blob/HEAD/' . implode('/', array_map('rawurlencode', explode('/', $path))),
                'text_matches' => [['fragment' => $snippet]],
                'score'        => null,
            ];
        }

        $total = is_array($hits) ? ($hits['total'] ?? 0) : 0;
        if (is_array($total)) {
            $total = (int)($total['value'] ?? 0);
        }
        $totalCount = (int)$total;
        // 接口对 total 可能缺省：有整页结果时假定还有下一页，翻空后自然收敛
        if ($totalCount <= 0 && count($items) > 0) {
            $totalCount = max(1, $page) * max(count($items), $perPage);
        }
        return ['total_count' => $totalCount, 'items' => $items, 'error' => null, 'retry_after' => 0];
    }

    // ================================================================
    // SearXNG 适配器（自托管元搜索，聚合 Google/Bing/百度/DDG 等主流引擎）
    // API: GET {base}/search?q=...&format=json&pageno=N（需在 SearXNG settings.yml 开启 json 格式）
    // 基址由管理员在「系统设置」配置（app_settings.searxng_url）；
    // 属显式配置的自托管服务，不走公网白名单（配置动作本身就是授权）
    // ================================================================
    private static function searxngBaseUrl(): ?string {
        $url = trim(Settings::get('searxng_url', ''));
        if ($url === '') {
            return null;
        }
        $scheme = strtolower((string)parse_url($url, PHP_URL_SCHEME));
        $host = parse_url($url, PHP_URL_HOST);
        if (!in_array($scheme, ['http', 'https'], true) || $host === null || $host === '') {
            return null;
        }
        return rtrim($url, '/');
    }

    private static function searxngSearch(string $query, int $perPage, int $page): array {
        $fail = fn(string $err, int $retryAfter = 0, bool $authFailed = false) => ['total_count' => 0, 'items' => [], 'error' => $err, 'retry_after' => $retryAfter, 'auth_failed' => $authFailed];

        $base = self::searxngBaseUrl();
        if ($base === null) {
            return $fail('未配置 SearXNG 服务地址，请到「系统设置 → SearXNG 聚合搜索」配置。');
        }

        $url = $base . '/search?' . http_build_query([
            'q'        => $query,
            'format'   => 'json',
            'pageno'   => max(1, $page),
        ]);

        $resp = self::httpGet($url, $base);
        if ($resp['error'] !== null) {
            $err = $resp['error'];
            // 常见配置问题给出可操作的提示
            if (str_contains($err, 'HTTP 403')) {
                $err .= '（SearXNG 未开启 JSON 输出：settings.yml 中 search.formats 需包含 json）';
            }
            return $fail($err, $resp['retry_after'], (bool)($resp['auth_failed'] ?? false));
        }

        $data = json_decode($resp['body'], true);
        if (!is_array($data)) {
            return $fail('SearXNG 响应格式错误（确认已在 settings.yml 开启 json format）。');
        }

        $items = [];
        foreach (($data['results'] ?? []) as $r) {
            if (!is_array($r)) {
                continue;
            }
            $link = (string)($r['url'] ?? '');
            if ($link === '' || !str_starts_with(strtolower($link), 'http')) {
                continue;
            }
            $host = (string)(parse_url($link, PHP_URL_HOST) ?? '');
            // 网页级结果入库映射：域名=仓库位、标题=文件路径位、摘要=命中片段
            $items[] = [
                'repository'   => ['full_name' => $host !== '' ? $host : '(未知站点)'],
                'path'         => mb_substr((string)($r['title'] ?? ''), 0, 500),
                'html_url'     => $link,
                'text_matches' => [['fragment' => (string)($r['content'] ?? '')]],
                'score'        => null,
            ];
        }

        $totalCount = (int)($data['number_of_results'] ?? 0);
        // 多数 SearXNG 实例 number_of_results 为 0，需按页内容估算：
        // 整页结果 → 假定还有下一页（total 多估一页），翻到短页/空页时自然收敛；
        // 短页 → 精确到已见条数，本页即最后一页。上限由注册表 max_pages 兜底
        if ($totalCount <= 0 && count($items) > 0) {
            if (count($items) >= max(1, $perPage)) {
                $totalCount = $page * count($items) + $perPage;
            } else {
                $totalCount = ($page - 1) * max(1, $perPage) + count($items);
            }
        }
        return ['total_count' => $totalCount, 'items' => $items, 'error' => null, 'retry_after' => 0];
    }

    /** SearXNG 连通性自检（系统设置页测试按钮用） */
    public static function testSearxng(): array {
        $base = self::searxngBaseUrl();
        if ($base === null) {
            return ['ok' => false, 'message' => '请先填写并保存 SearXNG 服务地址（例如 http://127.0.0.1:8080）。'];
        }
        $res = self::searxngSearch('github', 10, 1);
        if ($res['error'] !== null) {
            return ['ok' => false, 'message' => $res['error']];
        }
        return ['ok' => true, 'message' => 'SearXNG 连通正常，本次测试返回 ' . count($res['items']) . ' 条结果。'];
    }

    // ================================================================
    // Google Programmable Search Engine 适配器（官方 JSON API）
    // GET /customsearch/v1?key=&cx=&q=&num=10&start=N；单查询上限 100 条（start≤91）
    // 令牌存储格式："API_KEY|CX"（密钥|搜索引擎 ID），存于 github_tokens.token_encrypted
    // ================================================================
    private static function googleCseSearch(string $token, string $query, int $perPage, int $page): array {
        $fail = fn(string $err, int $retryAfter = 0, bool $authFailed = false) => ['total_count' => 0, 'items' => [], 'error' => $err, 'retry_after' => $retryAfter, 'auth_failed' => $authFailed];

        $parts = explode('|', $token, 2);
        $key = trim((string)($parts[0] ?? ''));
        $cx = trim((string)($parts[1] ?? ''));
        if ($key === '' || $cx === '') {
            return $fail('Google CSE 令牌格式应为 API_KEY|CX，请到「令牌设置」重新录入。');
        }

        // num 上限 10、start 上限 91（即单查询最多 100 条）
        $num = max(1, min(10, $perPage));
        $start = (max(1, $page) - 1) * $num + 1;
        if ($start > 91) {
            return ['total_count' => 0, 'items' => [], 'error' => null, 'retry_after' => 0];
        }

        $url = self::SOURCES['google_cse']['base'] . '/customsearch/v1?' . http_build_query([
            'key'  => $key,
            'cx'   => $cx,
            'q'    => $query,
            'num'  => $num,
            'start' => $start,
        ]);

        if (!Security::isAllowedHost($url)) {
            return $fail('目标域名不在白名单内。');
        }

        $resp = self::httpGet($url, self::SOURCES['google_cse']['base'], [], false, true);
        if ($resp['error'] !== null) {
            return $fail($resp['error'], $resp['retry_after'], (bool)($resp['auth_failed'] ?? false));
        }

        $data = json_decode($resp['body'], true);
        if (!is_array($data)) {
            return $fail('Google API 响应格式错误。');
        }

        // API 错误体（quota/权限等）：{error:{code,message}}
        if (isset($data['error']) && is_array($data['error'])) {
            $code = (int)($data['error']['code'] ?? 0);
            $msg = mb_substr((string)($data['error']['message'] ?? ''), 0, 200);
            if ($code === 429) {
                return $fail('Google CSE 配额耗尽，请稍后再试。' . ($msg !== '' ? '（' . $msg . '）' : ''), 60);
            }
            return $fail('Google CSE 请求失败' . ($msg !== '' ? ": {$msg}" : '。'));
        }

        $items = [];
        foreach (($data['items'] ?? []) as $r) {
            if (!is_array($r)) {
                continue;
            }
            $link = (string)($r['link'] ?? '');
            if ($link === '' || !str_starts_with(strtolower($link), 'http')) {
                continue;
            }
            $items[] = [
                'repository'   => ['full_name' => (string)($r['displayLink'] ?? '(未知站点)')],
                'path'         => mb_substr((string)($r['title'] ?? ''), 0, 500),
                'html_url'     => $link,
                'text_matches' => [['fragment' => (string)($r['snippet'] ?? '')]],
                'score'        => null,
            ];
        }

        $totalCount = (int)($data['searchInformation']['totalResults'] ?? 0);
        if ($totalCount <= 0 && count($items) > 0) {
            $totalCount = $start + count($items); // 有结果但缺总数：按已见条数推进
        }
        return ['total_count' => $totalCount, 'items' => $items, 'error' => null, 'retry_after' => 0];
    }

    // ================================================================
    // Brave Search 适配器（官方 API，独立索引）
    // GET /res/v1/web/search?q=&count=&offset=，头 X-Subscription-Token
    // count≤20；offset 为结果序号且官方上限 9 → 单查询实际可取回约 29 条
    // （page 1 取 offset 0 的整页；page 2 的 offset 已越界，本适配器直接返回空成功，
    //  TaskWorker 依据 total=0 收敛结束，不会发起多余请求）；免费档 2000 次/月
    // ================================================================
    private static function braveSearch(string $token, string $query, int $perPage, int $page): array {
        $fail = fn(string $err, int $retryAfter = 0, bool $authFailed = false) => ['total_count' => 0, 'items' => [], 'error' => $err, 'retry_after' => $retryAfter, 'auth_failed' => $authFailed];

        $count = max(1, min(20, $perPage));
        $offset = (max(1, $page) - 1) * $count;
        if ($offset > 9) {
            return ['total_count' => 0, 'items' => [], 'error' => null, 'retry_after' => 0];
        }

        $url = self::SOURCES['brave']['base'] . '/res/v1/web/search?' . http_build_query([
            'q'      => $query,
            'count'  => $count,
            'offset' => $offset,
        ]);

        if (!Security::isAllowedHost($url)) {
            return $fail('目标域名不在白名单内。');
        }

        $resp = self::httpGet($url, self::SOURCES['brave']['base'], [
            'Accept: application/json',
            'X-Subscription-Token: ' . $token,
        ], false, true);
        if ($resp['error'] !== null) {
            return $fail($resp['error'], $resp['retry_after'], (bool)($resp['auth_failed'] ?? false));
        }

        $data = json_decode($resp['body'], true);
        if (!is_array($data)) {
            return $fail('Brave API 响应格式错误。');
        }

        $items = [];
        foreach (($data['web']['results'] ?? []) as $r) {
            if (!is_array($r)) {
                continue;
            }
            $link = (string)($r['url'] ?? '');
            if ($link === '' || !str_starts_with(strtolower($link), 'http')) {
                continue;
            }
            $host = (string)(parse_url($link, PHP_URL_HOST) ?? '');
            $items[] = [
                'repository'   => ['full_name' => $host !== '' ? $host : '(未知站点)'],
                'path'         => mb_substr((string)($r['title'] ?? ''), 0, 500),
                'html_url'     => $link,
                'text_matches' => [['fragment' => (string)($r['description'] ?? '')]],
                'score'        => null,
            ];
        }

        $totalCount = (int)($data['web']['total'] ?? 0);
        if ($totalCount <= 0 && count($items) > 0) {
            $totalCount = $offset + count($items);
        }
        return ['total_count' => $totalCount, 'items' => $items, 'error' => null, 'retry_after' => 0];
    }

    // ================================================================
    // v5 风格适配器（gitee/gitcode，沿用原有实现）
    // ================================================================

    /**
     * v5 风格最近 N 条提交（gitee/gitcode 通用）
     * GitCode 特殊性：owner 命名空间可含斜杠（如 gh_mirrors/na/xxx 三段路径），
     * 需将 owner 部分 URL 编码并以 PATH_AS_IS 发送，否则路由 404
     */
    private static function v5RecentCommits(string $base, string $token, string $repo, int $limit, string $platform): array {
        $fail = fn(string $err, int $retryAfter = 0, bool $authFailed = false) => ['commits' => [], 'error' => $err, 'retry_after' => $retryAfter, 'auth_failed' => $authFailed];

        $repoPath = $repo;
        if ($platform === 'gitcode' && str_contains($repo, '/')) {
            $pos = strrpos($repo, '/');
            $ownerPath = substr($repo, 0, $pos);
            $repoName = substr($repo, $pos + 1);
            $repoPath = rawurlencode($ownerPath) . '/' . rawurlencode($repoName);
        }

        $url = $base . '/repos/' . $repoPath . '/commits?per_page=' . max(1, min(100, $limit));
        $extraHeaders = [];
        if ($token !== '') {
            if ($platform === 'gitcode') {
                $extraHeaders = ['PRIVATE-TOKEN: ' . $token];
            } else {
                $url .= '&access_token=' . urlencode($token);
            }
        }

        if (!Security::isAllowedHost($url)) {
            return $fail('目标域名不在白名单内。');
        }

        $resp = self::httpGet($url, $base, $extraHeaders, true);
        if ($resp['error'] !== null) {
            return $fail($resp['error'], $resp['retry_after'], (bool)($resp['auth_failed'] ?? false));
        }

        $data = json_decode($resp['body'], true);
        if (!is_array($data)) {
            return $fail('平台 API 响应格式错误。');
        }

        $commits = [];
        foreach ($data as $c) {
            if (!is_array($c) || !isset($c['sha'])) { continue; }
            $commits[] = [
                'sha'          => (string)$c['sha'],
                'message'      => mb_substr((string)($c['commit']['message'] ?? ''), 0, 500),
                'author'       => mb_substr((string)($c['commit']['author']['name'] ?? ($c['author']['login'] ?? '')), 0, 100),
                'committed_at' => (string)($c['commit']['author']['date'] ?? ''),
                'html_url'     => (string)($c['html_url'] ?? ''),
            ];
        }
        return ['commits' => $commits, 'error' => null, 'retry_after' => 0];
    }

    /**
     * v5 风格仓库搜索（gitee/gitcode 通用）
     * 鉴权差异：gitee 用 access_token 查询参数；gitcode 用 PRIVATE-TOKEN 请求头
     */
    private static function v5Search(string $base, string $token, string $query, int $perPage, int $page, string $platform): array {
        $fail = fn(string $err, int $retryAfter = 0, bool $authFailed = false) => ['total_count' => 0, 'items' => [], 'error' => $err, 'retry_after' => $retryAfter, 'auth_failed' => $authFailed];

        $url = $base . '/search/repositories?' . http_build_query([
            'q'        => $query,
            'per_page' => max(1, min(self::perPageCap($platform), $perPage)),
            'page'     => max(1, $page),
        ]);
        $extraHeaders = [];
        if ($token !== '') {
            if ($platform === 'gitcode') {
                $extraHeaders[] = 'PRIVATE-TOKEN: ' . $token;
            } else {
                $url .= '&access_token=' . urlencode($token);
            }
        }

        if (!Security::isAllowedHost($url)) {
            return $fail('目标域名不在白名单内。');
        }

        $resp = self::httpGet($url, $base, $extraHeaders);
        if ($resp['error'] !== null) {
            return $fail($resp['error'], $resp['retry_after'], (bool)($resp['auth_failed'] ?? false));
        }

        $data = json_decode($resp['body'], true);
        if (!is_array($data)) {
            return $fail('平台 API 响应格式错误。');
        }

        // v5 搜索响应：数组（总数在响应头 Total-Count，兼容 items 直接为数组或 {data:[]} 包装）
        $list = $data;
        if (isset($data['data']) && is_array($data['data'])) {
            $list = $data['data'];
        }
        $totalCount = (int)($resp['headers']['total-count'] ?? count($list));

        $items = [];
        foreach ($list as $r) {
            if (!is_array($r)) {
                continue;
            }
            $fullName = (string)($r['full_name'] ?? ($r['path_with_namespace'] ?? ''));
            if ($fullName === '') {
                continue;
            }
            $items[] = [
                'repository'   => ['full_name' => $fullName],
                'path'         => '',
                'html_url'     => (string)($r['html_url'] ?? $r['web_url'] ?? ($r['http_url_to_repo'] ?? '')),
                'text_matches' => [['fragment' => (string)($r['description'] ?? '')]],
                'score'        => null,
            ];
        }

        return ['total_count' => $totalCount, 'items' => $items, 'error' => null, 'retry_after' => 0];
    }

    /**
     * 通用 GET（弱网加固与 GitHubClient 一致：90s 总超时 + 低速判定 + HTTP/1.1）
     * 注意：SSRF 白名单校验由各适配器在拼装 URL 后自行调用 Security::isAllowedHost；
     * SearXNG 例外——基址是管理员显式配置的自托管服务，不走公网白名单。
     * $useProxy=true 时应用系统设置的出站代理（境外数据源；Gitee/GitCode/SearXNG 传 false 直连）
     */
    private static function httpGet(string $url, string $base, array $extraHeaders = [], bool $pathAsIs = false, bool $useProxy = false): array {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER         => true,
            CURLOPT_TIMEOUT        => max(30, (int)($GLOBALS['config']['github']['api_timeout'] ?? 90)),
            // 走代理时链路首拨可能较慢（远程节点拨号），放宽连接超时吸收抖动；总超时仍受 90s 约束
            CURLOPT_CONNECTTIMEOUT => $useProxy ? 30 : 15,
            CURLOPT_LOW_SPEED_LIMIT => 1024,
            CURLOPT_LOW_SPEED_TIME => 30,
            CURLOPT_HTTP_VERSION   => CURL_HTTP_VERSION_1_1,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_USERAGENT      => 'SecretMonitor-Aggregator',
        ]);
        // GitCode 的 owner 命名空间含 %2F 编码斜杠，需禁止 curl 做 URL 规范化
        if ($pathAsIs) {
            curl_setopt($ch, CURLOPT_PATH_AS_IS, true);
        }
        if ($extraHeaders) {
            // UA 由 CURLOPT_USERAGENT 单独设置，这里只附加鉴权/协商类头
            curl_setopt($ch, CURLOPT_HTTPHEADER, $extraHeaders);
        }
        if ($useProxy) {
            foreach (self::proxyCurlOptions() as $optKey => $optVal) {
                curl_setopt($ch, $optKey, $optVal);
            }
        }

        $response = curl_exec($ch);
        if ($response === false) {
            $err = curl_error($ch);
            curl_close($ch);
            return ['error' => '平台 API 请求失败: ' . $err, 'retry_after' => 0, 'body' => '', 'headers' => []];
        }
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $headerSize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $rawHeaders = substr((string)$response, 0, $headerSize);
        $body = substr((string)$response, $headerSize);
        curl_close($ch);

        // 解析响应头为小写键数组
        $headers = [];
        foreach (explode("\r\n", $rawHeaders) as $line) {
            if (str_contains($line, ':')) {
                [$k, $v] = explode(':', $line, 2);
                $headers[strtolower(trim($k))] = trim($v);
            }
        }

        if ($httpCode === 401) {
            // auth_failed：Token 失效（触发失效告警推送），与普通错误区分
            return ['error' => 'Token 无效或无权限。', 'retry_after' => 0, 'body' => $body, 'headers' => $headers, 'auth_failed' => true];
        }
        if ($httpCode === 404) {
            return ['error' => '仓库不存在或无权限访问。', 'retry_after' => 0, 'body' => $body, 'headers' => $headers];
        }
        if ($httpCode === 403 || $httpCode === 429) {
            // Retry-After 头存在时优先采用（Google/Brave 限流会带）
            $retryAfter = 60;
            if (preg_match('/retry-after:\s*(\d+)/i', $rawHeaders, $m)) {
                $retryAfter = max(1, (int)$m[1]);
            }
            $detail = '';
            $errData = json_decode($body, true);
            if (is_array($errData)) {
                $detail = (string)($errData['error_message'] ?? ($errData['messages'][0] ?? ''));
                $detail = mb_substr($detail, 0, 120);
            }
            return ['error' => "平台 API 速率限制 (HTTP {$httpCode})，请稍后再试。" . ($detail !== '' ? " {$detail}" : ''), 'retry_after' => $retryAfter, 'body' => $body, 'headers' => $headers];
        }
        if ($httpCode !== 200) {
            // 平台 400 类错误通常在响应体里带 error_message，透出便于排错
            $detail = '';
            $errData = json_decode($body, true);
            if (is_array($errData)) {
                $detail = (string)($errData['error_message'] ?? ($errData['messages'][0] ?? ''));
                $detail = mb_substr($detail, 0, 120);
            }
            return ['error' => "平台 API 请求失败 (HTTP {$httpCode})" . ($detail !== '' ? ": {$detail}" : '。'), 'retry_after' => 0, 'body' => $body, 'headers' => $headers];
        }

        return ['error' => null, 'retry_after' => 0, 'body' => $body, 'headers' => $headers];
    }
}
