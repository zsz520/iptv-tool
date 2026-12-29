<?php
/**
 * @file manage.php
 * @brief 管理页面部分
 *
 * 管理界面脚本，用于处理会话管理、密码更改、登录验证、配置更新、更新日志展示等功能。
 *
 * 作者: Tak
 * GitHub: https://github.com/taksssss/iptv-tool
 */

// 引入公共脚本，初始化数据库
require_once 'public.php';
initialDB();

// 会话 Cookie 加固：HttpOnly + SameSite=Lax，HTTPS 下自动加 Secure
$isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
session_set_cookie_params([
    'lifetime' => 0,
    'path'     => '/',
    'httponly' => true,
    'secure'   => $isHttps,
    'samesite' => 'Lax',
]);
session_start();

// 跨站请求防护：所有 POST 请求及带查询参数的动作请求必须来自同源，防止 CSRF 触发改配置/删数据/写文件
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' || !empty($_GET)) {
    if (!isSameOriginRequest()) {
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'message' => '跨站请求被拒绝']);
        exit;
    }
}

// 首次进入界面，检查 crond.php 是否运行正常（读取 PID 文件判断存活，不再依赖 ps/grep）
if ($Config['interval_time'] !== 0 && $_SERVER['REQUEST_METHOD'] === 'GET' && empty($_GET)) {
    $crondPid = (int)@file_get_contents(__DIR__ . '/data/crond.pid');
    $crondAlive = false;
    if ($crondPid > 0) {
        $crondAlive = function_exists('posix_kill') ? @posix_kill($crondPid, 0) : @is_dir('/proc/' . $crondPid);
    }
    if (!$crondAlive) {
        spawnBackgroundPhp('crond.php');
    }
}

// 简单随机字符串函数
function randStr($len = 10) {
    return substr(bin2hex(random_bytes($len)), 0, $len);
}

// 校验管理密码：支持 password_hash 存储，并兼容旧版 md5 哈希（登录成功后自动升级）
function verifyManagePassword($input, $stored) {
    if (!is_string($input) || !is_string($stored) || $stored === '') return false;
    if (password_get_info($stored)['algoName'] !== 'unknown') {
        return password_verify($input, $stored);
    }
    if (preg_match('/^[a-f0-9]{32}$/i', $stored)) {
        return hash_equals(strtolower($stored), md5($input));
    }
    return false;
}

$needSave = false;

// 首次使用，提示修改密码
$forceChangePassword = empty($Config['manage_password']);

// 统一检查几个字段
foreach (['token', 'user_agent'] as $k) {
    if (empty($Config[$k])) {
        $Config[$k] = randStr();
        $needSave = true;
    }
}

if ($needSave) {
    file_put_contents(
        $configPath,
        json_encode($Config, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE),
        LOCK_EX
    );
}

// 处理密码更新请求
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['change_password'])) {
    $newPassword = is_string($_POST['new_password'] ?? null) ? $_POST['new_password'] : '';
    $oldPassword = is_string($_POST['old_password'] ?? null) ? $_POST['old_password'] : '';

    if ($newPassword === '') {
        $passwordChangeError = "新密码不能为空";
    } elseif (empty($forceChangePassword) && !verifyManagePassword($oldPassword, $Config['manage_password'])) {
        // 如果不是强制设置密码，则验证原密码
        $passwordChangeError = "原密码错误";
    } else {
        // 更新密码（password_hash 存储）并写入配置
        $Config['manage_password'] = password_hash($newPassword, PASSWORD_DEFAULT);
        file_put_contents($configPath, json_encode($Config, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), LOCK_EX);
        $passwordChanged = true;
        $forceChangePassword = false;
    }
}

// 检查是否提交登录表单
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['login'])) {
    $inputPassword = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';

    // 验证密码
    if (verifyManagePassword($inputPassword, $Config['manage_password'])) {
        // 登录成功后重建会话 ID，防止会话固定攻击
        session_regenerate_id(true);
        $_SESSION['loggedin'] = true;
        // 旧版 md5 哈希在登录成功后自动升级为 password_hash
        if (password_get_info($Config['manage_password'])['algoName'] === 'unknown') {
            $Config['manage_password'] = password_hash($inputPassword, PASSWORD_DEFAULT);
            file_put_contents($configPath, json_encode($Config, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), LOCK_EX);
        }
    } else {
        $error = "密码错误";
    }
}

// 处理密码更改成功后的提示
$passwordChangedMessage = isset($passwordChanged) ? "<p style='color:green;'>密码已更改</p>" : '';
$passwordChangeErrorMessage = isset($passwordChangeError) ? "<p style='color:red;'>$passwordChangeError</p>" : '';

// 检查是否已登录
if (!isset($_SESSION['loggedin']) || $_SESSION['loggedin'] !== true) {
    // 显示登录表单
    include 'assets/html/login.html';
    exit;
} else {
    session_write_close();
}

// 频道排序
function sortChannels($channels) {
    $groups = [[], [], []]; // 数字、英文、中文
    foreach ($channels as $ch) {
        $first = mb_substr($ch, 0, 1, 'UTF-8');
        if (preg_match('/[0-9]/', $first)) $groups[0][] = $ch;
        elseif (preg_match('/[A-Za-z]/', $first)) $groups[1][] = $ch;
        else $groups[2][] = $ch;
    }

    // 数字、英文始终使用自然排序
    usort($groups[0], 'strnatcasecmp');
    usort($groups[1], 'strnatcasecmp');

    // 中文有 Collator 用拼音排序，否则使用自然排序
    if (class_exists('Collator')) {
        (new Collator('zh_CN'))->sort($groups[2]);
    } else {
        usort($groups[2], 'strnatcasecmp');
    }

    return array_merge(...$groups);
}

// 更新配置
function updateConfigFields() {
    global $Config, $configPath;

    // 允许通过「保存配置」表单提交的字段白名单：
    // 1) 防止任意 POST 键经 ${$key} 动态变量覆盖局部变量或写入配置（如 configPath、manage_password）
    // 2) 仅接受标量值，避免数组注入
    $allowed_post_keys = [
        'xml_urls', 'days_to_keep', 'start_time', 'end_time', 'interval_hour', 'interval_minute',
        'channel_mappings', 'channel_bind_epg',
        'gen_xml', 'include_future_only', 'channel_fuzzy_match', 'ret_default', 'cht_to_chs', 'db_type',
        'cached_type', 'mysql_host', 'mysql_dbname', 'mysql_username', 'mysql_password',
        'gen_list_enable', 'check_update', 'proxy', 'token_range', 'user_agent_range', 'notify',
        'access_log_enable', 'target_time_zone', 'ip_list_mode', 'live_source_config', 'live_url_comment',
        'live_tvg_logo_enable', 'live_tvg_id_enable', 'live_tvg_name_enable', 'live_source_auto_sync',
        'live_channel_name_process', 'gen_live_update_time', 'm3u_icon_first', 'ku9_secondary_grouping',
        'tag_gen_mode', 'check_speed_filter', 'min_resolution_width', 'min_resolution_height',
        'urls_limit', 'sort_by_delay', 'check_speed_auto_sync', 'check_speed_interval_factor',
    ];
    $config_keys = array_values(array_filter(array_keys($_POST), function($key) use ($allowed_post_keys) {
        return in_array($key, $allowed_post_keys, true) && isset($_POST[$key]) && is_scalar($_POST[$key]);
    }));

    // 未被提交的字段沿用当前配置值，避免未定义变量
    $xml_urls         = implode("\n", (array)($Config['xml_urls'] ?? []));
    $start_time       = $Config['start_time'] ?? '00:00';
    $end_time         = $Config['end_time'] ?? '23:59';
    $interval_hour    = intdiv((int)($Config['interval_time'] ?? 0), 3600);
    $interval_minute  = intdiv((int)($Config['interval_time'] ?? 0) % 3600, 60);
    $mysql_host       = $Config['mysql']['host'] ?? '';
    $mysql_dbname     = $Config['mysql']['dbname'] ?? '';
    $mysql_username   = $Config['mysql']['username'] ?? '';
    $mysql_password   = $Config['mysql']['password'] ?? '';
    $target_time_zone = $Config['target_time_zone'] ?? 0;

    foreach ($config_keys as $key) {
        if ($key === 'target_time_zone') {
            ${$key} = ($_POST[$key] === '0') ? 0 : $_POST[$key];
        } else {
            ${$key} = is_numeric($_POST[$key]) ? intval($_POST[$key]) : $_POST[$key];
        }
    }

    // 处理 URL 列表和频道别名
    $xml_urls = array_values(array_map(function($url) {
        return preg_replace('/^#\s*(\S+)(\s*#.*)?$/', '# $1$2', trim(str_replace(["，", "：", "！"], [",", ":", "!"], $url)));
    }, explode("\n", $xml_urls)));
    
    $interval_time = $interval_hour * 3600 + $interval_minute * 60;
    $mysql = ["host" => $mysql_host, "dbname" => $mysql_dbname, "username" => $mysql_username, "password" => $mysql_password];

    // 解析频道别名
    $channel_mappings = [];
    if ($mappings = trim($_POST['channel_mappings'] ?? '')) {
        foreach (explode("\n", $mappings) as $line) {
            if ($line = trim($line)) {
                list($search, $replace) = preg_split('/=》|=>/', $line);
                $channel_mappings[trim($search)] = str_replace("，", ",", trim($replace));
            }
        }
    }

    // 解析频道 EPG 数据
    $channel_bind_epg = isset($_POST['channel_bind_epg']) ? array_filter(array_reduce(json_decode($_POST['channel_bind_epg'], true), function($result, $item) {
        $epgSrc = preg_replace('/^【已停用】/', '', $item['epg_src']);
        if (!empty($item['channels'])) $result[$epgSrc] = str_replace("，", ",", trim($item['channels']));
        return $result;
    }, [])) : $Config['channel_bind_epg'];

    // 更新 $Config
    $oldConfig = $Config;
    $config_keys_filtered = array_filter($config_keys, function($key) {
        return !preg_match('/^(mysql_|interval_)/', $key);
    });
    $config_keys_new = ['channel_bind_epg', 'interval_time', 'mysql'];
    $config_keys_save = array_merge($config_keys_filtered, $config_keys_new);

    foreach ($config_keys_save as $key) {
        if (isset($$key)) {
            $Config[$key] = $$key;
        }
    }

    // 检查 MySQL 有效性
    $db_type_set = true;
    if ($Config['db_type'] === 'mysql') {
        try {
            $dsn = "mysql:host={$Config['mysql']['host']};dbname={$Config['mysql']['dbname']};charset=utf8mb4";
            $db = new PDO($dsn, $Config['mysql']['username'] ?? null, $Config['mysql']['password'] ?? null);
            $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        } catch (PDOException $e) {
            $Config['db_type'] = 'sqlite';
            $db_type_set = false;
        }
    }

    // 将新配置写回 config.json
    file_put_contents($configPath, json_encode($Config, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), LOCK_EX);

    // 重新启动 crond.php ，设置新的定时任务
    if ($oldConfig['start_time'] !== $start_time || $oldConfig['end_time'] !== $end_time || $oldConfig['interval_time'] !== $interval_time) {
        spawnBackgroundPhp('crond.php');
    }

    // 清空缓存
    cacheFlush();

    return ['db_type_set' => $db_type_set];
}

// 处理服务器请求
try {
    $requestMethod = $_SERVER['REQUEST_METHOD'];
    $dbResponse = null;

    if ($requestMethod === 'GET') {

        // 确定操作类型
        $action_map = [
            'get_config', 'get_env', 'get_update_logs', 'get_cron_logs', 'get_channel',
            'get_epg_by_channel', 'get_icon', 'get_channel_bind_epg', 'get_channel_match', 'get_gen_list',
            'get_live_data', 'parse_source_info', 'download_source_data', 'delete_unused_icons',
            'delete_source_config', 'delete_unused_live_data', 'get_version_log', 'get_readme_content',
            'get_access_log', 'download_access_log', 'get_access_stats', 'clear_access_log', 'filter_access_log_by_ip',
            'get_ip_list', 'get_ip_location', 'test_redis', 'test_proxy'
        ];
        $action = key(array_intersect_key($_GET, array_flip($action_map))) ?: '';

        // 根据操作类型执行不同的逻辑
        switch ($action) {
            case 'get_config':
                // 获取配置信息
                $dbResponse = $Config;
                
                // 脱敏：不把管理密码哈希与数据库/缓存密码下发给前端（前端仅使用 token、token_md5 等字段）
                unset($dbResponse['manage_password']);
                if (isset($dbResponse['mysql']) && is_array($dbResponse['mysql'])) {
                    unset($dbResponse['mysql']['password']);
                }
                if (isset($dbResponse['redis']) && is_array($dbResponse['redis'])) {
                    unset($dbResponse['redis']['password']);
                }

                // 同时返回 MD5 token
                if (isset($dbResponse['token'])) {
                    $dbResponse['token_md5'] = substr(md5($dbResponse['token']), 0, 8);
                }
                break;

            case 'get_env':
                // 获取 serverUrl、rewriteEnable
                $rewriteEnable = $_SERVER['REWRITE_ENABLE'] ?? 0;
                $dbResponse = ['server_url' => $serverUrl, 'rewrite_enable' => $rewriteEnable];
                break;

            case 'get_update_logs':
                // 获取更新日志
                $dbResponse = $db->query("SELECT * FROM update_log")->fetchAll(PDO::FETCH_ASSOC);
                break;

            case 'get_cron_logs':
                // 获取 cron 日志
                $dbResponse = $db->query("SELECT * FROM cron_log")->fetchAll(PDO::FETCH_ASSOC);
                break;

            case 'get_channel':
                // 获取频道
                $channels = $db->query("SELECT DISTINCT channel FROM epg_data ORDER BY channel ASC")->fetchAll(PDO::FETCH_COLUMN);
                $channels = sortChannels($channels);

                // 将频道忽略字符插入到频道列表的开头
                $channel_ignore_chars = [
                    ['original' => '【频道忽略字符】', 'mapped' => $Config['channel_ignore_chars'] ?? "&nbsp, -"]
                ];

                $channelMappings = $Config['channel_mappings'];
                $mappedChannels = $channel_ignore_chars;
                foreach ($channelMappings as $mapped => $original) {
                    if (($index = array_search(strtoupper($mapped), $channels)) !== false) {
                        $mappedChannels[] = [
                            'original' => $mapped,
                            'mapped' => $original
                        ];
                        unset($channels[$index]); // 从剩余频道中移除
                    }
                }
                foreach ($channels as $channel) {
                    $mappedChannels[] = [
                        'original' => $channel,
                        'mapped' => ''
                    ];
                }
                $dbResponse = [
                    'channels' => $mappedChannels,
                    'count' => count($mappedChannels)
                ];
                break;

            case 'get_epg_by_channel':
                // 查询
                $channel = $_GET['channel'];
                $date = urldecode($_GET['date']);
                $stmt = $db->prepare("SELECT epg_diyp FROM epg_data WHERE channel = :channel AND date = :date");
                $stmt->execute([':channel' => $channel, ':date' => $date]);
                $result = $stmt->fetch(PDO::FETCH_ASSOC); // 获取单条结果
                if ($result) {
                    $epgData = json_decode($result['epg_diyp'], true);
                    $epgSource = $epgData['source'] ?? '';
                    $epgOutput = "";
                    foreach ($epgData['epg_data'] as $epgItem) {
                        $epgOutput .= "{$epgItem['start']} {$epgItem['title']}\n";
                    }            
                    $dbResponse = ['channel' => $channel, 'source' => $epgSource, 'date' => $date, 'epg' => trim($epgOutput)];
                } else {
                    $dbResponse = ['channel' => $channel, 'source' => '', 'date' => $date, 'epg' => '无节目信息'];
                }
                break;

            case 'get_icon':
                // 是否显示无节目单的内置台标
                if(isset($_GET['get_all_icon'])) {
                    $iconList = $iconListMerged;
                }
                
                // 获取并合并数据库中的频道和 $iconList 中的频道，去重后按字母排序
                $allChannels = array_unique(array_merge(
                    $db->query("SELECT DISTINCT channel FROM epg_data ORDER BY channel ASC")->fetchAll(PDO::FETCH_COLUMN),
                    array_keys($iconList)
                ));
                $allChannels = sortChannels($allChannels);

                // 将默认台标插入到频道列表的开头
                $defaultIcon = [
                    ['channel' => '【默认台标】', 'icon' => $Config['default_icon'] ?? '']
                ];

                $channelsInfo = array_map(function($channel) use ($iconList) {
                    return ['channel' => $channel, 'icon' => $iconList[$channel] ?? ''];
                }, $allChannels);
                $withIcons = array_filter($channelsInfo, function($c) { return !empty($c['icon']);});
                $withoutIcons = array_filter($channelsInfo, function($c) { return empty($c['icon']);});

                $dbResponse = [
                    'channels' => array_merge($defaultIcon, $withIcons, $withoutIcons),
                    'count' => count($allChannels)
                ];
                break;

            case 'get_channel_bind_epg':
                // 获取频道绑定的 EPG
                $channels = $db->query("SELECT DISTINCT channel FROM epg_data ORDER BY channel ASC")->fetchAll(PDO::FETCH_COLUMN);
                $channelBindEpg = $Config['channel_bind_epg'] ?? [];
                $xmlUrls = $Config['xml_urls'];
                $dbResponse = array_map(function($epgSrc) use ($channelBindEpg) {
                    $cleanEpgSrc = trim(explode('#', strpos($epgSrc, '=>') !== false ? explode('=>', $epgSrc)[1] : ltrim($epgSrc, '# '))[0]);
                    $isInactive = strpos(trim($epgSrc), '#') === 0;
                    return [
                        'epg_src' => ($isInactive ? '【已停用】' : '') . $cleanEpgSrc,
                        'channels' => $channelBindEpg[$cleanEpgSrc] ?? ''
                    ];
                }, array_filter($xmlUrls, function($epgSrc) {
                    // 去除空行和包含 tvmao、cntv 的行
                    return !empty(ltrim($epgSrc, '# ')) && strpos($epgSrc, 'tvmao') === false && strpos($epgSrc, 'cntv') === false;
                }));
                $dbResponse = array_merge(
                    array_filter($dbResponse, function($item) { return strpos($item['epg_src'], '【已停用】') === false; }),
                    array_filter($dbResponse, function($item) { return strpos($item['epg_src'], '【已停用】') !== false; })
                );
                break;

            case 'get_channel_match':
                // 获取频道匹配
                $channels = $db->query("SELECT channel FROM gen_list")->fetchAll(PDO::FETCH_COLUMN);
                if (empty($channels)) {
                    echo json_encode(['ori_channels' => [], 'clean_channels' => [], 'match' => [], 'type' => []]);
                    exit;
                }
                $lines = implode("\n", array_map('cleanChannelName', $channels));
                $cleanChannels = explode("\n", ($Config['cht_to_chs'] ?? false) ? t2s($lines) : $lines);
                // 去重后用哈希表做精确匹配，避免 in_array 在循环内退化为 O(N²)
                $epgData = array_values(array_unique($db->query("SELECT channel FROM epg_data")->fetchAll(PDO::FETCH_COLUMN)));
                $epgSet = array_flip($epgData);
                $channelMap = array_combine($cleanChannels, $channels);
                $matches = [];
                foreach ($cleanChannels as $cleanChannel) {
                    $originalChannel = $channelMap[$cleanChannel];
                    $matchResult = null;
                    $matchType = '未匹配';
                    if (isset($epgSet[$cleanChannel])) {
                        $matchResult = $cleanChannel;
                        $matchType = '精确匹配';
                        if ($cleanChannel !== $originalChannel) {
                            $matchType = '繁简/别名/忽略';
                        }
                    } else {
                        foreach ($epgData as $epgChannel) {
                            if (stripos($epgChannel, $cleanChannel) !== false) {
                                if (!isset($matchResult) || mb_strlen($epgChannel) < mb_strlen($matchResult)) {
                                    $matchResult = $epgChannel;
                                    $matchType = '正向模糊';
                                }
                            } elseif (stripos($cleanChannel, $epgChannel) !== false) {
                                if (!isset($matchResult) || mb_strlen($epgChannel) > mb_strlen($matchResult)) {
                                    $matchResult = $epgChannel;
                                    $matchType = '反向模糊';
                                }
                            }
                        }
                    }
                    $matches[$cleanChannel] = [
                        'ori_channel' => $originalChannel,
                        'clean_channel' => $cleanChannel,
                        'match' => $matchResult,
                        'type' => $matchType
                    ];
                }
                $dbResponse = $matches;
                break;

            case 'get_gen_list':
                // 获取生成列表
                $dbResponse = $db->query("SELECT channel FROM gen_list")->fetchAll(PDO::FETCH_COLUMN);
                break;
            
            case 'get_live_data':
                // 读取直播源文件内容
                if (isset($_GET['live_source_config']) && is_string($_GET['live_source_config'])) {
                    $Config['live_source_config'] = $_GET['live_source_config'];
                    file_put_contents($configPath, json_encode($Config, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), LOCK_EX);
                }
                
                $sourceJsonPath = $liveDir . 'source.json';
                $templateJsonPath = $liveDir . 'template.json';
                
                if (!file_exists($sourceJsonPath)) {
                    $sourceTxtPath = $liveDir . 'source.txt';
                    $default = file_exists($sourceTxtPath)
                        ? array_values(array_filter(array_map('trim', file($sourceTxtPath))))
                        : [];
                
                    file_put_contents($sourceJsonPath, json_encode(['default' => $default], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
                
                    if (file_exists($sourceTxtPath)) {
                        @unlink($sourceTxtPath);
                    }
                }
                
                if (!file_exists($templateJsonPath) && file_exists($templateTxtPath = $liveDir . 'template.txt')) {
                    file_put_contents($templateJsonPath, json_encode([
                        'default' => array_values(array_filter(array_map('trim', file($templateTxtPath))))
                    ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
                    @unlink($templateTxtPath);
                }
                
                $sourceJson = json_decode(@file_get_contents($sourceJsonPath), true) ?: [];
                $templateJson = json_decode(@file_get_contents($templateJsonPath), true) ?: [];
                $liveSourceConfig = $Config['live_source_config'] ?? 'default';
                $liveSourceConfig = isset($sourceJson[$liveSourceConfig]) ? $liveSourceConfig : 'default';
                $sourceContent = implode("\n", $sourceJson[$liveSourceConfig] ?? []);
                $templateContent = implode("\n", $templateJson[$liveSourceConfig] ?? []);

                // 生成配置下拉 HTML
                $configOptionsHtml = '';
                foreach ($sourceJson as $key => $_) {
                    $selected = ($key == $liveSourceConfig) ? 'selected' : '';
                    $label = htmlspecialchars($key);
                    $display = ($key === 'default') ? '默认' : $label;
                    $configOptionsHtml .= "<option value=\"$label\" $selected>$display</option>\n";
                }

                // 获取分页参数
                $page = isset($_GET['page']) ? max(1, intval($_GET['page'])) : 1;
                $perPage = isset($_GET['per_page']) ? max(1, min(1000, intval($_GET['per_page']))) : 100;
                $offset = ($page - 1) * $perPage;
                
                // 获取搜索关键词
                $searchKeyword = isset($_GET['search']) ? trim($_GET['search']) : '';
                $searchCondition = '';
                $searchParams = [$liveSourceConfig];
                
                if (!empty($searchKeyword)) {
                    $searchCondition = " AND (
                        c.channelName LIKE ? OR 
                        c.groupPrefix LIKE ? OR 
                        c.groupTitle LIKE ? OR 
                        c.streamUrl LIKE ? OR 
                        c.tvgId LIKE ? OR 
                        c.tvgName LIKE ?
                    )";
                    $searchPattern = '%' . $searchKeyword . '%';
                    $searchParams = array_merge($searchParams, array_fill(0, 6, $searchPattern));
                }

                // 获取总数
                $countSql = "SELECT COUNT(*) FROM channels c WHERE c.config = ?" . $searchCondition;
                $countStmt = $db->prepare($countSql);
                $countStmt->execute($searchParams);
                $totalCount = $countStmt->fetchColumn();

                // 读取频道数据（分页），并合并测速信息
                $dataSql = "
                    SELECT 
                        c.*, 
                        REPLACE(ci.resolution, 'x', '<br>x<br>') AS resolution,
                        CASE WHEN " . ($is_sqlite ? "ci.speed GLOB '[0-9]*'" : "ci.speed REGEXP '^[0-9]+$'") . " 
                            THEN " . ($is_sqlite ? "ci.speed || '<br>ms'" : "CONCAT(ci.speed, '<br>ms')") . " 
                            ELSE ci.speed 
                        END AS speed
                    FROM channels c
                    LEFT JOIN channels_info ci ON c.streamUrl = ci.streamUrl
                    WHERE c.config = ?" . $searchCondition . "
                    LIMIT ? OFFSET ?
                ";
                $stmt = $db->prepare($dataSql);
                $stmt->execute(array_merge($searchParams, [$perPage, $offset]));
                $channelsData = $stmt->fetchAll(PDO::FETCH_ASSOC);
                
                $dbResponse = [
                    'source_content' => $sourceContent,
                    'template_content' => $templateContent,
                    'channels' => $channelsData,
                    'config_options_html' => $configOptionsHtml,
                    'total_count' => $totalCount,
                    'page' => $page,
                    'per_page' => $perPage,
                ];
                break;

            case 'parse_source_info':
                // 解析直播源
                $parseResult = doParseSourceInfo();
                if ($parseResult !== true) {
                    $dbResponse = ['success' => 'part', 'message' => $parseResult];
                } else {
                    $dbResponse = ['success' => 'full'];
                }
                break;

            case 'download_source_data':
                // 下载直播源数据（仅允许 http/https，防止 file:// 等协议被滥用）
                $url = filter_var(($_GET['url'] ?? ''), FILTER_VALIDATE_URL);
                $urlScheme = $url ? strtolower((string)parse_url($url, PHP_URL_SCHEME)) : '';
                if ($url && in_array($urlScheme, ['http', 'https'], true)) {
                    $result = httpRequest($url, '', 5);
                    if ($result['success']) {
                        $dbResponse = ['success' => true, 'data' => $result['body']];
                    } else {
                        $dbResponse = ['success' => false, 'message' => $result['error'] ?: '无法获取 URL 内容'];
                    }
                } else {
                    $dbResponse = ['success' => false, 'message' => '无效的URL'];
                }
                break;

            case 'delete_unused_icons':
                // 清理未在使用的台标
                $iconUrls = array_merge($iconList, [$Config["default_icon"]]);
                $iconPath = __DIR__ . '/data/icon';
                $deletedCount = 0;
                foreach (array_diff(scandir($iconPath), ['.', '..']) as $file) {
                    $iconRltPath = "/data/icon/$file";
                    if (!in_array($iconRltPath, $iconUrls) && @unlink("$iconPath/$file")) {
                        $deletedCount++;
                    }
                }
                $dbResponse = ['success' => true, 'message' => "共清理了 $deletedCount 个台标"];
                break;

            case 'delete_source_config':
                // 删除直播源配置
                $config = $_GET['live_source_config'];
                $db->prepare("DELETE FROM channels WHERE config = ?")->execute([$config]);
                foreach (['source', 'template'] as $file) {
                    $filePath = $liveDir . "{$file}.json";
                    if (file_exists($filePath)) {
                        $json = json_decode(file_get_contents($filePath), true);
                        if (isset($json[$config])) {
                            unset($json[$config]);
                            file_put_contents($filePath, json_encode($json, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
                        }
                    }
                }
                $id = md5($config);
                foreach (['m3u', 'txt'] as $ext) {
                    @unlink("$liveFileDir{$id}.{$ext}");
                }
                exit;

            case 'delete_unused_live_data':
                // 清理未在使用的直播源缓存、未出现在频道列表中的修改记录
                $sourceFilePath = $liveDir . 'source.json';
                $sourceJson = json_decode(@file_get_contents($sourceFilePath), true);
                $urls = [];
                foreach ((array)$sourceJson as $key => $list) {
                    if (is_array($list)) {
                        $urls = array_merge($urls, $list);
                    }
                    $urls[] = $key;
                }
            
                // 处理直播源 URL，去掉注释并清理格式
                $cleanUrls = array_map(function($url) {
                    return trim(explode('#', ltrim($url, '# '))[0]);
                }, $urls);
            
                // 删除未被使用的 /file 缓存文件
                $parentRltPath = '/' . basename(__DIR__) . '/data/live/file/';
                $deletedFileCount = 0;
                foreach (scandir($liveFileDir) as $file) {
                    if ($file === '.' || $file === '..') continue;
            
                    $fileRltPath = $parentRltPath . $file;
                    $matched = false;
                    foreach ($cleanUrls as $url) {
                        if (!$url) continue;
                        $urlMd5 = md5($url);
                        if (stripos($fileRltPath, $url) !== false || stripos($fileRltPath, $urlMd5) !== false) {
                            $matched = true;
                            break;
                        }
                    }
                    if (!$matched && @unlink($liveFileDir . $file)) {
                        $deletedFileCount++;
                    }
                }
                @unlink($liveDir . 'tv.m3u');
                @unlink($liveDir . 'tv.txt');
            
                // 清除数据库中所有 channels.modified = 1 的记录（不分配置）
                $stmt = $db->prepare("UPDATE channels SET modified = 0 WHERE modified = 1");
                $stmt->execute();

                // 清除数据库中所有 __HISTORY__ 记录（不分配置）
                $stmt = $db->prepare("DELETE FROM channels WHERE config LIKE ?");
                $stmt->execute(['%__HISTORY__%']);
            
                // 返回清理结果
                $dbResponse = [
                    'success' => true,
                    'message' => "共清理了 $deletedFileCount 个缓存文件。<br>已清除所有修改标记。<br>正在重新解析..."
                ];
                break;

            case 'get_version_log':
                // 获取更新日志
                $checkUpdateEnable = !isset($Config['check_update']) || $Config['check_update'] == 1;
                $checkUpdate = !empty($_GET['do_check_update']);
                if (!$checkUpdateEnable && $checkUpdate) {
                    echo json_encode(['success' => true, 'is_updated' => false]);
                    return;
                }

                $localFile = 'data/CHANGELOG.md';
                $url = 'https://gitee.com/taksssss/iptv-tool/raw/main/CHANGELOG.md';
                $isUpdated = false;
                $updateMessage = '';
                if ($checkUpdate) {
                    $remoteContent = @file_get_contents($url);
                    if ($remoteContent === false) {
                        echo json_encode(['success' => false, 'message' => '无法获取远程版本日志']);
                        return;
                    }
                    $localContent = file_exists($localFile) ? file_get_contents($localFile) : '';
                    if (strtok($localContent, "\n") !== strtok($remoteContent, "\n")) {
                        file_put_contents($localFile, $remoteContent);
                        $isUpdated = !empty($localContent) ? true : false;
                        $updateMessage = '<h3 style="color: red;">🔔 检测到新版本，请自行更新。（该提醒仅显示一次）</h3>';
                    }
                }

                $markdownContent = file_exists($localFile) ? file_get_contents($localFile) : false;
                if ($markdownContent === false) {
                    echo json_encode(['success' => false, 'message' => '无法读取版本日志']);
                    return;
                }

                require_once 'assets/Parsedown.php';
                $htmlContent = (new Parsedown())->text($markdownContent);
                $dbResponse = ['success' => true, 'content' => $updateMessage . $htmlContent, 'is_updated' => $isUpdated];
                break;

            case 'get_readme_content':
                $readmeFile = 'assets/html/readme.md';
                $readmeContent = file_exists($readmeFile) ? file_get_contents($readmeFile) : '';
                require_once 'assets/Parsedown.php';
                $htmlContent = (new Parsedown())->text($readmeContent);
                $dbResponse = ['success' => true, 'content' => $htmlContent];
                break;

            case 'get_access_log':
                $limit = isset($_GET['limit']) ? min(1000, max(1, (int)$_GET['limit'])) : 100;
                $beforeId = isset($_GET['before_id']) ? (int)$_GET['before_id'] : 0;
                $afterId = isset($_GET['after_id']) ? (int)$_GET['after_id'] : 0;
            
                if ($beforeId > 0) {
                    // 加载更早的日志（向上滚动）
                    $stmt = $db->prepare("SELECT * FROM access_log WHERE id < ? ORDER BY id DESC LIMIT ?");
                    $stmt->execute([$beforeId, $limit]);
                    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
                    $rows = array_reverse($rows); // 反转以保持时间顺序
                } elseif ($afterId > 0) {
                    // 加载新日志（轮询，限制单次返回条数，避免日志激增时一次拉取过多）
                    $stmt = $db->prepare("SELECT * FROM access_log WHERE id > ? ORDER BY id ASC LIMIT 1000");
                    $stmt->execute([$afterId]);
                    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
                } else {
                    // 初始加载最新的日志
                    $stmt = $db->prepare("SELECT * FROM access_log ORDER BY id DESC LIMIT ?");
                    $stmt->execute([$limit]);
                    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
                    $rows = array_reverse($rows); // 反转以保持时间顺序
                }
            
                if (!$rows) {
                    $dbResponse = ['success' => true, 'changed' => false, 'logs' => [], 'has_more' => false];
                    break;
                }

                // 一次性从 ip_location 表取出所有涉及 IP 的归属地
                $uniqueIps = array_unique(array_column($rows, 'client_ip'));
                $locations = [];
                if (!empty($uniqueIps)) {
                    $placeholders = implode(',', array_fill(0, count($uniqueIps), '?'));
                    $stmt = $db->prepare("SELECT ip, location FROM ip_location WHERE ip IN ($placeholders)");
                    $stmt->execute(array_values($uniqueIps));
                    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $lr) {
                        $locations[$lr['ip']] = $lr['location'];
                    }
                }
            
                $logs = [];
                $minId = PHP_INT_MAX;
                $maxId = 0;
                foreach ($rows as $row) {
                    $ip = $row['client_ip'];
                    $locationPart = isset($locations[$ip]) ? "[{$locations[$ip]}] " : '';
                    $logs[] = [
                        'id' => (int)$row['id'],
                        'text' => "[{$row['access_time']}] [{$ip}] {$locationPart}"
                            . ($row['access_denied'] ? "{$row['deny_message']} " : '')
                            . "[{$row['method']}] {$row['url']} | UA: {$row['user_agent']}"
                    ];
                    $minId = min($minId, (int)$row['id']);
                    $maxId = max($maxId, (int)$row['id']);
                }
                
                // 检查是否还有更早的日志
                $hasMore = false;
                if ($minId < PHP_INT_MAX) {
                    $checkStmt = $db->prepare("SELECT COUNT(*) FROM access_log WHERE id < ?");
                    $checkStmt->execute([$minId]);
                    $hasMore = $checkStmt->fetchColumn() > 0;
                }
            
                $dbResponse = [ 
                    'success' => true, 
                    'changed' => count($logs) > 0, 
                    'logs' => $logs, 
                    'min_id' => $minId < PHP_INT_MAX ? $minId : 0,
                    'max_id' => $maxId,
                    'has_more' => $hasMore,
                    'locations' => $locations
                ];
                break;

            case 'download_access_log':
                header("Content-Type: text/plain; charset=utf-8");
                header("Content-Disposition: attachment; filename=access.log");
            
                $stmt = $db->query("SELECT * FROM access_log ORDER BY id ASC");
                while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                    echo "[{$row['access_time']}] [{$row['client_ip']}] "
                        . ($row['access_denied'] ? "{$row['deny_message']} " : '')
                        . "[{$row['method']}] {$row['url']} | UA: {$row['user_agent']}\n";
                }
                exit;

            case 'filter_access_log_by_ip':
                $ip = isset($_GET['ip']) ? $_GET['ip'] : '';
                
                if (empty($ip)) {
                    $dbResponse = ['success' => false, 'message' => 'IP地址不能为空'];
                    break;
                }

                $where = "";

                if (!empty($_GET['source_only'])) {
                    $where = "AND (url LIKE '%/tv.%' OR url LIKE '%type=m3u%' OR url LIKE '%type=txt%')";
                }
                
                $stmt = $db->prepare("SELECT * FROM access_log WHERE client_ip = ? $where ORDER BY id ASC");
                $stmt->execute([$ip]);
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
                
                $logs = [];
                foreach ($rows as $row) {
                    $logs[] = [
                        'id' => (int)$row['id'],
                        'text' => "[{$row['access_time']}] [{$row['client_ip']}] "
                            . ($row['access_denied'] ? "{$row['deny_message']} " : '')
                            . "[{$row['method']}] {$row['url']} | UA: {$row['user_agent']}"
                    ];
                }

                // 从 ip_location 表获取该 IP 的归属地
                $locStmt = $db->prepare("SELECT location FROM ip_location WHERE ip = ?");
                $locStmt->execute([$ip]);
                $locRow = $locStmt->fetch(PDO::FETCH_ASSOC);
                
                $dbResponse = [
                    'success' => true,
                    'ip' => $ip,
                    'location' => $locRow ? $locRow['location'] : null,
                    'logs' => $logs,
                    'count' => count($logs)
                ];
                break;

            case 'get_access_stats':
                $where = "";

                if (!empty($_GET['source_only'])) {
                    $where = "WHERE (url LIKE '%/tv.%' OR url LIKE '%type=m3u%' OR url LIKE '%type=txt%')";
                }

                $stmt = $db->query("
                    SELECT client_ip, DATE(access_time) AS date,
                            COUNT(*) AS total, SUM(access_denied) AS deny
                    FROM access_log
                    $where
                    GROUP BY client_ip, date
                ");
                $rows = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
            
                $ipData = [];
                $dates = [];
            
                foreach ($rows as $r) {
                    $ip = $r['client_ip'];
                    $date = $r['date'];
                    $dates[$date] = true;
            
                    if (!isset($ipData[$ip])) {
                        $ipData[$ip] = ['ip' => $ip, 'counts' => [], 'total' => 0, 'deny' => 0];
                    }
            
                    $ipData[$ip]['counts'][$date] = (int)$r['total'];
                    $ipData[$ip]['total'] += (int)$r['total'];
                    $ipData[$ip]['deny'] += (int)$r['deny'];
                }
            
                $dates = array_keys($dates);
                sort($dates);
            
                foreach ($ipData as &$row) {
                    $counts = [];
                    foreach ($dates as $d) {
                        $counts[] = isset($row['counts'][$d]) ? $row['counts'][$d] : 0;
                    }
                    $row['counts'] = $counts;
                }
                unset($row);

                // 从 ip_location 表获取已知归属地
                $ips = array_keys($ipData);
                if (!empty($ips)) {
                    $placeholders = implode(',', array_fill(0, count($ips), '?'));
                    $stmt = $db->prepare("SELECT ip, location FROM ip_location WHERE ip IN ($placeholders)");
                    $stmt->execute($ips);
                    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $lr) {
                        if (isset($ipData[$lr['ip']])) {
                            $ipData[$lr['ip']]['location'] = $lr['location'];
                        }
                    }
                }
                
                $dbResponse = ['success' => true, 'ipData' => array_values($ipData), 'dates' => $dates];
                break;
                
            case 'clear_access_log':
                $res1 = $db->exec("DELETE FROM access_log") !== false;
                $res2 = $db->exec("DELETE FROM ip_location") !== false;
                $dbResponse = ['success' => ($res1 && $res2)];
                break;

            case 'get_ip_list':
                // 仅允许读取 IP 黑白名单文件，避免读取 data 目录下的其他文件（如 config.json）
                $filename = basename((string)($_GET['file'] ?? 'ipBlackList.txt'));
                if (!in_array($filename, ['ipBlackList.txt', 'ipWhiteList.txt'], true)) {
                    $dbResponse = ['success' => true, 'list' => []];
                    break;
                }
                $file_path = __DIR__ . "/data/{$filename}";
            
                if (file_exists($file_path)) {
                    $content = file($file_path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
                    $dbResponse = ['success' => true, 'list' => $content];
                } else {
                    $dbResponse = ['success' => true, 'list' => []];
                }
                break;

            case 'get_ip_location':
                $ip = isset($_GET['ip']) ? $_GET['ip'] : '';
                if (empty($ip)) {
                    $dbResponse = ['success' => false, 'message' => 'IP地址不能为空'];
                    break;
                }
                $stmt = $db->prepare("SELECT location FROM ip_location WHERE ip = ?");
                $stmt->execute([$ip]);
                $row = $stmt->fetch(PDO::FETCH_ASSOC);
                $dbResponse = ['success' => true, 'location' => $row ? $row['location'] : null];
                break;

            case 'test_redis':
                $redisConfig = $Config['redis'] ?? [];
                try {
                    $redis = new Redis();
                    $redis->connect($redisConfig['host'] ?: '127.0.0.1', $redisConfig['port'] ? (int)$redisConfig['port'] : 6379);
                    if (!empty($redisConfig['password'])) {
                        $redis->auth($redisConfig['password']);
                    }
                    if ($redis->ping()) {
                        $Config['cached_type'] = 'redis';
                        file_put_contents($configPath, json_encode($Config, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), LOCK_EX);
                        $dbResponse = ['success' => true];
                    } else {
                        $dbResponse = ['success' => false];
                    }
                } catch (Exception $e) {
                    $dbResponse = ['success' => false];
                }
                break;

            case 'test_proxy':
                $testProxyUrl = isset($_GET['url']) ? trim($_GET['url']) : '';
                $Config['proxy'] = 1;
                $Config['proxy_url'] = $testProxyUrl;
                $testTargetUrl = 'https://www.baidu.com';
                $result = httpRequest($testTargetUrl, '', 5, 5, 1);
                if ($result['success']) {
                    $dbResponse = ['success' => true, 'message' => '连接成功！'];
                } else {
                    $dbResponse = ['success' => false, 'message' => '代理不可用或无法连接: ' . $result['error']];
                }
                break;

            default:
                $dbResponse = null;
                break;
        }

        if ($dbResponse !== null) {
            header('Content-Type: application/json; charset=utf-8');
            $json = json_encode($dbResponse);
            if ($json === false) { // 如果失败，尝试修复编码再输出
                $dbResponse = mb_convert_encoding($dbResponse, 'UTF-8', 'UTF-8');
                $json = json_encode($dbResponse);
            }
            echo $json;
            exit;
        }
    }

    // 处理 POST 请求
    if ($requestMethod === 'POST') {
        // 定义操作类型和对应的条件
        $actions = [
            'update_config' => isset($_POST['update_config']),
            'set_gen_list' => isset($_GET['set_gen_list']),
            'import_config' => isset($_POST['importExport']) && !empty($_FILES['importFile']['tmp_name']),
            'export_config' => isset($_POST['importExport']) && empty($_FILES['importFile']['tmp_name']),
            'upload_icon' => isset($_FILES['iconFile']),
            'update_icon_list' => isset($_POST['update_icon_list']),
            'upload_source_file' => isset($_FILES['liveSourceFile']),
            'save_content_to_file' => isset($_POST['save_content_to_file']),
            'save_source_info' => isset($_POST['save_source_info']),
            'update_config_field' => isset($_POST['update_config_field']),
            'create_source_config' => isset($_POST['create_source_config']),
            'save_ip_location' => isset($_POST['save_ip_location']),
        ];

        // 确定操作类型
        $action = '';
        foreach ($actions as $key => $condition) {
            if ($condition) { $action = $key; break; }
        }

        switch ($action) {
            case 'update_config':
                // 更新配置
                ['db_type_set' => $db_type_set] = updateConfigFields();
                echo json_encode([
                    'db_type_set' => $db_type_set,
                    'interval_time' => $Config['interval_time'],
                    'start_time' => $Config['start_time'],
                    'end_time' => $Config['end_time']
                ]);
                exit;

            case 'set_gen_list':
                // 设置生成列表
                $data = json_decode(file_get_contents("php://input"), true)['data'] ?? '';
                try {
                    $db->beginTransaction();
                    $db->exec("DELETE FROM gen_list");
                    $lines = array_filter(array_map('trim', explode("\n", $data)));
                    $stmt = $db->prepare("INSERT INTO gen_list (channel) VALUES (:channel)");
                    foreach ($lines as $line) {
                        $stmt->bindValue(':channel', $line, PDO::PARAM_STR);
                        $stmt->execute();
                    }
                    $db->commit();
                    echo 'success';
                } catch (PDOException $e) {
                    $db->rollBack();
                    echo "数据库操作失败: " . $e->getMessage();
                }
                exit;

            case 'import_config':
                // 导入配置
                $zip = new ZipArchive();
                $importFile = $_FILES['importFile']['tmp_name'];
                $successFlag = false;
                $message = "";
                if ($zip->open($importFile) === TRUE) {
                    // 防止 Zip Slip：只允许解压到 data/ 目录内的相对路径，拒绝 ../、绝对路径和控制字符
                    $safeEntries = true;
                    for ($i = 0; $i < $zip->numFiles; $i++) {
                        $entry = (string)$zip->getNameIndex($i);
                        $normalized = str_replace('\\', '/', $entry);
                        if ($normalized === '' || $normalized[0] === '/'
                            || strpos($normalized, 'data/') !== 0
                            || preg_match('#(^|/)\.\.(/|$)#', $normalized)
                            || strpos($entry, "\0") !== false) {
                            $safeEntries = false;
                            break;
                        }
                    }
                    if (!$safeEntries) {
                        $message = "导入失败！压缩包包含非法路径。";
                    } elseif ($zip->extractTo(__DIR__)) {
                        $successFlag = true;
                        $message = "导入成功！<br>3秒后自动刷新页面……";
                    } else {
                        $message = "导入失败！解压过程中发生问题。";
                    }
                    $zip->close();
                } else {
                    $message = "导入失败！无法打开压缩文件。";
                }
                echo json_encode(['success' => $successFlag, 'message' => $message]);
                exit;

            case 'export_config':
                $zip = new ZipArchive();
                $zipFileName = 't.gz';
                // 导出文件写到系统临时目录，避免在 Web 根目录生成可被未授权下载的压缩包
                $tmpZip = tempnam(sys_get_temp_dir(), 'epgzip_');
                if ($tmpZip !== false && $zip->open($tmpZip, ZipArchive::CREATE | ZipArchive::OVERWRITE) === TRUE) {
                    $dataDir = __DIR__ . '/data';
                    $files = new RecursiveIteratorIterator(
                        new RecursiveDirectoryIterator($dataDir),
                        RecursiveIteratorIterator::LEAVES_ONLY
                    );
                    foreach ($files as $file) {
                        if (!$file->isDir()) {
                            $filePath = $file->getRealPath();
                            $relativePath = 'data/' . substr($filePath, strlen($dataDir) + 1);
                            $zip->addFile($filePath, $relativePath);
                        }
                    }
                    $zip->close();
                    header('Content-Type: application/zip');
                    header('Content-Disposition: attachment; filename=' . $zipFileName);
                    header('Content-Length: ' . filesize($tmpZip));
                    readfile($tmpZip);
                    @unlink($tmpZip);
                } elseif ($tmpZip !== false) {
                    @unlink($tmpZip);
                }
                exit;

            case 'upload_icon':
                // 上传图标：强制 basename 去除目录、限制 .png 扩展名并校验真实 MIME 类型
                $file = $_FILES['iconFile'];
                $fileName = basename(str_replace('\\', '/', (string)$file['name']));
                $uploadFile = $iconDir . $fileName;
                $validName = $fileName !== '' && $fileName[0] !== '.'
                    && preg_match('/^[\w\-. \x{4e00}-\x{9fa5}]+\.png$/iu', $fileName) === 1;
                $validMime = false;
                if ($validName && is_uploaded_file($file['tmp_name'])) {
                    if (class_exists('finfo')) {
                        $validMime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']) === 'image/png';
                    } else {
                        $info = @getimagesize($file['tmp_name']);
                        $validMime = is_array($info) && ($info['mime'] ?? '') === 'image/png';
                    }
                }
                if ($validName && $validMime && move_uploaded_file($file['tmp_name'], $uploadFile)) {
                    $iconUrl = '/data/icon/' . basename($fileName);
                    echo json_encode(['success' => true, 'iconUrl' => $iconUrl]);
                } else {
                    echo json_encode(['success' => false, 'message' => '文件上传失败']);
                }
                exit;

            case 'update_icon_list':
                // 更新图标
                $iconList = [];
                $updatedIcons = json_decode($_POST['updatedIcons'], true);
                
                // 遍历更新数据
                foreach ($updatedIcons as $channelData) {
                    $channelName = strtoupper(trim($channelData['channel']));
                    if ($channelName === '【默认台标】') {
                        // 保存默认台标到 config.json
                        $Config['default_icon'] = $channelData['icon'] ?? '';
                        file_put_contents($configPath, json_encode($Config, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), LOCK_EX);
                    } else {
                        // 处理普通台标数据
                        $iconList[$channelName] = $channelData['icon'];
                    }
                }

                // 过滤掉图标值为空和频道名为空的条目
                $iconList = array_filter($iconList, function($icon, $channel) {
                    return !empty($icon) && !empty($channel);
                }, ARRAY_FILTER_USE_BOTH);

                if (file_put_contents($iconListPath, json_encode($iconList, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) === false) {
                    echo json_encode(['success' => false, 'message' => '更新 iconList.json 时发生错误']);
                } else {
                    echo json_encode(['success' => true]);
                }

                // 清理缓存数据
                cacheFlush();
                exit;

            case 'upload_source_file':
                // 上传直播源文件：强制 basename 去除目录，只允许安全的单层文件名，防止路径穿越写文件
                $file = $_FILES['liveSourceFile'];
                $fileName = basename(str_replace('\\', '/', (string)$file['name']));
                if ($fileName === '' || $fileName[0] === '.' || preg_match('/^[\w\-. \x{4e00}-\x{9fa5}]+$/u', $fileName) !== 1) {
                    echo json_encode(['success' => false, 'message' => '文件上传失败']);
                    exit;
                }
                $uploadFile = $liveFileDir . $fileName;
            
                if (is_uploaded_file($file['tmp_name']) && move_uploaded_file($file['tmp_name'], $uploadFile)) {
                    $liveSourceUrl = '/data/live/file/' . basename($file['name']);
                    $sourceFilePath = $liveDir . 'source.json';
            
                    $data = [];
                    if (file_exists($sourceFilePath)) {
                        $data = json_decode(file_get_contents($sourceFilePath), true) ?: [];
                    }
                    
                    $liveSourceConfig = $Config['live_source_config'] ?? 'default';
                    if (!isset($data[$liveSourceConfig])) $data[$liveSourceConfig] = [];
                    if (!in_array($liveSourceUrl, $data[$liveSourceConfig])) {
                        $data[$liveSourceConfig][] = $liveSourceUrl;
                    }
            
                    $ok = file_put_contents($sourceFilePath, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
                    echo json_encode(['success' => $ok !== false]);
                } else {
                    echo json_encode(['success' => false, 'message' => '文件上传失败']);
                }
                exit;

            case 'save_content_to_file':
                // 保存内容到文件：只允许写入固定白名单文件，防止任意路径写入（路径穿越 / 写 PHP 脚本）
                $relativePath = is_string($_POST['file_path'] ?? null) ? $_POST['file_path'] : '';
                $allowedSavePaths = [
                    '/data/ipWhiteList.txt',
                    '/data/ipBlackList.txt',
                    '/data/live/source.json',
                    '/data/live/template.json',
                ];
                if (!in_array($relativePath, $allowedSavePaths, true)) {
                    http_response_code(400);
                    echo json_encode(['success' => false, 'msg' => '非法文件路径']);
                    exit;
                }
                $filePath = __DIR__ . $relativePath;
                $content = is_string($_POST['content'] ?? null) ? $_POST['content'] : '';
            
                if (substr($filePath, -5) === '.json') {
                    $newData = json_decode($content, true);
                    if (!is_array($newData)) {
                        http_response_code(400);
                        echo json_encode(['success' => false, 'msg' => 'JSON格式错误']);
                        exit;
                    }
                    $oldData = file_exists($filePath) ? json_decode(file_get_contents($filePath), true) : [];
                    $oldData = is_array($oldData) ? $oldData : [];
                    $merged = array_replace($oldData, $newData);
                    $ok = file_put_contents($filePath, json_encode($merged, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), LOCK_EX);
                } else {
                    $ok = file_put_contents($filePath, str_replace('，', ',', $content), LOCK_EX);
                }
            
                echo json_encode(['success' => $ok !== false]);
                exit;
                
            case 'save_source_info':
                // 更新配置文件
                $Config['live_source_config'] = $_POST['live_source_config'];
                $Config['live_tvg_logo_enable'] = (int)$_POST['live_tvg_logo_enable'];
                $Config['live_tvg_id_enable'] = (int)$_POST['live_tvg_id_enable'];
                $Config['live_tvg_name_enable'] = (int)$_POST['live_tvg_name_enable'];
            
                if (file_put_contents($configPath, json_encode($Config, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), LOCK_EX) === false) {
                    http_response_code(500);
                    echo json_encode(['success' => false, 'message' => '保存配置文件失败']);
                    exit;
                }
            
                // 保存直播源信息
                $content = json_decode(is_string($_POST['content'] ?? null) ? $_POST['content'] : '', true);
                $content = is_array($content) ? $content : [];
                
                // 批量更新模式：仅更新传入的记录
                $liveSourceConfig = (string)$_POST['live_source_config'];
                
                try {
                    // 字段列表与 SQL 在循环外只构建一次，预编译语句复用（原实现每条记录 prepare 4 次）
                    $tagGenMode = ($Config['tag_gen_mode'] ?? 0);
                    $baseFields = ['groupPrefix','groupTitle','channelName','chsChannelName','iconUrl',
                                   'tvgId','tvgName','disable','modified','source'];
                    $fields = $tagGenMode != 1 ? array_merge($baseFields, ['streamUrl']) : $baseFields;

                    $updateSql = "UPDATE channels SET " . implode(', ', array_map(function($f){ return $f . ' = ?'; }, $fields))
                               . " WHERE tag = ? AND config = ?";
                    $insertFields = array_merge($fields, ['tag','config']);
                    $insertSql = "INSERT INTO channels (" . implode(',', $insertFields) . ") VALUES ("
                              . rtrim(str_repeat('?,', count($insertFields)), ',') . ")";

                    $historyConfig = $liveSourceConfig . '__HISTORY__';
                    $updateStmt = $db->prepare($updateSql);
                    $deleteHistoryStmt = $db->prepare("DELETE FROM channels WHERE tag = ? AND config = ?");
                    $insertStmt = $db->prepare($insertSql);

                    $db->beginTransaction();
                    
                    foreach ($content as $item) {
                        $tag = $item['tag'] ?? null;
                        if (!$tag) continue;

                        // 自动生成参数（与字段顺序保持一致）
                        $baseParams = [];
                        foreach ($fields as $f) {
                            if ($f === 'streamUrl') {
                                $baseParams[] = $item['streamUrl'] ?? '';
                            } elseif ($f === 'disable' || $f === 'modified') {
                                $baseParams[] = $item[$f] ?? 0;
                            } else {
                                $baseParams[] = $item[$f] ?? '';
                            }
                        }

                        // 主配置 UPDATE
                        $updateStmt->execute(array_merge($baseParams, [$tag, $liveSourceConfig]));

                        // HISTORY 配置 UPDATE / INSERT
                        $deleteHistoryStmt->execute([$tag, $historyConfig]);
                        $insertStmt->execute(array_merge($baseParams, [$tag, $historyConfig]));
                    }

                    $db->commit();

                    // 重新生成 M3U 和 TXT 文件（需要读取所有数据）
                    $stmt = $db->prepare("SELECT * FROM channels WHERE config = ?");
                    $stmt->execute([$liveSourceConfig]);
                    $allChannels = $stmt->fetchAll(PDO::FETCH_ASSOC);
                    generateLiveFiles($allChannels, 'tv', $saveOnly = true);
                    
                    echo json_encode(['success' => true]);
                } catch (Exception $e) {
                    $db->rollBack();
                    http_response_code(500);
                    echo json_encode(['success' => false, 'message' => '保存失败: ' . $e->getMessage()]);
                }
                exit;

            case 'update_config_field':
                // 更新单个字段：只允许更新配置中已有的键（且禁止修改管理密码），避免任意键写入或越权改密
                $allowedKeys = array_diff(array_keys($Config), ['manage_password']);
                foreach ($_POST as $key => $value) {
                    if ($key === 'update_config_field' || !in_array($key, $allowedKeys, true)) continue;

                    if ($key === 'redis' && is_array($value)) {
                        // 表单以 redis[host] / redis[port] / redis[password] 形式提交
                        $redis = is_array($Config['redis'] ?? null) ? $Config['redis'] : [];
                        foreach (['host', 'port', 'password'] as $subKey) {
                            if (isset($value[$subKey]) && is_scalar($value[$subKey])) {
                                $redis[$subKey] = (string)$value[$subKey];
                            }
                        }
                        $Config['redis'] = $redis;
                    } elseif (is_scalar($value)) {
                        $Config[$key] = is_numeric($value) ? intval($value) : $value;
                    }
                }
                if (file_put_contents($configPath, json_encode($Config, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), LOCK_EX) !== false) {
                    // 返回配置时脱敏管理密码
                    $respConfig = $Config;
                    unset($respConfig['manage_password']);
                    echo json_encode(['success' => $respConfig]);
                } else {
                    http_response_code(500);
                    echo '保存失败';
                }
                exit;

            case 'create_source_config':
                // 新直播源配置
                $new = $_POST['new_source_config'];
                $old = $_POST['old_source_config'] ?? '';
                $isNew = !empty($_POST['is_new']);
                $paths = [
                    'source' => $liveDir . 'source.json',
                    'template' => $liveDir . 'template.json'
                ];
                foreach ($paths as $key => $path) {
                    $data = is_file($path) ? json_decode(file_get_contents($path), true) : [];
                    $data[$new] = $isNew ? [] : ($data[$old] ?? []);
                    file_put_contents($path, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
                }
                if (!$isNew) {
                    $stmt = $db->prepare("SELECT * FROM channels WHERE config = ?");
                    $stmt->execute([$old]);
                    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            
                    if ($rows) {
                        $db->beginTransaction();
                        // 显式列出全部 13 列（原实现漏了 groupPrefix，导致列数不匹配、复制配置失败）
                        $insert = $db->prepare("INSERT INTO channels (
                            groupPrefix, groupTitle, channelName, chsChannelName, streamUrl,
                            iconUrl, tvgId, tvgName, disable, modified,
                            source, tag, config
                        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                        $columns = ['groupPrefix', 'groupTitle', 'channelName', 'chsChannelName', 'streamUrl',
                            'iconUrl', 'tvgId', 'tvgName', 'disable', 'modified', 'source', 'tag', 'config'];
                        foreach ($rows as $r) {
                            $r['config'] = $new;
                            $values = [];
                            foreach ($columns as $column) {
                                $values[] = $r[$column] ?? '';
                            }
                            $insert->execute($values);
                        }
                        $db->commit();
                    }

                    $oldId = md5($old);
                    $newId = md5($new);
                    foreach (['m3u', 'txt'] as $ext) {
                        $src = "{$liveFileDir}{$oldId}.{$ext}";
                        $dst = "{$liveFileDir}{$newId}.{$ext}";
                        if (is_file($src)) {
                            copy($src, $dst);
                        }
                    }
                }
                $Config['live_source_config'] = $new;
                file_put_contents($configPath, json_encode($Config, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), LOCK_EX);
                exit;

            case 'save_ip_location':
                $ip = $_POST['ip'] ?? '';
                $location = $_POST['location'] ?? '';
                if (empty($ip) || empty($location)) {
                    echo json_encode(['success' => false]);
                    exit;
                }
                if ($is_sqlite) {
                    $stmt = $db->prepare("INSERT OR REPLACE INTO ip_location (ip, location, updated_at) VALUES (?, ?, CURRENT_TIMESTAMP)");
                } else {
                    $stmt = $db->prepare("INSERT INTO ip_location (ip, location, updated_at) VALUES (?, ?, NOW()) AS new ON DUPLICATE KEY UPDATE location = new.location, updated_at = new.updated_at");
                }
                $stmt->execute([$ip, $location]);
                echo json_encode(['success' => true]);
                exit;
        }
    }
} catch (Throwable $e) {
    // 统一异常兜底：记录日志并返回通用错误，避免把异常细节/堆栈输出给客户端
    error_log('manage.php error: ' . $e->getMessage());
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: application/json; charset=utf-8');
    }
    echo json_encode(['success' => false, 'message' => '服务器内部错误']);
    exit;
}

// 生成配置管理表单
include 'assets/html/manage.html';
?>