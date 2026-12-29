<?php
/**
 * @file public.php
 * @brief 公共脚本
 *
 * 该脚本包含公共设置、公共函数。
 *
 * 作者: Tak
 * GitHub: https://github.com/taksssss/iptv-tool
 */

require_once 'assets/opencc/vendor/autoload.php'; // 引入 Composer 自动加载器
use Overtrue\PHPOpenCC\OpenCC; // 使用 OpenCC 库

// 读取 JSON 配置文件，兼容 UTF-8 BOM
function loadJson($path, $error = 'JSON文件解析失败')
{
    $content = preg_replace('/^\xEF\xBB\xBF/', '', file_get_contents($path));
    $data = json_decode($content, true);

    if ($data === null && json_last_error() !== JSON_ERROR_NONE) {
        die($error . ': ' . json_last_error_msg());
    }

    return $data;
}

// 检查并解析配置文件和图标列表文件
@mkdir(__DIR__ . '/data', 0755, true);

$iconDir = __DIR__ . '/data/icon/'; @mkdir($iconDir, 0755, true);
$liveDir = __DIR__ . '/data/live/'; @mkdir($liveDir, 0755, true);
$epgDir = __DIR__ . '/data/epg/'; @mkdir($epgDir, 0755, true);
$scriptsDir = __DIR__ . '/data/scripts/'; @mkdir($scriptsDir, 0755, true);
$liveFileDir = __DIR__ . '/data/live/file/'; @mkdir($liveFileDir, 0755, true);

file_exists($configPath = __DIR__ . '/data/config.json') || copy(__DIR__ . '/assets/defaultConfig.json', $configPath);
file_exists($customSourcePath = __DIR__ . '/data/customSource.php') || copy(__DIR__ . '/assets/defaultCustomSource.php', $customSourcePath);
file_exists($iconListPath = __DIR__ . '/data/iconList.json') || file_put_contents($iconListPath, json_encode(new stdClass(), JSON_PRETTY_PRINT));

$iconList = loadJson($iconListPath, '图标列表文件解析失败');
$iconListDefault = loadJson(__DIR__ . '/assets/defaultIconList.json', '默认图标列表文件解析失败');
$iconListMerged = array_merge($iconListDefault, $iconList); // 同一个键，以 iconList 为准

$Config = loadJson($configPath, '配置文件解析失败');

// 获取 serverUrl（对 Host / 代理头做白名单校验，防止 Host 头注入生成的链接与响应头）
$forwardedProto = strtolower(trim(explode(',', (string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''))[0]));
$protocol = ($forwardedProto === 'https' || ($_SERVER['HTTPS'] ?? '') === 'on') ? 'https' : 'http';
$host = (string)($_SERVER['HTTP_X_FORWARDED_HOST'] ?? $_SERVER['HTTP_HOST'] ?? '');
if (!preg_match('/^(?:[A-Za-z0-9](?:[A-Za-z0-9.\-]*[A-Za-z0-9])?|\[[0-9A-Fa-f:.]+\])(?::[0-9]{1,5})?$/', $host)) {
    // 非法 Host（含换行、路径、空格等）时回退到服务器自身名称
    $host = (string)($_SERVER['SERVER_NAME'] ?? 'localhost');
    $port = (int)($_SERVER['SERVER_PORT'] ?? 0);
    if ($port > 0 && !(($protocol === 'http' && $port === 80) || ($protocol === 'https' && $port === 443))) {
        $host .= ':' . $port;
    }
}
$scriptDir = rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? ''), '/');
$serverUrl = $protocol . '://' . $host . $scriptDir;

// 移除 xmltv 软链接
if (file_exists($xmlLinkPath = __DIR__ . '/t.xml')) {
    unlink($xmlLinkPath);
    unlink($xmlLinkPath . ".gz");
}

// 设置时区为亚洲/上海
date_default_timezone_set("Asia/Shanghai");

// 创建或打开数据库
try {
    // 检测数据库类型
    $is_sqlite = $Config['db_type'] === 'sqlite';

    $dsn = $is_sqlite ? 'sqlite:' . __DIR__ . '/data/data.db'
        : "mysql:host={$Config['mysql']['host']};dbname={$Config['mysql']['dbname']};charset=utf8mb4";

    $db = new PDO($dsn, $Config['mysql']['username'] ?? null, $Config['mysql']['password'] ?? null);
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    // SQLite 并发与性能基线：WAL 允许读写并发；busy_timeout 避免写锁冲突时立刻抛 database is locked
    if ($is_sqlite) {
        $db->exec('PRAGMA journal_mode = WAL');
        $db->exec('PRAGMA synchronous = NORMAL');
        $db->exec('PRAGMA busy_timeout = 5000');
        $db->exec('PRAGMA temp_store = MEMORY');
        $db->exec('PRAGMA cache_size = -20000');
    }
} catch (PDOException $e) {
    echo '数据库连接失败: ' . $e->getMessage();
    exit();
}

// 初始化数据库表
function initialDB() {
    global $db;
    global $is_sqlite;

    $typeText = $is_sqlite ? 'TEXT' : 'VARCHAR(255)';
    $typeTextLong = 'TEXT';
    $typeIntAuto = $is_sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'INT PRIMARY KEY AUTO_INCREMENT';
    $typeTime = $is_sqlite ? 'DATETIME DEFAULT CURRENT_TIMESTAMP' : 'TIMESTAMP DEFAULT CURRENT_TIMESTAMP';

    $tables = [
        "CREATE TABLE IF NOT EXISTS epg_data (
            date $typeText NOT NULL,
            channel $typeText NOT NULL,
            epg_diyp $typeTextLong,
            PRIMARY KEY (date, channel)
        )",
        "CREATE TABLE IF NOT EXISTS gen_list (
            id $typeIntAuto,
            channel $typeText NOT NULL
        )",
        "CREATE TABLE IF NOT EXISTS update_log (
            id $typeIntAuto,
            timestamp $typeTime,
            log_message $typeText NOT NULL
        )",
        "CREATE TABLE IF NOT EXISTS cron_log (
            id $typeIntAuto,
            timestamp $typeTime,
            log_message $typeText NOT NULL
        )",
        "CREATE TABLE IF NOT EXISTS channels (
            groupPrefix $typeText,
            groupTitle $typeText,
            channelName $typeText,
            chsChannelName $typeText,
            streamUrl $typeTextLong,
            iconUrl $typeText,
            tvgId $typeText,
            tvgName $typeText,
            disable INTEGER DEFAULT 0,
            modified INTEGER DEFAULT 0,
            source $typeText,
            tag $typeText,
            config $typeText
        )",
        "CREATE TABLE IF NOT EXISTS channels_info (
            streamUrl $typeTextLong PRIMARY KEY,
            resolution $typeText,
            speed $typeText
        )",
        "CREATE TABLE IF NOT EXISTS access_log (
            id $typeIntAuto,
            access_time $typeTime NOT NULL,
            client_ip $typeText NOT NULL,
            method $typeText NOT NULL,
            url TEXT NOT NULL,
            user_agent TEXT NOT NULL,
            access_denied INTEGER DEFAULT 0,
            deny_message TEXT
        )",
        "CREATE TABLE IF NOT EXISTS ip_location (
            ip $typeText PRIMARY KEY,
            location $typeText NOT NULL,
            updated_at $typeTime
        )"
    ];

    foreach ($tables as $sql) $db->exec($sql);

    // 索引：避免 channels / access_log / epg_data 按配置、标签或频道查询时全表扫描
    // （MySQL 8 不支持 CREATE INDEX IF NOT EXISTS，已存在的索引会抛异常，忽略即可）
    $indexes = [
        'CREATE INDEX IF NOT EXISTS idx_channels_config ON channels(config)',
        'CREATE INDEX IF NOT EXISTS idx_channels_config_modified ON channels(config, modified)',
        'CREATE INDEX IF NOT EXISTS idx_channels_tag_config ON channels(tag, config)',
        'CREATE INDEX IF NOT EXISTS idx_access_log_time ON access_log(access_time)',
        'CREATE INDEX IF NOT EXISTS idx_access_log_ip ON access_log(client_ip)',
        'CREATE INDEX IF NOT EXISTS idx_epg_data_channel ON epg_data(channel)',
    ];
    foreach ($indexes as $sql) {
        $sql = $is_sqlite ? $sql : str_replace('CREATE INDEX IF NOT EXISTS', 'CREATE INDEX', $sql);
        try {
            $db->exec($sql);
        } catch (PDOException $e) {
            // 索引已存在（MySQL）时忽略
        }
    }
}

// 缓存键统一前缀：Redis 清理时只删除本应用写入的键，避免 flushAll() 误删共用实例中的数据
if (!defined('CACHE_KEY_PREFIX')) {
    define('CACHE_KEY_PREFIX', 'php-epg:');
}

// 获取缓存实例
function getCacheInstance() {
    static $cache = null;
    if ($cache !== null) return $cache;

    global $Config;
    $type = $Config['cached_type'] ?? 'memcached';

    if ($type === 'memcached' && class_exists('Memcached')) {
        $m = new Memcached();
        if ($m->addServer('127.0.0.1', 11211)) {
            return $cache = ['type' => 'memcached', 'client' => $m];
        }
    }

    if ($type === 'redis' && class_exists('Redis')) {
        $r = new Redis();
        if (
            $r->connect($Config['redis']['host'], $Config['redis']['port']) &&
            (empty($Config['redis']['password']) || $r->auth($Config['redis']['password'])) &&
            $r->ping()
        ) {
            return $cache = ['type' => 'redis', 'client' => $r];
        }
    }

    return $cache = null;
}

// 清缓存
function cacheFlush() {
    $cache = getCacheInstance();
    if (!$cache) return false;

    if ($cache['type'] === 'memcached') {
        // 内置 memcached 为本应用独占实例，可直接 flush
        $ok = $cache['client']->flush();
    } else {
        // Redis 只按前缀 SCAN 删除，避免 flushAll() 清空共用实例中的其他业务数据
        $ok = true;
        try {
            $redis = $cache['client'];
            $iterator = null;
            $redis->setOption(Redis::OPT_SCAN, Redis::SCAN_RETRY);
            while (is_array($keys = $redis->scan($iterator, CACHE_KEY_PREFIX . '*', 500))) {
                if (!empty($keys)) {
                    $redis->del($keys);
                }
                if ((int)$iterator === 0) break;
            }
        } catch (Throwable $e) {
            $ok = false;
        }
    }

    return $ok ? $cache['type'] : false;
}

// 读缓存
function cacheGet($key) {
    $cache = getCacheInstance();
    return $cache ? $cache['client']->get(CACHE_KEY_PREFIX . $key) : null;
}

// 写缓存
function cacheSet($key, $value, $ttl = 0) {
    $cache = getCacheInstance();
    if (!$cache) return false;
    $key = CACHE_KEY_PREFIX . $key;

    if ($cache['type'] === 'memcached') {
        return $cache['client']->set($key, $value, $ttl);
    }

    if ($cache['type'] === 'redis') {
        return $cache['client']->setex($key, $ttl, $value);
    }

    return false;
}

// 原子写入文件：先写同目录临时文件再 rename，避免并发读者读到写了一半的内容
function writeFileAtomic($path, $content) {
    $tmp = $path . '.tmp.' . getmypid() . '.' . bin2hex(random_bytes(4));
    if (@file_put_contents($tmp, $content) === false) {
        @unlink($tmp);
        return false;
    }
    if (!@rename($tmp, $path)) {
        @unlink($tmp);
        return false;
    }
    return true;
}

// 获取 CLI 版 PHP 可执行文件路径（FPM 下 PHP_BINARY 指向 php-fpm，不能直接用于 exec 后台任务）
function phpCliPath() {
    if (PHP_SAPI === 'cli' && defined('PHP_BINARY') && PHP_BINARY !== '') {
        return PHP_BINARY;
    }
    $candidate = PHP_BINDIR . '/php';
    if (@is_executable($candidate)) {
        return $candidate;
    }
    return 'php';
}

// 后台异步执行本应用内的 CLI 脚本（用于把耗时的直播源解析移出 HTTP 请求线程）
function spawnBackgroundPhp($script, array $args = []) {
    $cmd = escapeshellarg(phpCliPath()) . ' ' . escapeshellarg(__DIR__ . '/' . $script);
    foreach ($args as $arg) {
        $cmd .= ' ' . escapeshellarg((string)$arg);
    }
    if (DIRECTORY_SEPARATOR === '\\') {
        // Windows（本地开发/测试环境）：start /B 异步启动
        @pclose(@popen('start /B "" ' . $cmd . ' > NUL 2>&1', 'r'));
    } else {
        @exec($cmd . ' > /dev/null 2>&1 &');
    }
}

// 获取处理后的频道名：$t2s参数表示是否进行繁转简，默认 false
function cleanChannelName($channel, $t2s = false) {
    global $Config;

    if ($channel === '') {
        return '';
    }

    // 获取忽略字符，默认包含空格和 "-"
    $ignoreChars = str_replace('&nbsp', ' ', array_map('trim', explode(',', $Config['channel_ignore_chars'] ?? '&nbsp, -')));
    $normalizedChannel = str_replace($ignoreChars, '', $channel);

    // 优先使用频道映射（支持正则）
    foreach ($Config['channel_mappings'] as $replace => $search) {
        if (strpos($search, 'regex:') === 0) {
            $pattern = substr($search, 6);
            if (preg_match($pattern, $channel)) {
                return strtoupper(preg_replace($pattern, $replace, $channel));
            }
        } else {
            $channels = array_map('trim', explode(',', $search));
            foreach ($channels as $singleChannel) {
                if (strcasecmp($normalizedChannel, str_replace($ignoreChars, '', $singleChannel)) === 0) {
                    return strtoupper($replace);
                }
            }
        }
    }

    // 繁体转简体（如启用）
    if ($t2s) {
        $normalizedChannel = t2s($normalizedChannel);
    }

    return strtoupper($normalizedChannel);
}

// 繁体转简体
function t2s($channel) {
    return OpenCC::convert($channel, 'TRADITIONAL_TO_SIMPLIFIED');
}

// 批量繁体转简体
function t2sBatch($channels) {
    $joined = implode("\x1E", $channels);
    return explode("\x1E", t2s($joined));
}

// 判断自定义台标反向模糊匹配时，是否只是在频道名末尾追加了清晰度或版本后缀
function isIconVariantSuffix($suffix) {
    $normalizedSuffix = preg_replace('/[\s\-_+()（）]+/u', '', $suffix);
    if ($normalizedSuffix === null || $normalizedSuffix === '') {
        return false;
    }

    return preg_match('/^(?:(?:超高清|高清|超清|标清|原画|蓝光|4K|8K|UHD|FHD|HD|SD|HDR|HEVC|H\.?265|H\.?264|频道|版|TV|\d+))*$/iu', $normalizedSuffix) === 1;
}

// 台标匹配
function iconUrlMatch($channels, $getDefault = true) {
    global $Config, $iconListDefault, $iconListMerged, $serverUrl;

    // 单请求内按频道名记忆化：同一频道在「频道 × 日期」遍历中只计算一次
    static $memo = [];
    $memoKey = (is_array($channels) ? implode("\x1E", $channels) : (string)$channels) . '|' . ($getDefault ? '1' : '0');
    if (array_key_exists($memoKey, $memo)) {
        return $memo[$memoKey];
    }

    // 模糊匹配索引：
    //  - $buckets   反向匹配（台标名是查询名的子串）：按台标名首字符（小写）分桶
    //  - $bigramIndex / $byteIndex 正向匹配（台标名包含查询名）：按台标名小写后的 2 字节 / 1 字节片段分桶
    //  - $order     记录台标列表原始顺序，保证与全量扫描结果（含等长并列）完全一致
    static $buckets = null;
    static $bigramIndex = [];
    static $byteIndex = [];
    static $order = [];
    if ($buckets === null) {
        $buckets = [];
        $bigramIndex = [];
        $byteIndex = [];
        $i = 0;
        foreach ($iconListMerged as $channelName => $icon) {
            $name = (string)$channelName;
            $first = mb_substr(mb_strtolower($name, 'UTF-8'), 0, 1, 'UTF-8');
            $buckets[$first][] = $name;
            $order[$name] = $i++;

            $lowerAscii = strtolower($name); // 与 stripos 一致的 ASCII 大小写折叠（字节级）
            $len = strlen($lowerAscii);
            $seenBigram = [];
            $seenByte = [];
            for ($k = 0; $k < $len; $k++) {
                $b = $lowerAscii[$k];
                if (!isset($seenByte[$b])) {
                    $seenByte[$b] = true;
                    $byteIndex[$b][] = $name;
                }
                if ($k + 1 < $len) {
                    $bg = $b . $lowerAscii[$k + 1];
                    if (!isset($seenBigram[$bg])) {
                        $seenBigram[$bg] = true;
                        $bigramIndex[$bg][] = $name;
                    }
                }
            }
        }
    }

    // 支持传入字符串或数组
    $channelList = is_array($channels) ? $channels : [$channels];
    $fuzzy = $Config['channel_fuzzy_match'] ?? 1;
    $result = null;

    foreach ($channelList as $originalChannel) {
        $originalChannel = (string)$originalChannel;

        // 精确匹配
        if (isset($iconListMerged[$originalChannel])) {
            $result = $iconListMerged[$originalChannel];
            break;
        }

        // 关闭模糊匹配：直接跳过
        if (!$fuzzy) {
            continue;
        }

        $bestMatch = null;
        $iconUrl = null;
        $originalLower = mb_strtolower($originalChannel, 'UTF-8');

        // 正向模糊匹配（原始频道名包含在列表中的频道名中）：候选台标名必包含查询名的首 2 字节（或首字节）
        if ($originalChannel !== '') {
            $qLower = strtolower($originalChannel);
            if (strlen($qLower) >= 2) {
                $forwardCandidates = $bigramIndex[substr($qLower, 0, 2)] ?? [];
            } else {
                $forwardCandidates = $byteIndex[$qLower[0]] ?? [];
            }
            foreach ($forwardCandidates as $channelName) {
                if (stripos($channelName, $originalChannel) !== false) {
                    if ($bestMatch === null || mb_strlen($channelName) < mb_strlen($bestMatch)) {
                        $bestMatch = $channelName;
                        $iconUrl = $iconListMerged[$channelName];
                    }
                }
            }
        }

        // 反向模糊匹配（列表中的频道名包含在原始频道名中）：候选台标名的首字符必出现在原始频道名中
        if (!$iconUrl && $originalChannel !== '') {
            $chars = array_unique(preg_split('//u', $originalLower, -1, PREG_SPLIT_NO_EMPTY) ?: []);
            $candidates = [];
            foreach ($chars as $ch) {
                foreach ($buckets[$ch] ?? [] as $channelName) {
                    $candidates[$channelName] = true;
                }
            }
            if (!empty($candidates)) {
                // 按台标列表原始顺序遍历，保证与全量扫描时的选择结果（含等长并列）完全一致
                $candidateNames = array_keys($candidates);
                if (count($candidateNames) > 1) {
                    usort($candidateNames, function ($a, $b) use ($order) {
                        return ($order[$a] ?? PHP_INT_MAX) <=> ($order[$b] ?? PHP_INT_MAX);
                    });
                }
                foreach ($candidateNames as $channelName) {
                    $channelName = (string)$channelName;
                    if (stripos($originalChannel, $channelName) === false) {
                        continue;
                    }

                    // 默认台标允许任意反向模糊匹配；自定义台标仅允许“频道名 + 清晰度/版本后缀”，
                    // 避免 XX新闻综合 被通用别名“新闻综合”截获
                    if (!isset($iconListDefault[$channelName])) {
                        if (stripos($originalChannel, $channelName) !== 0) {
                            continue;
                        }
                        $suffix = mb_substr($originalChannel, mb_strlen($channelName));
                        if (!isIconVariantSuffix($suffix)) {
                            continue;
                        }
                    }

                    if ($bestMatch === null || mb_strlen($channelName) > mb_strlen($bestMatch)) {
                        $bestMatch = $channelName;
                        $iconUrl = $iconListMerged[$channelName];
                    }
                }
            }
        }

        // 成功匹配则立即返回
        if ($iconUrl) {
            $result = $iconUrl;
            break;
        }
    }

    // 所有候选频道都没有匹配，返回默认图标（如果配置中存在）
    if ($result === null) {
        $result = $getDefault ? ($Config['default_icon'] ?? null) : null;
    }

    if (count($memo) < 5000) {
        $memo[$memoKey] = $result;
    }
    return $result;
}

function httpRequest($url, $userAgent = '', $timeout = 120, $connectTimeout = 10, $retry = 3, $postData = null) {
    global $Config;

    $userAgentString = $userAgent ?: 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36';
    $options = [
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => false,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS      => 5,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_CONNECTTIMEOUT => $connectTimeout,
        CURLOPT_HEADER         => true,
        CURLOPT_ENCODING       => '',
        CURLOPT_HTTPHEADER     => [
            'User-Agent: ' . $userAgentString,
            'Accept: */*'
        ]
    ];

    // 仅允许 http/https，防止通过畸形地址或跳转访问 file://、gopher:// 等协议
    if (defined('CURLOPT_PROTOCOLS_STR')) {
        $options[CURLOPT_PROTOCOLS_STR] = 'http,https';
        $options[CURLOPT_REDIR_PROTOCOLS_STR] = 'http,https';
    } else {
        $options[CURLOPT_PROTOCOLS] = CURLPROTO_HTTP | CURLPROTO_HTTPS;
        $options[CURLOPT_REDIR_PROTOCOLS] = CURLPROTO_HTTP | CURLPROTO_HTTPS;
    }

    if ($postData !== null) {
        $options[CURLOPT_POST] = true;
        $options[CURLOPT_POSTFIELDS] = is_array($postData) ? http_build_query($postData) : $postData;
    }

    // 读取代理设置
    if (isset($Config['proxy']) && $Config['proxy'] == 1 && !empty($Config['proxy_url'])) {
        $options[CURLOPT_PROXY] = $Config['proxy_url'];
    }

    $lastError = '';
    while ($retry-- > 0) {
        $ch = curl_init($url);
        curl_setopt_array($ch, $options);
        
        $response = curl_exec($ch);

        if ($response === false) {
            $lastError = curl_error($ch);
            curl_close($ch);
            if ($retry > 0) usleep(500000);
            continue;
        }

        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        
        // 允许 200-299 范围内的成功状态码
        if ($status >= 200 && $status < 300) {
            $headerSize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
            $headerStr  = substr($response, 0, $headerSize);
            $body       = substr($response, $headerSize);

            $mtime = preg_match('/Last-Modified:\s*(.+)\r?\n/i', $headerStr, $matches) ? strtotime(trim($matches[1])) : null;

            curl_close($ch);
            return [
                'success' => true,
                'body'    => $body,
                'error'   => '',
                'mtime'   => $mtime,
            ];
        } else {
            $lastError = "HTTP Status: $status";
            curl_close($ch);
            if ($retry > 0) usleep(500000);
        }
    }

    return [
        'success' => false,
        'body'    => null,
        'error'   => $lastError ?: 'Request failed',
        'mtime'   => null,
    ];
}

// 判断 IP 是否属于私有 / 保留 / 链路本地 / 云元数据等不可作为外部请求目标的地址（用于阻断 SSRF）
function isPrivateOrReservedIp($ip) {
    if (!filter_var($ip, FILTER_VALIDATE_IP)) return true;
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
        return true; // 私有网段、回环、链路本地(169.254/16、fe80::/10)、保留段
    }
    // PHP 的 NO_RES_RANGE 未覆盖 100.64.0.0/10（CGNAT，含部分云内网），单独判断
    $bin = inet_pton($ip);
    if ($bin !== false && strlen($bin) === 4) {
        $long = ip2long($ip);
        if ($long !== false && ($long & 0xFFC00000) === 0x64400000) return true;
    }
    return false;
}

// 校验用户提交的远程直播源/EPG 地址：仅允许 http/https，且解析结果不能指向内网或保留地址
function isAllowedRemoteSourceUrl($url) {
    $url = trim((string)$url);
    if ($url === '' || strlen($url) > 2048 || preg_match('/[\r\n\0]/', $url)) return false;

    $parts = parse_url($url);
    if (!$parts || empty($parts['scheme']) || empty($parts['host'])) return false;
    if (!in_array(strtolower($parts['scheme']), ['http', 'https'], true)) return false;

    $host = $parts['host'];
    $ips = [];
    if (filter_var($host, FILTER_VALIDATE_IP)) {
        $ips[] = $host;
    } else {
        $records = @dns_get_record($host, DNS_A | DNS_AAAA);
        if (is_array($records)) {
            foreach ($records as $r) {
                if (!empty($r['ip'])) $ips[] = $r['ip'];
                if (!empty($r['ipv6'])) $ips[] = $r['ipv6'];
            }
        }
        if (empty($ips)) {
            $v4 = @gethostbynamel($host);
            if (is_array($v4)) $ips = $v4;
        }
    }
    if (empty($ips)) return false;
    foreach ($ips as $ip) {
        if (isPrivateOrReservedIp($ip)) return false;
    }
    return true;
}

// 判断当前请求是否来自同源（防跨站请求伪造）：CLI 放行；无来源信息的非浏览器客户端放行
function isSameOriginRequest() {
    if (PHP_SAPI === 'cli') return true;

    $site = strtolower(trim((string)($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '')));
    if ($site !== '') {
        return $site === 'same-origin' || $site === 'none';
    }

    $source = (string)($_SERVER['HTTP_ORIGIN'] ?? ($_SERVER['HTTP_REFERER'] ?? ''));
    if ($source === '') return true;

    $srcHost = parse_url($source, PHP_URL_HOST);
    $srcPort = parse_url($source, PHP_URL_PORT);
    $httpHost = (string)($_SERVER['HTTP_HOST'] ?? '');
    if (!$srcHost || $httpHost === '') return false;

    if (strcasecmp($srcHost, preg_replace('/:\d+$/', '', $httpHost)) !== 0) return false;
    if ($srcPort === null) return true;
    $hostPort = preg_match('/:(\d+)$/', $httpHost, $m) ? (int)$m[1] : 0;
    return $hostPort === 0 || $hostPort === (int)$srcPort;
}

// 日志记录函数
function logMessage(&$log_messages, $message, $error = false) {
    $msg = date("[y-m-d H:i:s]") . ' ' . ($error 
        ? '<span style="color:red; font-weight:bold; user-select:text;">' . htmlspecialchars($message) . '</span>' 
        : htmlspecialchars($message));
    $log_messages[] = $msg;
    echo $msg . "<br>";
}

// 抓取数据并存入数据库
require_once 'scraper.php';
function scrapeSource($source, $sourceUrl, $db, &$log_messages) {
    global $sourceHandlers;

    if (empty($sourceHandlers[$source]['handler']) || !is_callable($sourceHandlers[$source]['handler'])) {
        logMessage($log_messages, "【{$source}】处理函数未定义或不可调用", true);
        return;
    }

    $db->beginTransaction();
    try {
        $allChannelProgrammes = call_user_func($sourceHandlers[$source]['handler'], $sourceUrl);

        foreach ($allChannelProgrammes as $channelId => $channelProgrammes) {
            $count = $channelProgrammes['process_count'] ?? 0;
            if ($count > 0) {
                insertDataToDatabase([$channelId => $channelProgrammes], $db, $source);
            }
            logMessage(
                $log_messages, 
                "【{$source}】{$channelProgrammes['channel_name']} " . ($count > 0 ? "更新成功，共 {$count} 条" : "下载失败！！！"), 
                $count <= 0
            );
        }

        $db->commit();
    } catch (Exception $e) {
        $db->rollBack();
        logMessage($log_messages, "【{$source}】处理出错：" . $e->getMessage(), true);
    }

    echo "<br>";
}

// 插入数据到数据库
function insertDataToDatabase($channelsData, $db, $sourceUrl) {
    global $processedRecords;
    global $Config;
    $skipCount = 0;

    foreach ($channelsData as $channelId => $channelData) {
        $channelName = $channelData['channel_name'];
        foreach ($channelData['diyp_data'] as $date => $diypProgrammes) {
            // 检查是否全天只有一个节目
            if (count($title = array_unique(array_column($diypProgrammes, 'title'))) === 1 
                && preg_match('/节目|節目/u', $title[0])) {
                $skipCount += count($diypProgrammes);
                continue; // 跳过后续处理
            }
            
            // 生成 epg_diyp 数据内容
            $diypContent = json_encode([
                'channel_name' => $channelName,
                'date' => $date,
                'url' => 'https://github.com/taksssss/iptv-tool',
                'source' => $sourceUrl,
                'epg_data' => $diypProgrammes
            ], JSON_UNESCAPED_UNICODE);

            // 当天及未来数据覆盖，其他日期数据忽略
            $action = $date >= date('Y-m-d') ? 'REPLACE' : 'IGNORE';

            // 根据数据库类型选择 SQL 语句
            if ($Config['db_type'] === 'sqlite') {
                $sql = "INSERT OR $action INTO epg_data (date, channel, epg_diyp) VALUES (:date, :channel, :epg_diyp)";
            } else {
                $sql = ($action === 'REPLACE')
                    ? "REPLACE INTO epg_data (date, channel, epg_diyp) VALUES (:date, :channel, :epg_diyp)"
                    : "INSERT IGNORE INTO epg_data (date, channel, epg_diyp) VALUES (:date, :channel, :epg_diyp)";
            }

            // 准备并执行 SQL 语句（同一 SQL 只 prepare 一次，批量入库时复用）
            static $stmtCache = [];
            if (!isset($stmtCache[$sql])) {
                $stmtCache[$sql] = $db->prepare($sql);
            }
            $stmt = $stmtCache[$sql];
            $stmt->bindValue(':date', $date, PDO::PARAM_STR);
            $stmt->bindValue(':channel', $channelName, PDO::PARAM_STR);
            $stmt->bindValue(':epg_diyp', $diypContent, PDO::PARAM_STR);
            $stmt->execute();
            
            // 记录被处理过
            $recordKey = $channelName . '-' . $date;
            $processedRecords[$recordKey] = true;

            // 如果是 IGNORE 插入并且未影响任何行，则计入 skipCount
            if ($action === 'IGNORE' && $stmt->rowCount() === 0) {
                $skipCount += count($diypProgrammes);
            }
        }
    }

    return $skipCount;
}

// 获取已存在的数据
function getExistingData() {
    global $db, $Config;

    $liveSourceConfig = $Config['live_source_config'] ?? 'default';
    $configs = [$liveSourceConfig, $liveSourceConfig . '__HISTORY__'];
    $placeholders = implode(',', array_fill(0, count($configs), '?'));
    $sql = "SELECT * FROM channels WHERE modified = 1 AND config IN ($placeholders)";
    $stmt = $db->prepare($sql);
    $stmt->execute($configs);

    $existingData = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if (!empty($row['tag'])) {
            $existingData[$row['tag']] = $row;
        }
    }
    return $existingData;
}

// 为频道名模糊匹配预建索引（精确表 + 首字符分桶 + 正/反向片段索引 + 原始顺序），供 dbChannelNameMatch 复用
function buildDbChannelIndex(array $dbChannels) {
    $exact = [];
    $buckets = [];       // 反向：库内频道名是查询名的子串
    $bigramIndex = [];   // 正向：库内频道名包含查询名（按小写后 2 字节片段分桶）
    $byteIndex = [];     // 正向：查询名为单字节时按单字节分桶
    $order = [];
    $i = 0;
    foreach ($dbChannels as $name) {
        $name = (string)$name;
        $exact[$name] = $name;
        $first = mb_substr(mb_strtolower($name, 'UTF-8'), 0, 1, 'UTF-8');
        $buckets[$first][] = $name;
        $order[$name] = $i++;

        $lowerAscii = strtolower($name); // 与 stripos 一致的 ASCII 大小写折叠（字节级）
        $len = strlen($lowerAscii);
        $seenBigram = [];
        $seenByte = [];
        for ($k = 0; $k < $len; $k++) {
            $b = $lowerAscii[$k];
            if (!isset($seenByte[$b])) {
                $seenByte[$b] = true;
                $byteIndex[$b][] = $name;
            }
            if ($k + 1 < $len) {
                $bg = $b . $lowerAscii[$k + 1];
                if (!isset($seenBigram[$bg])) {
                    $seenBigram[$bg] = true;
                    $bigramIndex[$bg][] = $name;
                }
            }
        }
    }
    return ['exact' => $exact, 'buckets' => $buckets, 'bigram' => $bigramIndex, 'bytes' => $byteIndex, 'order' => $order];
}

// 频道数据模糊匹配函数
function dbChannelNameMatch($channelName, $dbChannels, $index = null) {
    $channelName = trim((string)$channelName);
    if ($index === null) {
        $index = buildDbChannelIndex($dbChannels);
    }

    // 精确匹配，直接返回
    if (isset($index['exact'][$channelName])) {
        return $index['exact'][$channelName];
    }
    if ($channelName === '') {
        return null;
    }

    // 候选集：
    //  方向一（库内频道名包含查询名）：库内频道名必包含查询名的首 2 字节（或首字节）
    //  方向二（查询名包含库内频道名）：库内频道名首字符必出现在查询名中
    $lower = mb_strtolower($channelName, 'UTF-8');
    $lowerAscii = strtolower($channelName);
    $candidates = [];
    if (strlen($lowerAscii) >= 2) {
        foreach ($index['bigram'][substr($lowerAscii, 0, 2)] ?? [] as $name) {
            $candidates[$name] = true;
        }
    } else {
        foreach ($index['bytes'][$lowerAscii[0]] ?? [] as $name) {
            $candidates[$name] = true;
        }
    }
    foreach (array_unique(preg_split('//u', $lower, -1, PREG_SPLIT_NO_EMPTY) ?: []) as $ch) {
        foreach ($index['buckets'][$ch] ?? [] as $name) {
            $candidates[$name] = true;
        }
    }
    if (empty($candidates)) {
        return null;
    }

    // 按原始顺序评估候选，保持与原全量扫描完全一致的打分与并列取舍
    $names = array_keys($candidates);
    if (count($names) > 1) {
        usort($names, function ($a, $b) use ($index) {
            return ($index['order'][$a] ?? PHP_INT_MAX) <=> ($index['order'][$b] ?? PHP_INT_MAX);
        });
    }

    $bestMatch = null;
    $bestScore = 0;

    foreach ($names as $dbChannel) {
        $dbChannel = (string)$dbChannel;
        $score = 0;

        // 前缀匹配
        if (stripos($dbChannel, $channelName) === 0) {
            $score = 500 + strlen($dbChannel);
        }
        // 包含匹配
        elseif (stripos($dbChannel, $channelName) !== false || stripos($channelName, $dbChannel) !== false) {
            $score = 100 + strlen($dbChannel);
        }

        if ($score > $bestScore) {
            $bestScore = $score;
            $bestMatch = $dbChannel;
        }
    }
    
    return $bestMatch;
}

// 生成 tag 字段
function getTag($sourceUrl, $groupTitle, $originalChannelName, $rawUrl) {
    global $Config;
    $tag = ($Config['tag_gen_mode'] ?? 0) == 1
        ? md5($sourceUrl . $groupTitle . $originalChannelName)
        : md5($sourceUrl . $groupTitle . $originalChannelName . $rawUrl);
    return $tag;
}

// EXTKU9OPT 解析函数
function parseExtKu9Opt($raw, $groupTitle = '') {
    $json = json_decode($raw, true);
    if (json_last_error() !== JSON_ERROR_NONE || !is_array($json)) {
        return [];
    }

    // 普通 KV
    if (!isset($json[$groupTitle])) {
        return array_filter($json, 'is_scalar');
    }

    // 分组 KV
    foreach ($json as $grp => $opts) {
        if ($grp === $groupTitle) {
            return array_filter($opts, 'is_scalar');
        }
    }

    return [];
}

// 解析 txt、m3u 直播源，并生成直播列表（包含分组、地址等信息）
function doParseSourceInfo($urlLine = null, $parseAll = false) {
    global $db;

    // 获取频道列表（同一请求/进程内只查询一次；parseAll 递归时复用）
    static $dbChannelsCache = null;
    if ($dbChannelsCache === null) {
        $dbChannelsCache = $db->query("SELECT DISTINCT channel FROM epg_data")->fetchAll(PDO::FETCH_COLUMN);
    }
    $dbChannels = $dbChannelsCache;

    // 获取当前的最大执行时间，临时设置超时时间为 20 分钟
    $original_time_limit = ini_get('max_execution_time');
    set_time_limit(20*60);

    global $liveDir, $liveFileDir, $Config;
    $liveChannelNameProcess = $Config['live_channel_name_process'] ?? false; // 标记是否处理频道名
    $liveSourceConfig = $Config['live_source_config'] ?? 'default';
    $fuzzy = $Config['channel_fuzzy_match'] ?? 1;
    // 频道名模糊匹配索引：所有源共用一份，避免逐行全量扫描
    $dbChannelIndex = $fuzzy ? buildDbChannelIndex($dbChannels) : null;
    
    // 获取已存在的数据
    $existingData = getExistingData();

    // 读取 source.json 内容，处理每行 URL
    $errorLog = '';
    $sourceFilePath = $liveDir . 'source.json';
    $sourceData = json_decode(@file_get_contents($sourceFilePath), true) ?: [];

    // 如果 parseAll 为 true，就遍历所有配置项
    if ($parseAll) {
        $errorLog = '';
        foreach ($sourceData as $configName => $_) {
            $Config['live_source_config'] = $configName; // 临时覆盖当前 config 名
            $partialResult = doParseSourceInfo(null, false); // 逐个调用自己，不传 $urlLine
            if ($partialResult !== true) {
                $errorLog .= $partialResult;
            }
        }
        return $errorLog ?: true;
    }

    $sourceArray = $sourceData[$liveSourceConfig] ?? [];
    $lines = $urlLine ? [$urlLine] : array_filter(array_map('ltrim', $sourceArray));
    $allChannelData = [];
    foreach ($lines as $line) {
        if (empty($line) || $line[0] === '#') continue;
    
        // 按 # 分割，支持 \# 作为转义
        $parts = preg_split('/(?<!\\\\)#/', $line);

        // URL 单独处理
        $sourceUrl = trim(str_replace('\#', '#', $parts[0]));

        // 初始化
        $groupPrefix = $userAgent = $replacePattern = $extvlcoptPattern = $ku9Raw = $proxy = $t2sopt = '';
        $white_list = $black_list = $extInfOpt = [];

        foreach ($parts as $i => $part) {
            if ($i === 0) continue; // 跳过 URL 部分
            $part = str_replace('\#', '#', ltrim($part));
        
            $eqPos = strpos($part, '=');
            if ($eqPos === false) continue;
        
            $key   = strtolower(trim(substr($part, 0, $eqPos)));
            $value = substr($part, $eqPos + 1);
        
            switch ($key) {
                case 'pf':
                case 'prefix':
                    $groupPrefix = ltrim($value); // 保留右侧空格
                    break;

                case 'ua':
                case 'useragent':
                    $userAgent = trim($value);
                    break;

                case 'rp':
                case 'replace':
                    $replacePattern = trim($value);
                    break;

                case 'ft':
                case 'filter':
                    $filter_raw = ($Config['cht_to_chs'] ?? 0) ? t2s(trim($value)) : trim($value);
                    $list = array_filter(array_map('trim', explode(',', ltrim($filter_raw, '!'))), 'strlen');
                    if (strpos($filter_raw, '!') === 0) {
                        $black_list = $list;
                    } else {
                        $white_list = $list;
                    }
                    break;

                case 'extvlcopt':
                    $jsonOpts = json_decode($value, true);
                    if (json_last_error() === JSON_ERROR_NONE && is_array($jsonOpts)) {
                        foreach ($jsonOpts as $k => $v) {
                            $extvlcoptPattern .= "#EXTVLCOPT:" . $k . "=" . $v . "\n";
                        }
                    }
                    break;

                case 'extinfopt':
                    $jsonOpts = json_decode($value, true);
                    if (json_last_error() === JSON_ERROR_NONE && is_array($jsonOpts)) {
                        foreach ($jsonOpts as $k => $v) {
                            $extInfOpt[$k] = $v;
                        }
                    }
                    break;

                case 'extku9opt':
                    $ku9Raw = trim($value);
                    break;

                case 'proxy':
                    $proxy = (int)trim($value);
                    break;

                case 't2s':
                    $t2sopt = (int)trim($value);
                    break;
            }
        }

        $error = '';
        $urlContent = '';
        $success = false;
        $retry = 0;
        $maxRetries = 5;
        $retryDelay = 5;
        $isLocalFile = (stripos($sourceUrl, '/data/live/file/') === 0);

        if ($isLocalFile) {
            // 使用 realpath 限制在 data/live/file 目录内，防止 ../ 逃逸读取任意文件
            $baseRealPath = realpath($liveFileDir);
            $fullPath = realpath(__DIR__ . $sourceUrl);
            if ($baseRealPath !== false && $fullPath !== false
                && strpos($fullPath, $baseRealPath . DIRECTORY_SEPARATOR) === 0 && is_file($fullPath)) {
                $urlContent = @file_get_contents($fullPath);
                if ($urlContent !== false) {
                    $success = true;
                } else {
                    $error = error_get_last()['message'] ?? 'Failed to read local file';
                }
            } else {
                $fullPath = __DIR__ . $sourceUrl;
                $error = "Local file not found: $fullPath";
            }
        } else {
            for ($retry = 0; $retry < $maxRetries; $retry++) {
                ['body' => $urlContent, 'error' => $error, 'success' => $success] = httpRequest($sourceUrl, $userAgent, 10, 10, 3);
                if ($success) break;
                sleep($retryDelay);
            }
        }

        $fileName = md5($sourceUrl);  // 用 MD5 对 URL 进行命名
        $localFilePath = $liveFileDir . $fileName . '_raw.txt';
        
        // 内容合法性正则
        $validPattern = '/^(#EXTM3U|#EXTINF)|#genre#|[^,]+,.+/i';
        if ($retry) $errorLog .= "$sourceUrl 重试 $retry 次<br>";
        
        // 如果最终成功，写入原始数据缓存
        if ($success && preg_match($validPattern, $urlContent)) {
            file_put_contents($localFilePath, $urlContent);
        } else {
            // 回退读取缓存
            $urlContent = @file_get_contents($localFilePath) ?: '';
            if ($urlContent) {
                $errorLog .= "$sourceUrl 使用本地缓存<br>";
            } else {
                $errorLog .= "解析失败：$sourceUrl<br>错误：" . ($error ?: '空内容或格式不符') . "<br>";
                continue;
            }
        }
        
        // 处理 GBK 编码
        $encoding = mb_detect_encoding($urlContent, ['UTF-8', 'GBK', 'CP936'], true);
        if ($encoding === 'GBK' || $encoding === 'CP936') {
            $urlContent = mb_convert_encoding($urlContent, 'UTF-8', 'GBK');
        }

        // 应用多个字符串替换规则
        if (!empty($replacePattern)) {
            $jsonRules = json_decode($replacePattern, true);
            
            if (json_last_error() === JSON_ERROR_NONE && is_array($jsonRules)) {
                // JSON格式
                foreach ($jsonRules as $search => $replace) {
                    $replace = str_replace("\\n", "\n", $replace); // 识别 \n
                    
                    // 正则规则：regex: 前缀
                    if (strpos($search, 'regex:') === 0) {
                        $pattern = substr($search, 6);

                        // 正则合法性校验
                        if (@preg_match($pattern, '') === false) {
                            $errorLog .= "正则表达式无效：{$pattern}\n";
                            continue;
                        }

                        $result = preg_replace($pattern, $replace, $urlContent);

                        if ($result === null) {
                            $errorLog .= "正则替换失败：{$pattern}\n";
                        } else {
                            $urlContent = $result;
                        }
                    } else {
                        // 普通字符串替换
                        $urlContent = str_replace($search, $replace, $urlContent);
                    }
                }
            }
        }

        $urlContentLines = explode("\n", $urlContent);
        $urlChannelData = [];

        // 处理 M3U 格式的直播源
        if (stripos($urlContent, '#EXTM3U') === 0 || stripos($urlContent, '#EXTINF') === 0) {
            $defaultOpt = [];
            
            foreach ($urlContentLines as $i => $urlContentLine) {
                $urlContentLine = trim($urlContentLine);
                
                // 检查 M3U 头部 #EXTM3U 默认属性
                if (empty($urlContentLine) || stripos($urlContentLine, '#EXTM3U') === 0) {
                    if (preg_match_all('/([\w-]+)="([^"]*)"/', $urlContentLine, $allMatches, PREG_SET_ORDER)) {
                        foreach ($allMatches as $m) {
                            if (stripos($m[1], 'x-tvg') !== 0) {
                                $defaultOpt[$m[1]] = $m[2];
                            }
                        }
                    }
                    continue;
                }

                if (stripos($urlContentLine, '#EXTINF') === 0) {
                    // 处理 #EXTINF 行，提取频道信息
                    if (preg_match('/#EXTINF:-?\d+(.*),(.+)/', $urlContentLine, $matches)) {
                        $channelInfo = $matches[1];
                        $originalChannelName = trim($matches[2]);
                        $chExtInfOpt = [];

                        if (preg_match_all('/([\w-]+)="([^"]*)"/', $matches[1], $optMatches, PREG_SET_ORDER)) {
                            foreach ($optMatches as $m) {
                                $chExtInfOpt[$m[1]] = $m[2];
                            }
                        }

                        // 优先级：defaultOpt < chExtInfOpt < extInfOpt
                        $chInfOpt = array_merge($defaultOpt, $chExtInfOpt, $extInfOpt);

                        // 弹出常用字段
                        $groupTitle = $chInfOpt['group-title'] ?? '';
                        $iconUrl    = $chInfOpt['tvg-logo'] ?? '';
                        $tvgId      = $chInfOpt['tvg-id'] ?? '';
                        $tvgName    = $chInfOpt['tvg-name'] ?? '';

                        // 删除已取出的字段
                        unset($chInfOpt['group-title'], $chInfOpt['tvg-logo'], $chInfOpt['tvg-id'], $chInfOpt['tvg-name']);

                        // 将剩余 chInfOpt 转成 key="value" 字符串
                        $chInfOptStr = implode(' ', array_map(
                            function($k, $v){ return $k . '="' . $v . '"'; },
                            array_keys($chInfOpt),
                            $chInfOpt
                        ));
                        
                        // 收集 streamUrl，包括可能的 # 行
                        $streamUrl = '';

                        // 向前检查 #
                        $j = $i - 1;
                        while (empty($extvlcoptPattern) && $j >= 0) {
                            $line = trim($urlContentLines[$j]);
                            if ($line === '' || stripos($line, '#EXTM3U') === 0 || $line[0] !== '#') {
                                break;
                            }
                            $streamUrl = $line . "\n" . $streamUrl;
                            $j--;
                        }

                        // 向后检查 #
                        $j = $i + 1;
                        while (!empty($urlContentLines[$j]) && $urlContentLines[$j][0] === '#') {
                            if (empty($extvlcoptPattern)) {
                                $streamUrl .= trim($urlContentLines[$j]) . "\n";
                            }
                            $j++;
                        }

                        // 添加真正的 URL，考虑 PROXY 选项
                        $rawUrl = strtok(trim($urlContentLines[$j] ?? ''), '\\');
                        if ($proxy === 1) {
                            $streamUrl .= '#PROXY=' . urlencode(encryptUrl($rawUrl, $Config['token']));
                        } elseif ($proxy === 0) {
                            $streamUrl .= $rawUrl . '#NOPROXY';
                        } else {
                            $streamUrl .= $rawUrl;
                        }
                        $tag = getTag($sourceUrl, $groupTitle, $originalChannelName, $rawUrl);

                        $rowData = [
                            'groupPrefix' => $groupPrefix,
                            'groupTitle' => $groupTitle,
                            'channelName' => $originalChannelName,
                            'chsChannelName' => '',
                            'streamUrl' => $streamUrl,
                            'iconUrl' => $iconUrl,
                            'tvgId' => $tvgId,
                            'tvgName' => $tvgName,
                            'disable' => 0,
                            'modified' => 0,
                            'source' => $sourceUrl,
                            'tag' => $tag,
                            'config' => $liveSourceConfig,
                            'chInfOpt' => $chInfOptStr,
                        ];

                        $urlChannelData[] = $rowData;
                    }
                }
            }
        } else {
            // 处理 TXT 格式的直播源
            $groupTitle = '';
            $groupKu9Opt = '';
            foreach ($urlContentLines as $urlContentLine) {
                $urlContentLine = trim($urlContentLine);
                $parts = explode(',', $urlContentLine);
                
                if (count($parts) >= 2) {
                    if (stripos($parts[1], '#genre#') !== false) {
                        $groupTitle = trim($parts[0]); // 更新 group-title
                        $groupKu9Opt = trim($parts[2] ?? '');
                        continue;
                    }
                    
                    $originalChannelName = trim($parts[0]);
                    $rawUrl = trim(implode(',', array_slice($parts, 1))); // 兼容 URL 带逗号

                    // 将 extInfOpt 转成 key="value" 字符串
                    $chExtInfOptStr = implode(' ', array_map(
                        function($k, $v){ return $k . '="' . $v . '"'; },
                        array_keys($extInfOpt),
                        $extInfOpt
                    ));
                    
                    // 分割多个流URL（以#分隔）
                    $urlParts = explode('#', $rawUrl);
                    
                    // 为每个URL部分生成独立的行数据
                    foreach ($urlParts as $urlPart) {
                        $urlPart = trim($urlPart);
                        if (empty($urlPart)) {
                            continue; // 跳过空的URL部分
                        }
                        
                        if ($proxy === 1) {
                            $streamUrl = '#PROXY=' . urlencode(encryptUrl($urlPart, $Config['token']));
                        } elseif ($proxy === 0) {
                            $streamUrl = $urlPart . '#NOPROXY';
                        } else {
                            $streamUrl = $urlPart;
                        }
                        
                        $tag = getTag($sourceUrl, $groupTitle, $originalChannelName, $urlPart);

                        $rowData = [
                            'groupPrefix' => $groupPrefix,
                            'groupTitle' => $groupTitle,
                            'channelName' => $originalChannelName,
                            'chsChannelName' => '',
                            'streamUrl' => $streamUrl,
                            'iconUrl' => '',
                            'tvgId' => '',
                            'tvgName' => '',
                            'disable' => 0,
                            'modified' => 0,
                            'source' => $sourceUrl,
                            'tag' => $tag,
                            'config' => $liveSourceConfig,
                            'chInfOpt' => $chExtInfOptStr,
                            'ku9Opt' => $groupKu9Opt,
                        ];
                        
                        $urlChannelData[] = $rowData;
                    }
                }
            }
        }

        // 将所有 channelName、groupTitle 整合到一起，进行繁简转换
        $channelNames = array_column($urlChannelData, 'channelName');
        $groupTitles = array_column($urlChannelData, 'groupTitle');
        $chsChannelNames = ($Config['cht_to_chs'] ?? 0) ? t2sBatch($channelNames) : $channelNames;
        $chsGroupTitles = t2sBatch($groupTitles);

        // 将转换后的信息写回 urlChannelData
        foreach ($urlChannelData as $index => &$row) {
            // 如果不在白名单或在黑名单中，删除该行
            $groupTitle = $row['groupTitle'];
            $chsChannelName = $chsChannelNames[$index];
            $chsGroupTitle = $chsGroupTitles[$index];
            $streamUrl = $row['streamUrl'];
            $in_white = empty($white_list) || array_filter($white_list, function ($w) use ($chsChannelName, $chsGroupTitle, $streamUrl) {
                return stripos($chsChannelName, $w) !== false || stripos($chsGroupTitle, $w) !== false || stripos($streamUrl, $w) !== false;
            });
            $in_black = !empty($black_list) && array_filter($black_list, function ($b) use ($chsChannelName, $chsGroupTitle, $streamUrl) {
                return stripos($chsChannelName, $b) !== false || stripos($chsGroupTitle, $b) !== false || stripos($streamUrl, $b) !== false;
            });
            if (!$in_white || $in_black) {
                unset($urlChannelData[$index]);
                continue;
            }

            // 解析并生成 EXTKU9OPT
            $ku9OptStr = '';
            $ku9Opt = $ku9Raw ? parseExtKu9Opt($ku9Raw, $groupTitle) : [];

            if (!empty($ku9Opt)) {
                $pairs = [];
                foreach ($ku9Opt as $k => $v) {
                    $pairs[] = $k . '=' . $v;
                }
                $ku9OptStr = "#EXTKU9OPT:" . implode('#', $pairs) . "\n";
            } elseif (!empty($row['ku9Opt'])) {
                $ku9OptStr = "#EXTKU9OPT:" . $row['ku9Opt'] . "\n";
            }

            // 如果已有新的 EXTKU9OPT，移除 streamUrl 中旧的 EXTKU9OPT 行
            if ($ku9OptStr !== '') {
                $streamUrl = preg_replace('/^#EXTKU9OPT:.*$(\r?\n)?/m', '', $streamUrl);
            }

            // 更新 streamUrl
            $extOptStreamUrl = 
                (!empty($row['chInfOpt']) ? "#EXTINFOPT:{$row['chInfOpt']}\n" : '')
                . $ku9OptStr
                . $extvlcoptPattern
                . $streamUrl;

            // 如果该行已存在
            if (isset($existingData[$row['tag']])) {
                $row = $existingData[$row['tag']];
                if (($Config['tag_gen_mode'] ?? 0) == 1) {
                    $row['streamUrl'] = $extOptStreamUrl;
                }
                continue;
            }

            // 更新部分信息
            $row['streamUrl'] = $extOptStreamUrl;
            $cleanChannelName = cleanChannelName($chsChannelName);
            $dbChannelName = $fuzzy ? dbChannelNameMatch($cleanChannelName, $dbChannels, $dbChannelIndex) : $cleanChannelName;
            $finalChannelName = $dbChannelName ?: $cleanChannelName;
            $oriChannelName = $row['channelName'];

            $row['channelName'] = $liveChannelNameProcess ? $finalChannelName : ($t2sopt ? $chsChannelName : $row['channelName']);
            $row['chsChannelName'] = $chsChannelName;
            $row['groupTitle'] = $t2sopt ? $chsGroupTitle : $groupTitle;
            $row['iconUrl'] = ($row['iconUrl'] ?? false) && ($Config['m3u_icon_first'] ?? false)
                            ? $row['iconUrl']
                            : (iconUrlMatch([$cleanChannelName, $oriChannelName]) ?: $row['iconUrl']);
            $row['tvgName'] = $dbChannelName ?? $row['tvgName'];
        }

        generateLiveFiles($urlChannelData, "file/{$fileName}"); // 单独直播源文件
        $allChannelData = array_merge($allChannelData, $urlChannelData); // 写入 allChannelData
    }
    unset($row);
    
    if (!$urlLine) {
        generateLiveFiles($allChannelData, 'tv'); // 总直播源文件
    }

    // 恢复原始超时时间
    set_time_limit($original_time_limit);
    
    return $errorLog ?: true;
}

// 提取 #EXTINFOPT 并删除
function extractExtInfOpt(&$streamUrl) {
    if (preg_match('/^#EXTINFOPT:(.+)$/m', $streamUrl, $m)) {
        $streamUrl = trim(preg_replace('/^#EXTINFOPT:.+$/m', '', $streamUrl));
        return ' ' . trim($m[1]);
    }
    return '';
}

// 生成 M3U 和 TXT 文件
function generateLiveFiles($channelData, $fileName, $saveOnly = false) {
    if (empty($channelData)) return; // 数据为空时不覆盖原数据

    global $db, $Config, $liveDir;

    // 获取配置
    $fuzzyMatchingEnable = $Config['live_fuzzy_match'] ?? 1;
    $txtCommentEnabled = ($Config['live_url_comment'] === 1 || $Config['live_url_comment'] === 3) && $fileName === 'tv';
    $m3uCommentEnabled = ($Config['live_url_comment'] === 2 || $Config['live_url_comment'] === 3) && $fileName === 'tv';

    // 读取 template.json 文件内容
    $templateContent = '';
    $liveSourceConfig = $Config['live_source_config'] ?? 'default';
    if (file_exists($templateFilePath = $liveDir . 'template.json')) {
        $json = json_decode(file_get_contents($templateFilePath), true);
        $templateContent = isset($json[$liveSourceConfig]) ? implode("\n", (array)$json[$liveSourceConfig]) : '';
    }
    $templateExist = $templateContent !== '';
    $liveTemplateEnable = ($Config['live_template_enable'] ?? 1) && $templateExist;
    $ku9SecondaryGrouping = ($Config['ku9_secondary_grouping'] ?? 0) && $fileName === 'tv' && !$liveTemplateEnable;

    $m3uContent = "#EXTM3U x-tvg-url=\"\"\n";
    $genLiveUpdateTime = $Config['gen_live_update_time'] ?? false;
    $updateTime = date('Y-m-d H:i:s');

    // 生成更新时间
    if ($genLiveUpdateTime) {
        $m3uContent .= '#EXTINF:-1 ' 
            . ($ku9SecondaryGrouping ? 'category="更新时间" ' : '') 
            . 'group-title="更新时间",' . $updateTime . "\nnull\n";
    }
    
    $liveTvgIdEnable = $Config['live_tvg_id_enable'] ?? 1;
    $liveTvgNameEnable = $Config['live_tvg_name_enable'] ?? 1;
    $liveTvgLogoEnable = $Config['live_tvg_logo_enable'] ?? 1;

    // 统一生成一级分组
    $sourcePrefixMap = [];
    $unnamedCounter = 1;
    if ($ku9SecondaryGrouping) {
        foreach ($channelData as &$row) {
            $groupPrefix = $row['groupPrefix'] ?? '';
            $key = ($row['source'] ?? '') . '|' . $groupPrefix;
            if (!isset($sourcePrefixMap[$key])) {
                if (!empty($groupPrefix)) {
                    $sourcePrefixMap[$key] = trim($groupPrefix);
                } else {
                    $sourcePrefixMap[$key] = "未命名{$unnamedCounter}";
                    $unnamedCounter++;
                }
            }
            $row['category'] = $sourcePrefixMap[$key];
        }
        unset($row);
    }

    $processedChannelData = []; // 记录处理过的节目数据
    $newChannelData = [];
    
    if ($fileName === 'tv' && $liveTemplateEnable && !$saveOnly) {
        // 处理有模板且开启的情况
        $templateGroups = [];

        // 解析 template.json 内容
        $currentGroup = '未分组';
        foreach (explode("\n", $templateContent) as $line) {
            $line = trim($line, " ,");
            if (empty($line)) continue;            
            if (strpos($line, '#') === 0) {
                $groupParts = array_map('trim', explode(',', substr($line, 1)));
                
                // 解析分组名和别名
                $groupTitlePart = $groupParts[0];
                if (strpos($groupTitlePart, ':') !== false) {
                    $titleParts = explode(':', $groupTitlePart);
                    $currentGroup = $titleParts[0];
                    $currentGroupAliases = array_slice($titleParts, 1);
                } else {
                    $currentGroup = $groupTitlePart;
                    $currentGroupAliases = [];
                }

                $currentGroupSources = array_slice($groupParts, 1);  // 提取分组源（多个值）
                $templateGroups[$currentGroup] = [
                    'source' => $currentGroupSources, // 分组源
                    'alias' => $currentGroupAliases, // 别名
                ];
            } else {
                $channels = array_map('trim', explode(',', $line));
                foreach ($channels as $channel) {
                    // 提取频道名及允许来源
                    $channelSources = [];
                    if (strpos($channel, ':"') !== false) {
                        preg_match_all('/:"([^"]+)"/', $channel, $m);
                        $channelSources = $m[1];
                        $channel = explode(':', $channel, 2)[0];
                    }

                    $templateGroups[$currentGroup]['channels'][] = [
                        'name'   => $channel,
                        'source' => $channelSources,
                    ];
                }
            }
        }

        // 处理每个分组（$cleanRowNameCache：同一源频道名在多轮模板匹配中只做一次 cleanChannelName）
        $cleanRowNameCache = [];
        foreach ($templateGroups as $templateGroupTitle => $groupInfo) {
            // 如果没有指定频道，直接检查来源、分组标题是否匹配
            if (empty($groupInfo['channels'])) {
                foreach ($channelData as $row) {
                    [
                        'groupPrefix' => $groupPrefix,
                        'groupTitle'  => $groupTitle,
                        'channelName' => $channelName,
                        'streamUrl'   => $streamUrl,
                        'iconUrl'     => $iconUrl,
                        'tvgId'       => $tvgId,
                        'tvgName'     => $tvgName,
                        'disable'     => $disable,
                        'source'      => $source
                    ] = $row;

                    // 检查分组标题是否匹配（包含别名判断）
                    $matchGroupTitle = $groupPrefix . $groupTitle;
                    $isGroupMatched = false;
                    if ($templateGroupTitle === 'default' || 
                        (!empty($matchGroupTitle) && stripos($matchGroupTitle, $templateGroupTitle) !== false) ||
                        stripos($templateGroupTitle, $matchGroupTitle) !== false) {
                        $isGroupMatched = true;
                    } elseif (!empty($groupInfo['alias'])) {
                        // 检查别名是否匹配
                        foreach ($groupInfo['alias'] as $alias) {
                            if ($matchGroupTitle === $alias) {
                                $isGroupMatched = true;
                                break;
                            }
                        }
                    }
                    
                    if ((!empty($groupInfo['source']) && !in_array($source, $groupInfo['source'])) || 
                        ($templateGroupTitle !== 'default' && !$isGroupMatched)) {
                        continue;
                    }

                    // 更新信息
                    $extInfOptStr = extractExtInfOpt($streamUrl);
                    $m3uStreamUrl = $streamUrl . (($m3uCommentEnabled && strpos($streamUrl, '$') === false) ? "\${$groupPrefix}{$groupTitle}" : "");
                    $rowGroupTitle = $templateGroupTitle === 'default' ? $groupPrefix . $groupTitle : $templateGroupTitle;
                    $row['groupTitle'] = $rowGroupTitle;
                    $row['rawGroupTitle'] = $groupTitle;

                    // 过滤重复数据
                    $channelKey = $rowGroupTitle . $channelName . $streamUrl;
                    if (!isset($processedChannelData[$channelKey]) && !$disable) {
                        $processedChannelData[$channelKey] = true;
                        $newChannelData[] = $row;
                    } else {
                        continue;
                    }

                    // 生成 M3U 内容
                    $extInfLine = "#EXTINF:-1" . 
                        ($tvgId && $liveTvgIdEnable ? " tvg-id=\"$tvgId\"" : "") . 
                        ($tvgName && $liveTvgNameEnable ? " tvg-name=\"$tvgName\"" : "") . 
                        ($iconUrl && $liveTvgLogoEnable ? " tvg-logo=\"$iconUrl\"" : "") . 
                        ($ku9SecondaryGrouping ? " category=\"{$row['category']}\"" : "") . 
                        " group-title=\"$rowGroupTitle\"" . 
                        $extInfOptStr . "," . 
                        "$channelName";

                    $m3uContent .= $extInfLine . "\n" . $m3uStreamUrl . "\n";
                }
            } else {
                // 获取繁简转换后的模板频道名称
                $groupChannels = $groupInfo['channels'];
                $groupChannelNames = array_column($groupChannels, 'name');
                $cleanChsGroupChannelNames = t2sBatch(array_map('cleanChannelName', $groupChannelNames));

                // 如果指定了频道，先遍历 $groupChannelNames，保证顺序不变
                foreach ($groupChannels as $index => $channelInfo) {
                    $groupChannelName = $channelInfo['name'];
                    $cleanChsGroupChannelName = $cleanChsGroupChannelNames[$index];
                    $channelSources = $channelInfo['source'];

                    foreach ($channelData as $row) {
                        [
                            'groupPrefix'    => $groupPrefix,
                            'groupTitle'     => $groupTitle,
                            'channelName'    => $channelName,
                            'chsChannelName' => $chsChannelName,
                            'streamUrl'      => $streamUrl,
                            'iconUrl'        => $iconUrl,
                            'tvgId'          => $tvgId,
                            'tvgName'        => $tvgName,
                            'disable'        => $disable,
                            'source'         => $source
                        ] = $row;

                        // 检查来源匹配
                        $allowSources = $channelSources ?: ($groupInfo['source'] ?? []);
                        if ($allowSources && !in_array($source, $allowSources)) {
                            continue;
                        }

                        // 检查频道名称是否匹配（清洗结果按频道名缓存，避免内层循环重复计算）
                        if (!isset($cleanRowNameCache[$chsChannelName])) {
                            $cleanRowNameCache[$chsChannelName] = cleanChannelName($chsChannelName);
                        }
                        $cleanChsChannelName = $cleanRowNameCache[$chsChannelName];

                        // CGTN 和 CCTV 不进行模糊匹配
                        if (
                            $channelName === $groupChannelName ||
                            (
                                $fuzzyMatchingEnable &&
                                (
                                    $cleanChsChannelName === $cleanChsGroupChannelName ||
                                    (
                                        stripos($cleanChsGroupChannelName, 'CGTN') === false &&
                                        stripos($cleanChsGroupChannelName, 'CCTV') === false &&
                                        !empty($cleanChsChannelName) &&
                                        (
                                            stripos($cleanChsChannelName, $cleanChsGroupChannelName) !== false ||
                                            stripos($cleanChsGroupChannelName, $cleanChsChannelName) !== false
                                        )
                                    ) ||
                                    (
                                        strpos($groupChannelName, 'regex:') === 0 &&
                                        @preg_match(substr($groupChannelName, 6), $channelName . $cleanChsChannelName)
                                    )
                                )
                            )
                        ) {
                            // 更新信息
                            $extInfOptStr = extractExtInfOpt($streamUrl);
                            $m3uStreamUrl = $streamUrl . (($m3uCommentEnabled && strpos($streamUrl, '$') === false) ? "\${$groupPrefix}{$groupTitle}" : "");
                            $rowGroupTitle = $templateGroupTitle === 'default' ? $groupPrefix . $groupTitle : $templateGroupTitle;
                            $row['groupTitle'] = $rowGroupTitle;
                            $row['rawGroupTitle'] = $groupTitle;

                            // 频道名模式
                            $isOriginalNameMode = ($Config['live_channel_name_mode'] ?? 0) == 1;
                            $isRegexChannel = strpos($groupChannelName, 'regex:') === 0;
                            $finalChannelName = ($isOriginalNameMode || $isRegexChannel)
                                ? $channelName   // 原始频道名
                                : $groupChannelName; // 模板频道名

                            $row['channelName'] = $finalChannelName;

                            // 过滤重复数据
                            $channelKey = $rowGroupTitle . $finalChannelName . $streamUrl;
                            if (!isset($processedChannelData[$channelKey]) && !$disable) {
                                $processedChannelData[$channelKey] = true;
                                $newChannelData[] = $row;
                            } else {
                                continue;
                            }

                            // 生成 M3U 内容
                            $extInfLine = "#EXTINF:-1" . 
                                ($tvgId && $liveTvgIdEnable ? " tvg-id=\"$tvgId\"" : "") . 
                                ($tvgName && $liveTvgNameEnable ? " tvg-name=\"$tvgName\"" : "") . 
                                ($iconUrl && $liveTvgLogoEnable ? " tvg-logo=\"$iconUrl\"" : "") . 
                                ($ku9SecondaryGrouping ? " category=\"{$row['category']}\"" : "") . 
                                " group-title=\"$rowGroupTitle\"" . 
                                $extInfOptStr . "," . 
                                $finalChannelName;

                            $m3uContent .= $extInfLine . "\n" . $m3uStreamUrl . "\n";
                        }
                    }
                }
            }
        }
    } else {
        // 处理没有模板及仅保存修改信息的情况
        foreach ($channelData as $row) {
            [
                'groupPrefix' => $groupPrefix,
                'groupTitle'  => $groupTitle,
                'channelName' => $channelName,
                'streamUrl'   => $streamUrl,
                'iconUrl'     => $iconUrl,
                'tvgId'       => $tvgId,
                'tvgName'     => $tvgName,
                'disable'     => $disable
            ] = $row;
            $row['rawGroupTitle'] = $groupTitle;
            $newChannelData[] = $row;

            // 过滤重复数据
            $channelKey = $groupPrefix . $groupTitle . $channelName . $streamUrl;
            if (!isset($processedChannelData[$channelKey]) && !$disable) {
                $processedChannelData[$channelKey] = true;
            } else {
                continue;
            }
            
            // 提取 #EXTINFOPT 行内容
            $extInfOptStr = extractExtInfOpt($streamUrl);

            // 如果关闭 ku9SecondaryGrouping，将 groupPrefix 信息追加到 groupTitle
            $rowGroupTitle = $groupTitle;
            if (!$ku9SecondaryGrouping && $fileName === 'tv' && $groupPrefix && $groupTitle) {
                $rowGroupTitle = $groupPrefix . $groupTitle;
            }

            // 生成 M3U 内容
            $extInfLine = "#EXTINF:-1" . 
                ($tvgId && $liveTvgIdEnable ? " tvg-id=\"$tvgId\"" : "") . 
                ($tvgName && $liveTvgNameEnable ? " tvg-name=\"$tvgName\"" : "") . 
                ($iconUrl && $liveTvgLogoEnable ? " tvg-logo=\"$iconUrl\"" : "") . 
                ($ku9SecondaryGrouping ? " category=\"{$row['category']}\"" : "") . 
                ($rowGroupTitle ? " group-title=\"$rowGroupTitle\"" : "") . 
                $extInfOptStr . 
                ",$channelName";

            $m3uStreamUrl = $streamUrl . (($m3uCommentEnabled && strpos($streamUrl, '$') === false) ? "\${$groupPrefix}{$groupTitle}" : "");
            $m3uContent .= $extInfLine . "\n" . $m3uStreamUrl . "\n";
        }
    }
    $channelData = $newChannelData;

    // 生成 TXT 内容
    $txtContent = "";

    $groupedData = [];
    $groupHeaders = [];

    // 生成更新时间
    if ($genLiveUpdateTime) {
        if ($ku9SecondaryGrouping) {
            $groupedData['更新时间']['更新时间'][] = "$updateTime,null";
        } else {
            $groupedData['更新时间'][] = "$updateTime,null";
        }
    }

    foreach ($channelData as $row) {
        [
            'groupPrefix' => $groupPrefix,
            'groupTitle'  => $groupTitle,
            'rawGroupTitle' => $rawGroupTitle,
            'channelName' => $channelName,
            'streamUrl'   => $streamUrl,
            'disable'     => $disable
        ] = $row;
        if ($disable) continue;

        // 一级 / 二级分组
        if ($ku9SecondaryGrouping) {
            $genre = $groupTitle ?: '未分组';
        } else {
            $genre = ($fileName === 'tv' && !$liveTemplateEnable && $groupPrefix ? $groupPrefix  : '') . $groupTitle ?: '未分组';
        }

        // 提取 UA 和 Referrer
        if (preg_match_all('/#EXTVLCOPT:http-(user-agent|referrer)=([^\s<]+)/i', $streamUrl, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $m) {
                $key   = strtolower($m[1]); // user-agent 或 referrer
                $value = $m[2];

                $ku9SecondaryGrouping
                    ? $groupHeaders[$row['category']][$genre][$key] = $value
                    : $groupHeaders[$genre][$key] = $value;
            }
        }

        // 提取 EXTKU9OPT
        if (preg_match('/#EXTKU9OPT:([^\n]+)/', $streamUrl, $m)) {
            $value = trim($m[1]);
            $ku9SecondaryGrouping
                ? $groupHeaders[$row['category']][$genre]['ku9opt'] = $value
                : $groupHeaders[$genre]['ku9opt'] = $value;
        }

        // 取最后一行 URL
        $parts = explode("\n", $streamUrl);
        $rawUrl = end($parts);

        $txtStreamUrl = (!empty($txtCommentEnabled) && strpos($rawUrl, '$') === false)
            ? $rawUrl . "\${$groupPrefix}{$rawGroupTitle}"
            : $rawUrl;

        if ($ku9SecondaryGrouping) {
            $groupedData[$row['category']][$genre][] = $channelName . ',' . $txtStreamUrl;
        } else {
            $groupedData[$genre][] = $channelName . ',' . $txtStreamUrl;
        }
    }

    // 统一生成 TXT
    foreach ($groupedData as $groupKey => $genres) {
        if ($ku9SecondaryGrouping) {
            $txtContent .= "{$groupKey},#group#\n\n";
        } else {
            $genres = [$groupKey => $genres]; // 单层结构也统一处理
        }

        foreach ($genres as $genre => $channels) {
            $headers = $ku9SecondaryGrouping
                ? ($groupHeaders[$groupKey][$genre] ?? [])
                : ($groupHeaders[$genre] ?? []);

            $headerStr = '';
            $ku9Str = '';
            if (!empty($headers)) {
                $parts = [];
                if (!empty($headers['user-agent'])) $parts[] = '"User-Agent":"' . $headers['user-agent'] . '"';
                if (!empty($headers['referrer']))  $parts[] = '"Referer":"' . $headers['referrer'] . '"';
                if ($parts) $headerStr = ',HEADERS={' . implode(',', $parts) . '}';

                if (!empty($headers['ku9opt']))  $ku9Str = ($headerStr ? '#' : ',') . $headers['ku9opt'];
            }

            $txtContent .=
                $genre . ',#genre#'
                . $headerStr
                . $ku9Str
                . "\n"
                . implode("\n", $channels) . "\n\n";
        }
    }
    
    $txtContent = trim($txtContent);

    // 如果 fileName 是 tv，则只保存加密名的文件，并更新数据库
    if ($fileName === 'tv') {
        $fileName = 'file/' . md5($liveSourceConfig);

        // 删除与重建放在同一事务中，避免并发读者在提交前读到空列表
        $db->beginTransaction();
        try {
            // 删除当前 liveSourceConfig 对应的旧数据
            $stmt = $db->prepare("DELETE FROM channels WHERE config = ?");
            $stmt->execute([$liveSourceConfig]);

            // 批量插入新数据
            $insertStmt = $db->prepare("
                INSERT INTO channels (
                    groupPrefix, groupTitle, channelName, chsChannelName, streamUrl,
                    iconUrl, tvgId, tvgName, disable, modified,
                    source, tag, config
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            foreach ($channelData as $row) {
                $insertStmt->execute([
                    $row['groupPrefix'] ?? '',
                    $row['groupTitle'] ?? '',
                    $row['channelName'] ?? '',
                    $row['chsChannelName'] ?? '',
                    $row['streamUrl'] ?? '',
                    $row['iconUrl'] ?? '',
                    $row['tvgId'] ?? '',
                    $row['tvgName'] ?? '',
                    $row['disable'] ?? 0,
                    $row['modified'] ?? 0,
                    $row['source'] ?? '',
                    $row['tag'] ?? '',
                    $liveSourceConfig
                ]);
            }
            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            throw $e;
        }
    }

    // 保存 M3U / TXT 文件（原子替换，避免并发请求读到写了一半的文件）
    writeFileAtomic("{$liveDir}{$fileName}.m3u", $m3uContent);
    writeFileAtomic("{$liveDir}{$fileName}.txt", $txtContent);
}

// 加密 URL
// 新格式：'v2:' + base64url(12 字节随机 nonce | 16 字节 GCM tag | 密文)，带完整性校验可防篡改；
// 旧格式（固定 IV 的 AES-256-CBC）仍可解密，保证已分发出去的代理链接继续可用。
function encryptUrl($url, $token) {
    $key = hash('sha256', (string)$token, true);
    $nonce = random_bytes(12);
    $tag = '';
    $cipher = openssl_encrypt((string)$url, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag);
    if ($cipher === false) {
        return '';
    }
    return 'v2:' . rtrim(strtr(base64_encode($nonce . $tag . $cipher), '+/', '-_'), '=');
}

// 解密 URL
function decryptUrl($enc, $token) {
    $enc = (string)$enc;
    $key = hash('sha256', (string)$token, true);

    if (strpos($enc, 'v2:') === 0) {
        $raw = base64_decode(strtr(substr($enc, 3), '-_', '+/'), true);
        if ($raw === false || strlen($raw) < 28) return false;
        $nonce  = substr($raw, 0, 12);
        $tag    = substr($raw, 12, 16);
        $cipher = substr($raw, 28);
        return openssl_decrypt($cipher, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag);
    }

    // 兼容旧版：AES-256-CBC + 固定 IV（md5(token)）
    $oldKey = substr(hash('sha256', (string)$token), 0, 32);
    $oldIv  = substr(hash('md5', (string)$token), 0, 16);
    return openssl_decrypt(base64_decode($enc), 'AES-256-CBC', $oldKey, OPENSSL_RAW_DATA, $oldIv);
}
?>
