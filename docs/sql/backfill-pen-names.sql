-- MySQL 8，使用同一个新连接。先单独执行预览，再决定是否运行下面的事务。
-- 只改空白笔名和「微信用户」。保留来源标记、号码和上次改名时间。
SET NAMES utf8mb4;

SELECT COUNT(*) AS candidates,
       SUM(name LIKE '%[from-weapp]%') AS weapp,
       SUM(name LIKE '%[from-wechat]%') AS wechat
FROM users
WHERE REGEXP_LIKE(handle, '^u-[a-z0-9]+$', 'c')
  AND REGEXP_REPLACE(name, '^[[:space:][:cntrl:]]+|[[:space:][:cntrl:]]+$', '') COLLATE utf8mb4_bin
    IN ('', '[from-weapp]', '[from-wechat]', '微信用户', '微信用户[from-weapp]', '微信用户[from-wechat]');

SET TRANSACTION ISOLATION LEVEL READ COMMITTED;
START TRANSACTION;

UPDATE users
SET name = CONCAT('诗友', CONVERT(SUBSTRING(handle, 3) USING utf8mb4),
    CASE
        WHEN name LIKE '%[from-weapp]%' THEN '[from-weapp]'
        WHEN name LIKE '%[from-wechat]%' THEN '[from-wechat]'
        ELSE ''
    END)
WHERE REGEXP_LIKE(handle, '^u-[a-z0-9]+$', 'c')
  AND REGEXP_REPLACE(name, '^[[:space:][:cntrl:]]+|[[:space:][:cntrl:]]+$', '') COLLATE utf8mb4_bin
    IN ('', '[from-weapp]', '[from-wechat]', '微信用户', '微信用户[from-weapp]', '微信用户[from-wechat]');

SELECT ROW_COUNT() AS updated_rows;

-- 核对行数后，立即单独执行以下一条。不要在待确认事务中重复执行整个文件。
-- COMMIT;
-- ROLLBACK;
