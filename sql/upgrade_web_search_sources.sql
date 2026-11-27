-- ============================================
-- 升级脚本：扩展数据源枚举以支持全网搜索
-- 适用：已按旧版 schema.sql 建库的存量部署
-- 全新部署直接导入 schema.sql 即可，无需本脚本
--
-- 说明：MySQL/MariaDB 对 ENUM 追加枚举值是纯元数据变更，
--       瞬间完成且不重写表数据，可安全在线执行
-- ============================================

USE github_secret_hunter;

-- 令牌表：新增 Google CSE（令牌格式 API_KEY|CX）与 Brave（订阅 Token）
ALTER TABLE `github_tokens`
    MODIFY COLUMN `platform` ENUM('github','gitee','gitcode','google_cse','brave') NOT NULL DEFAULT 'github'
    COMMENT '所属平台（google_cse 令牌格式 API_KEY|CX）';

-- 搜索任务表：新增 Sourcegraph / grep.app / SearXNG / Google CSE / Brave
ALTER TABLE `search_tasks`
    MODIFY COLUMN `platform` ENUM('github','gitee','gitcode','sourcegraph','grepapp','searxng','google_cse','brave') NOT NULL DEFAULT 'github'
    COMMENT '所属数据源';

-- 搜索结果表：与任务表保持一致
ALTER TABLE `search_results`
    MODIFY COLUMN `platform` ENUM('github','gitee','gitcode','sourcegraph','grepapp','searxng','google_cse','brave') NOT NULL DEFAULT 'github'
    COMMENT '所属数据源（随任务写入）';
