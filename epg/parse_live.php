<?php
/**
 * @file parse_live.php
 * @brief 直播源后台解析任务（CLI）
 *
 * 由 index.php 在需要刷新/首次生成直播源文件时异步拉起，避免把耗时的下载与解析
 * 阻塞在 HTTP 请求线程里。同一时刻只运行一个解析任务，重复触发会等待后判断新鲜度跳过。
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("此脚本只能通过 CLI 运行");
}

$url = $argv[1] ?? '';
if ($url === '') {
    exit(1);
}

require_once __DIR__ . '/public.php';
set_time_limit(0);
ignore_user_abort(true);

// 单实例文件锁：同一时刻只运行一个解析任务，避免并发写同一批文件/数据库
$lockFile = __DIR__ . '/data/parse_live.lock';
$lockFp = @fopen($lockFile, 'c');
if (!$lockFp) {
    exit(1);
}
$startTime = time();
$locked = false;
for ($i = 0; $i < 1200; $i++) { // 最多等待 120 秒
    if (flock($lockFp, LOCK_EX | LOCK_NB)) {
        $locked = true;
        break;
    }
    usleep(100000);
}
if (!$locked) {
    fclose($lockFp);
    exit(1);
}

// 等待锁期间可能已有其他任务完成了同一 URL 的解析：产物文件比本任务启动时间新则直接复用
$outputFile = __DIR__ . '/data/live/file/' . md5($url) . '.m3u';
if (is_file($outputFile) && filemtime($outputFile) >= $startTime - 1) {
    flock($lockFp, LOCK_UN);
    fclose($lockFp);
    exit(0);
}

try {
    doParseSourceInfo($url);
} catch (Throwable $e) {
    error_log('parse_live.php error: ' . $e->getMessage());
}

flock($lockFp, LOCK_UN);
fclose($lockFp);
