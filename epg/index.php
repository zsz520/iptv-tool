<?php
/**
 * @file index.php
 * @brief 主页处理脚本
 *
 * 该脚本处理来自客户端的请求，根据查询参数获取指定日期和频道的节目信息，
 * 并从 SQLite 数据库中提取或返回默认数据。
 *
 * 作者: Tak
 * GitHub: https://github.com/taksssss/iptv-tool
 */

// 引入公共脚本
require_once 'public.php';

// 禁止向客户端输出错误细节（统一不显示，避免泄露路径/配置信息）
ini_set('display_errors', '0');

// 判断是否允许访问（token / UA 比较使用恒定时间比较，避免时序侧信道）
function isAllowed($value, array $allowedList, int $range, bool $isLive): bool
{
    if (!is_string($value)) {
        $value = '';
    }
    foreach ($allowedList as $allowed) {
        if (!is_string($allowed)) continue;
        if (strpos($allowed, 'regex:') === 0) {
            if (@preg_match(substr($allowed, 6), $value)) return true;
        } elseif (hash_equals($allowed, $value)) {
            return true;
        }
    }
    return ($range === 2 && $isLive) || ($range === 1 && !$isLive);
}

// 解析参数
$query = $_SERVER['QUERY_STRING'] ?? '';
$query = str_replace(['?', '5+'], ['&', '5%2B'], $query);
parse_str($query, $query_params);

// 获取参数和配置
$tokenRange = $Config['token_range'] ?? 1;
$userAgentRange = $Config['user_agent_range'] ?? 0;
$queryType = $query_params['type'] ?? '';
$live = in_array($queryType, ['m3u', 'txt', 'php']);
$accessDenied = false;

// 验证 token
$token = $query_params['token'] ?? '';
$rawTokens = array_map('trim', explode(PHP_EOL, $Config['token'] ?? ''));

// 生成允许的 token 列表
$allowedTokens = $rawTokens;
if (!empty($query_params['proxy'])) {
    foreach ($rawTokens as $t) {
        $allowedTokens[] = substr(md5($t), 0, 8);
    }
}

// 验证 token
if ($tokenRange !== 0 && !isAllowed($token, $allowedTokens, $tokenRange, (bool)$live)) {
    $accessDenied = true;
    $denyMessage = '访问被拒绝：无效Token。';
}

// 验证 User-Agent
if (!$accessDenied && $userAgentRange !== 0) {
    $allowedUserAgents = array_map('trim', explode(PHP_EOL, $Config['user_agent'] ?? ''));
    $userAgent = $_SERVER['HTTP_USER_AGENT'] ?? '';
    if (!isAllowed($userAgent, $allowedUserAgents, $userAgentRange, (bool)$live)) {
        $accessDenied = true;
        $denyMessage = '访问被拒绝：无效UA。';
    }
}

// 判断 IP 是否属于可信代理（本机 / 私有网段）：只有来自可信代理的转发头才会被采信
function isTrustedProxyIp($ip) {
    if (!filter_var($ip, FILTER_VALIDATE_IP)) return false;
    return ipInCidr($ip, '127.0.0.0/8') || ipInCidr($ip, '::1/128')
        || ipInCidr($ip, '10.0.0.0/8') || ipInCidr($ip, '172.16.0.0/12')
        || ipInCidr($ip, '192.168.0.0/16') || ipInCidr($ip, 'fc00::/7');
}

// 获取真实 IP 地址（防止反代影响）
// 仅在直连地址为可信代理时才读取 X-Forwarded-For / Client-IP，并从右向左取第一个非代理地址，
// 避免客户端伪造 X-Forwarded-For 绕过 IP 黑白名单。
function getClientIp() {
    $remote = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    if (!filter_var($remote, FILTER_VALIDATE_IP)) $remote = '';

    if ($remote !== '' && isTrustedProxyIp($remote)) {
        if (!empty($_SERVER['HTTP_X_FORWARDED_FOR']) && is_string($_SERVER['HTTP_X_FORWARDED_FOR'])) {
            $chain = array_reverse(array_map('trim', explode(',', $_SERVER['HTTP_X_FORWARDED_FOR'])));
            foreach ($chain as $candidate) {
                if (filter_var($candidate, FILTER_VALIDATE_IP) && !isTrustedProxyIp($candidate)) {
                    return $candidate;
                }
            }
            foreach ($chain as $candidate) {
                if (filter_var($candidate, FILTER_VALIDATE_IP)) return $candidate;
            }
        }
        if (!empty($_SERVER['HTTP_CLIENT_IP']) && is_string($_SERVER['HTTP_CLIENT_IP'])
            && filter_var($_SERVER['HTTP_CLIENT_IP'], FILTER_VALIDATE_IP)) {
            return $_SERVER['HTTP_CLIENT_IP'];
        }
    }

    return $remote !== '' ? $remote : 'unknown';
}

// 判断 IP 是否在 CIDR 网段内（同时支持 IPv4 / IPv6，基于 inet_pton 字节比较）
function ipInCidr($ip, $cidr) {
    if (!is_string($ip) || !is_string($cidr)) return false;
    $parts = explode('/', trim($cidr), 2);
    $subnet = $parts[0];
    $bits = isset($parts[1]) && $parts[1] !== '' ? (int)$parts[1] : null;

    $ipBin = @inet_pton($ip);
    $netBin = @inet_pton($subnet);
    if ($ipBin === false || $netBin === false || strlen($ipBin) !== strlen($netBin)) return false;

    $maxBits = strlen($ipBin) * 8;
    if ($bits === null) $bits = $maxBits;
    if ($bits < 0 || $bits > $maxBits) return false;

    $fullBytes = intdiv($bits, 8);
    $remainBits = $bits % 8;
    if ($fullBytes > 0 && substr($ipBin, 0, $fullBytes) !== substr($netBin, 0, $fullBytes)) return false;
    if ($remainBits === 0) return true;

    $mask = (0xFF << (8 - $remainBits)) & 0xFF;
    return (ord($ipBin[$fullBytes]) & $mask) === (ord($netBin[$fullBytes]) & $mask);
}

$clientIp = getClientIp();

// 验证 IP 黑白名单
if (!$accessDenied && !empty($Config['ip_list_mode'])) {
    $mode = (int)$Config['ip_list_mode'];
    $file = __DIR__ . '/data/' . ($mode === 1 ? 'ipWhiteList.txt' : 'ipBlackList.txt');

    if (file_exists($file)) {
        $ipList = file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        $hit = false;

        foreach ($ipList as $rule) {
            $rule = trim($rule);

            if (strpos($rule, '/') !== false) {
                if (ipInCidr($clientIp, $rule)) {
                    $hit = true; break;
                }
            } elseif (fnmatch($rule, $clientIp)) {
                $hit = true; break;
            }
        }

        if (($mode === 1 && !$hit) || ($mode === 2 && $hit)) {
            $accessDenied = true;
            $denyMessage = "访问被拒绝：IP不允许。";
        }
    }
}

// 记录访问日志
if ($Config['access_log_enable'] ?? 1) {
    $time = date('Y-m-d H:i:s');
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $userAgent = $_SERVER['HTTP_USER_AGENT'] ?? 'unknown';
    $url = urldecode($_SERVER['REQUEST_URI'] ?? 'unknown');
    $accessDeniedFlag = $accessDenied ? 1 : 0;
    $denyMsg = $accessDenied ? $denyMessage : null;

    $stmt = $db->prepare("INSERT INTO access_log 
        (access_time, client_ip, method, url, user_agent, access_denied, deny_message) 
        VALUES (?, ?, ?, ?, ?, ?, ?)");

    $stmt->execute([$time, $clientIp, $method, $url, $userAgent, $accessDeniedFlag, $denyMsg]);
}

// 拒绝访问并结束脚本
if ($accessDenied) {
    http_response_code(403);
    exit($denyMessage);
}

// 禁止输出错误提示
error_reporting(0);

// 初始化响应头信息
$init = [
    'status' => 200,
    'headers' => [
        'content-type' => 'application/json'
    ]
];

// 生成响应
function makeRes($body, $status = 200, $headers = []) {
    $headers['Access-Control-Allow-Origin'] = '*';
    http_response_code($status);
    foreach ($headers as $key => $value) {
        header("$key: $value");
    }
    echo $body;
}

// 获取当前日期
function getNowDate() {
    return date('Y-m-d');
}

// 格式化时间
function getFormatTime($time) {
    if (strlen($time) < 8) {
        return ['date' => getNowDate(), 'time' => ''];
    }

    $date = substr($time, 0, 4) . '-' . substr($time, 4, 2) . '-' . substr($time, 6, 2);
    $time = strlen($time) >= 12 ? substr($time, 8, 2) . ':' . substr($time, 10, 2) : '';

    return ['date' => $date, 'time' => $time];
}

// 从数据库读取 diyp、lovetv 数据，兼容未安装 Memcached/Redis 的情况
function readEPGData($date, $oriChannelName, $cleanChannelName, $db, $type) {
    global $Config, $serverUrl;

    // 默认缓存 24 小时，更新数据时清空
    $cache_time = 24 * 3600;

    // 从缓存中读取数据
    $cache_key = base64_encode("{$date}_{$cleanChannelName}_{$type}");
    $cached_data = cacheGet($cache_key);
    if ($cached_data) {
        return preg_replace('#"(/data/icon/.*)#', '"' . $serverUrl . '$1', $cached_data);
    }

    $fuzzy = $Config['channel_fuzzy_match'] ?? 1;
    if (!$fuzzy) {
        // 仅精准匹配
        $stmt = $db->prepare("
            SELECT epg_diyp
            FROM epg_data
            WHERE channel = :channel
            AND date = :date
            LIMIT 1
        ");
        $stmt->execute([
            ':date' => $date,
            ':channel' => $cleanChannelName
        ]);
    } else {
        // 优先精准匹配，其次正向模糊匹配，最后反向模糊匹配
        $stmt = $db->prepare("
            SELECT epg_diyp
            FROM epg_data
            WHERE (
                (channel = :channel
                OR channel LIKE :like_channel
                OR INSTR(:channel, channel) > 0)
                AND date = :date
            )
            ORDER BY
                CASE
                    WHEN channel = :channel THEN 1
                    WHEN channel LIKE :like_channel THEN 2
                    ELSE 3
                END,
                CASE
                    WHEN channel = :channel THEN NULL
                    WHEN channel LIKE :like_channel THEN LENGTH(channel)
                    ELSE -LENGTH(channel)
                END
            LIMIT 1
        ");
        $stmt->execute([
            ':date' => $date,
            ':channel' => $cleanChannelName,
            ':like_channel' => $cleanChannelName . '%'
        ]);
    }
    $row = $stmt->fetchColumn();

    if (!$row) {
        return false;
    }

    // 在解码和添加 icon 后再编码为 JSON
    $rowArray = json_decode($row, true);
    unset($rowArray['source']); // 移除 source 字段
    $iconUrl = iconUrlMatch([$cleanChannelName, $oriChannelName]);
    $rowArray = array_merge(
        array_slice($rowArray, 0, array_search('url', array_keys($rowArray)) + 1),
        ['icon' => $iconUrl],
        array_slice($rowArray, array_search('url', array_keys($rowArray)) + 1)
    );

    if ($type === 'lovetv') {
        $diyp_data = $rowArray;
        $date = $diyp_data['date'];
        $program = array_map(function($epg) use ($date) {
            $start_time = strtotime($date . ' ' . $epg['start']);
            $end_time = strtotime($date . ' ' . $epg['end']);
            $duration = $end_time - $start_time;
            return [
                'st' => $start_time,
                'et' => $end_time,
                'eventType' => '',
                'eventId' => '',
                't' => $epg['title'],
                'showTime' => gmdate('H:i', $duration),
                'duration' => $duration
            ];
        }, $diyp_data['epg_data']);

        // 查找当前节目
        $current_programme = $date === date('Y-m-d') ? findCurrentProgramme($program) : null;

        // 生成 lovetv 数据
        $rowArray = [
            $oriChannelName => [
                'isLive' => $current_programme ? $current_programme['t'] : '',
                'liveSt' => $current_programme ? $current_programme['st'] : 0,
                'channelName' => $diyp_data['channel_name'],
                'lvUrl' => $diyp_data['url'],
                'icon' => $diyp_data['icon'],
                'program' => $program
            ]
        ];
    }

    $response = json_encode($rowArray, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    cacheSet($cache_key, $response, $cache_time);

    return preg_replace('#"(/data/icon/.*)#', '"' . $serverUrl . '$1', $response);
}

// 查找当前节目
function findCurrentProgramme($programmes) {
    $now = time();
    foreach ($programmes as $programme) {
        if ($programme['st'] <= $now && $programme['et'] >= $now) {
            return $programme;
        }
    }
    return null;
}

// 短暂等待后台解析产出目标文件（最多 $seconds 秒），避免首次请求长时间阻塞
function waitForLiveFile($filePath, $seconds) {
    $deadline = microtime(true) + $seconds;
    do {
        if (is_file($filePath) && filesize($filePath) > 0) return true;
        usleep(200000);
    } while (microtime(true) < $deadline);
    return is_file($filePath);
}

// 处理直播源请求
function liveFetchHandler($query_params) {
    global $Config, $serverUrl, $liveFileDir, $tokenRange, $token, $queryType;

    header('Content-Type: text/plain');

    // 计算文件路径
    $isValidFile = false;
    $url = (isset($query_params['url']) && is_string($query_params['url']) && $query_params['url'] !== '')
        ? $query_params['url'] : 'default';
    $filePath = sprintf('%s/%s.%s', $liveFileDir, md5($url), $queryType);

    // 校验在线源地址：仅允许 http/https 且不能指向内网/保留地址（防 SSRF）；本地缓存文件路径由 doParseSourceInfo 做 realpath 校验
    $allowParse = true;
    if ($url !== 'default' && stripos($url, '/data/live/file/') !== 0) {
        $allowParse = isAllowedRemoteSourceUrl($url);
    }
    $wantLatest = (isset($query_params['latest']) && $query_params['latest'] === '1');

    // 首次请求（无缓存）：后台解析并短暂等待结果，未完成则由客户端稍后重试
    // 本地缓存文件解析很快，等待 3 秒即可；远程源需要下载，最多等 8 秒
    $waitSeconds = (stripos($url, '/data/live/file/') === 0) ? 3 : 8;

    // 判断是否需要获取最新文件：耗时的解析放到后台 CLI 进程（parse_live.php）执行，避免阻塞 HTTP 请求线程
    if ($wantLatest && $allowParse) {
        if (file_exists($filePath)) {
            // 已有缓存：立即返回旧文件，后台刷新
            spawnBackgroundPhp('parse_live.php', [$url]);
            $isValidFile = true;
        } else {
            spawnBackgroundPhp('parse_live.php', [$url]);
            $isValidFile = waitForLiveFile($filePath, $waitSeconds);
        }
    } elseif (file_exists($filePath)) {
        $isValidFile = true;
    } elseif ($allowParse) {
        spawnBackgroundPhp('parse_live.php', [$url]);
        $isValidFile = waitForLiveFile($filePath, $waitSeconds);
    }

    // 如果文件存在或成功解析了源数据
    if ($isValidFile) {
        $content = file_get_contents($filePath);
    } else {
        header('Retry-After: 5');
        echo "文件不存在";
        exit;
    }

    // 处理 TVG URL 替换
    $needToken = ($tokenRange == "2" || $tokenRange == "3");
    $xmlPath = ($_SERVER['REWRITE_ENABLE'] ?? 0) ? '/t.xml.gz' : '/index.php?type=gz';
    $sep = (strpos($xmlPath, '?') !== false) ? '&' : '?';
    $tvgUrl = $serverUrl . $xmlPath . ($needToken ? $sep . "token=$token" : '');
    if ($queryType === 'm3u') {
        $content = preg_replace('/(#EXTM3U x-tvg-url=")(.*?)(")/', '$1' . $tvgUrl . '$3', $content, 1);
        $content = str_replace("tvg-logo=\"/data/icon/", "tvg-logo=\"$serverUrl/data/icon/", $content);
    }

    // 如果启用代理模式
    if (!empty($query_params['proxy'])) {
        $buildProxyUrl = function (string $url) use ($Config, $serverUrl): string {
            if ($url == 'null') return $url;
            [$enc, $suffix] = strpos($url, '$') !== false ? explode('$', $url, 2) : [$url, ''];
            $enc = urlencode(encryptUrl($enc, $Config['token']));
            return $serverUrl . '/proxy.php?url=' . $enc . ($suffix !== '' ? '$' . $suffix : '');
        };

        $content = preg_replace_callback('/^(?!#)(.+)$/m', function ($m) use ($buildProxyUrl, $queryType) {
            $line = trim($m[1]);
            if ($queryType === 'txt') {
                [$name, $url] = explode(',', $line, 2);
                $url = trim($url);
                return isset($url[0]) && $url[0] !== '#' ? $name . ',' . $buildProxyUrl($url) : $line;
            } elseif ($queryType === 'm3u') {
                return $buildProxyUrl($line);
            }
        }, $content);
    }

    // 统一处理代理/非代理 URL 标记
    $content = str_replace(['#PROXY=', '#NOPROXY'], [$serverUrl . '/proxy.php?url=', ''], $content);

    echo $content;
    exit;
}

// 处理脚本请求
function scriptHandler($query_params) {
    global $scriptsDir;

    // 使用 realpath 校验目标必须位于 data/scripts 目录内且为 .php 文件，防止 ../ 路径穿越读取/包含任意文件
    $baseDir = realpath($scriptsDir);
    $scriptPath = realpath($scriptsDir . ($query_params['url'] ?? ''));
    if ($baseDir === false || $scriptPath === false
        || strpos($scriptPath, $baseDir . DIRECTORY_SEPARATOR) !== 0
        || strtolower(substr($scriptPath, -4)) !== '.php'
        || !is_file($scriptPath)) {
        http_response_code(404);
        exit('脚本不存在');
    }

    header('Cache-Control: no-store, no-cache, must-revalidate');
    header('Pragma: no-cache');

    ob_start();
    include $scriptPath;
    echo ob_get_clean();
    exit;
}

// 处理请求
function fetchHandler($query_params) {
    global $init, $db, $serverUrl, $Config, $queryType;

    // 处理直播源请求
    if (in_array($queryType, ['m3u', 'txt'])) {
        liveFetchHandler($query_params);
    }

    // 处理脚本请求
    if (($queryType) === 'php') {
        scriptHandler($query_params);
    }

    // 获取并清理频道名称，繁体转换成简体
    $oriChannelName = $query_params['ch'] ?? $query_params['channel'] ?? '';
    $cleanChannelName = cleanChannelName($oriChannelName, $t2s = ($Config['cht_to_chs'] ?? 0));
    $date = getFormatTime(preg_replace('/\D+/', '', $query_params['date'] ?? ''))['date'] ?? getNowDate();

    // 处理台标请求
    if (($queryType) === 'icon') {
        $iconUrl = iconUrlMatch([$cleanChannelName, $oriChannelName]);
        if ($iconUrl) {
            header("Location: " . preg_replace('#(/data/icon/.*)#', $serverUrl . '$1', $iconUrl));
        } else {
            http_response_code(404);
            echo "Icon not found.";
        }
        exit();
    }

    // 频道为空时，返回 xml.gz 文件
    if ($queryType !== 'diyp' && $cleanChannelName === '') {
        if ($Config['gen_xml'] ?? 0) {
            $type = $queryType ?? 'gz';
            $file = $type === 'gz' ? 't.xml.gz' : 't.xml';
            $xmlFilePath = __DIR__ . "/data/$file";
            if (!is_file($xmlFilePath)) {
                http_response_code(404);
                echo "404 Not Found. <br>未生成 xmltv 文件";
                exit;
            }
            // 文件类响应支持 ETag / Last-Modified 协商缓存，客户端轮询时可直接 304
            $mtime = filemtime($xmlFilePath);
            $size = filesize($xmlFilePath);
            $etag = '"' . dechex($mtime) . '-' . dechex($size) . '"';
            header('ETag: ' . $etag);
            header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $mtime) . ' GMT');
            header('Cache-Control: public, max-age=60');
            $ifNoneMatch = trim((string)($_SERVER['HTTP_IF_NONE_MATCH'] ?? ''));
            $ifModifiedSince = trim((string)($_SERVER['HTTP_IF_MODIFIED_SINCE'] ?? ''));
            if ($ifNoneMatch !== '' ? $ifNoneMatch === $etag : ($ifModifiedSince !== '' && strtotime($ifModifiedSince) >= $mtime)) {
                http_response_code(304);
                exit;
            }
            $contentType = $type === 'gz' ? 'application/gzip' : 'application/xml';
            header("Content-Type: $contentType");
            header("Content-Disposition: attachment; filename=\"$file\"");
            readfile($xmlFilePath);
        } else {
            http_response_code(404);
            echo "404 Not Found. <br>未生成 xmltv 文件";
        }
        exit;
    }

    // 返回 diyp、lovetv 数据
    if (isset($query_params['ch']) || isset($query_params['channel'])) {
        $type = isset($query_params['ch']) ? 'diyp' : 'lovetv';
        $response = readEPGData($date, $oriChannelName, $cleanChannelName, $db, $type);
        if ($response) {
            makeRes($response, $init['status'], $init['headers']);
            exit;
        }

        // 无法获取到数据时返回默认数据
        $ret_default = $Config['ret_default'] ?? true;
        $iconUrl = iconUrlMatch([$cleanChannelName, $oriChannelName]);
        $iconUrl = preg_replace('#(/data/icon/.*)#', $serverUrl . '$1', $iconUrl);
        if ($type === 'diyp') {
            // 返回默认 diyp 数据
            $default_diyp_program_info = [
                'channel_name' => $cleanChannelName,
                'date' => $date,
                'url' => "https://github.com/taksssss/iptv-tool",
                'icon' => $iconUrl,
                'epg_data' => !$ret_default ? '' : array_map(function($hour) {
                    return [
                        'start' => sprintf('%02d:00', $hour),
                        'end' => sprintf('%02d:00', ($hour + 1) % 24),
                        'title' => '精彩节目',
                        'desc' => ''
                    ];
                }, range(0, 23, 1))
            ];
            $response = json_encode($default_diyp_program_info, JSON_UNESCAPED_UNICODE);
        } else {
            // 返回默认 lovetv 数据
            $default_lovetv_program_info = [
                $cleanChannelName => [
                    'isLive' => '',
                    'liveSt' => 0,
                    'channelName' => $cleanChannelName,
                    'lvUrl' => 'https://github.com/taksssss/iptv-tool',
                    'icon' => $iconUrl,
                    'program' => !$ret_default ? '' : array_map(function($hour) {
                        return [
                            'st' => strtotime(sprintf('%02d:00', $hour)),
                            'et' => strtotime(sprintf('%02d:00', ($hour + 1) % 24)),
                            't' => '精彩节目',
                            'd' => ''
                        ];
                    }, range(0, 23, 1))
                ]
            ];
            $response = json_encode($default_lovetv_program_info, JSON_UNESCAPED_UNICODE);
        }
        makeRes($response, $init['status'], $init['headers']);
    }

    // 返回默认 diyp 相应
    if ($queryType === 'diyp') {
        $default_diyp_response = [
            'channel_name' => '',
            'date' => $date,
            'url' => "https://github.com/taksssss/iptv-tool",
            'icon' => '',
            'epg_data' => []
        ];
        $response = json_encode($default_diyp_response, JSON_UNESCAPED_UNICODE);
        makeRes($response, $init['status'], $init['headers']);
        exit;
    }
}

// 执行请求处理
fetchHandler($query_params);

?>