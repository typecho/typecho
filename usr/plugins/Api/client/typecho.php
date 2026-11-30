#!/usr/bin/env php
<?php
/**
 * Typecho 内容管理 CLI 客户端 —— 官方 Api 插件（usr/plugins/Api）的配套工具。
 *
 * 单文件、零依赖（PHP 7.4+ 与 ext-curl/ext-json），可直接运行，也可用
 * 同目录的 build-phar.php 打包为 typecho.phar。
 *
 * 用法：
 *   typecho.php --site=URL --token=KEY <命令> [参数] [--format=json|table]
 *
 * 常用命令：
 *   status                          站点状态
 *   post:list [--status=] [--search=] [--page=] [--pageSize=]
 *   post:get <cid>                  查看文章（含正文）
 *   post:create --title=... [--text=|--file=] [--slug=] [--tags=a,b]
 *                   [--categories=a,b] [--status=save|publish] [--markdown=1]
 *   post:update <cid> [同上字段]    更新 / 发布（--status=publish）
 *   post:delete <cid>
 *   page:list | page:get <cid>
 *   page:create --title=... [--text=|--file=] [--slug=] [--status=save|publish]
 *   page:update <cid> [同上字段] | page:delete <cid>
 *   comment:list [--status=] [--page=]
 *   comment:update <coid> --status=approved|spam|waiting
 *   comment:edit <coid> [--author=] [--mail=] [--url=] [--text=|--file=]
 *   comment:reply <coid> --text=... | comment:delete <coid>
 *   category:list | tag:list
 *   category:create --name=... [--slug=] [--description=] [--parent=]
 *   category:update <mid> [同上字段] | category:delete <mid>
 *   tag:create --name=... | tag:update <mid> --name=... | tag:delete <mid>
 *   media:upload <文件路径>
 *   verify                                  API 体检：逐项检测读写是否正常
 *   login                           交互式保存站点与令牌
 *
 * 全局选项：
 *   --site=URL --token=KEY          直接指定（优先于配置文件）
 *   --config=PATH                   配置文件（默认 ~/.typecho/config.json）
 *   --format=json|table             输出格式（默认 json）
 *   --help | --version
 *
 * 退出码：0 成功；1 API 错误（错误体同时打印到 stdout，消息到 stderr）；2 用法/环境错误。
 */

if (PHP_SAPI !== 'cli') {
    exit("typecho CLI 只能在命令行运行\n");
}

foreach (array('curl', 'json') as $ext) {
    if (!extension_loaded($ext)) {
        fwrite(STDERR, "缺少扩展 ext-{$ext}\n");
        exit(2);
    }
}

const CLIENT_VERSION = '1.0.0';

const GLOBAL_FLAGS = array('site', 'token', 'config', 'format', 'help', 'version');

// ---------------------------------------------------------------- 参数解析

$site = null;
$token = null;
$configPath = null;
$format = 'json';
$help = false;
$version = false;
$positional = array();
$flags = array();

for ($i = 1; $i < $argc; $i++) {
    $arg = $argv[$i];

    if (0 !== strpos($arg, '--')) {
        $positional[] = $arg;
        continue;
    }

    $eq = strpos($arg, '=');
    $name = false === $eq ? substr($arg, 2) : substr($arg, 2, $eq - 2);
    $value = false === $eq ? null : substr($arg, $eq + 1);

    if (in_array($name, GLOBAL_FLAGS, true)) {
        switch ($name) {
            case 'site':   $site = $value; break;
            case 'token':  $token = $value; break;
            case 'config': $configPath = $value; break;
            case 'format': $format = ($value === 'table' || $value === 'json') ? $value : 'json'; break;
            case 'help':   $help = true; break;
            case 'version': $version = true; break;
        }
    } elseif (null === $value) {
        fwrite(STDERR, "选项 --{$name} 需要 =值\n");
        exit(2);
    } else {
        $flags[$name] = $value;
    }
}

function usage(): string
{
    return <<<HELP
Typecho 内容管理 CLI v1.0.0（Api 插件配套客户端）

用法:
  typecho --site=URL --token=KEY <命令> [参数] [--format=json|table]

内容命令:
  status                                  站点状态
  post:list [--status=] [--search=] [--page=] [--pageSize=]
  post:get <cid>
  post:create --title=... [--text=|--file=...] [--slug=] [--tags=a,b]
              [--categories=a,b] [--status=save|publish|private] [--markdown=1]
  post:update <cid> [字段同 create]
  post:delete <cid>
  page:list
  page:get <cid>
  page:create --title=... [--text=|--file=...] [--slug=] [--status=save|publish]
  page:update <cid> [字段同 create]
  page:delete <cid>
  comment:list [--status=waiting|approved|spam|all] [--page=]
  comment:update <coid> --status=approved|spam|waiting
  comment:edit <coid> [--author=] [--mail=] [--url=] [--text=|--file=...]
  comment:reply <coid> --text=...
  comment:delete <coid>
  category:list
  category:create --name=... [--slug=] [--description=] [--parent=]
  category:update <mid> [字段同 create]
  category:delete <mid>
  tag:list
  tag:create --name=...
  tag:update <mid> --name=... [--slug=]
  tag:delete <mid>
  media:upload <文件路径>

账号:
  verify                                  API 体检：逐项检测读写是否正常
  login                                   交互式保存站点与令牌

全局选项:
  --site=URL --token=KEY                  直接指定连接信息
  --config=PATH                           配置文件（默认 ~/.typecho/config.json）
  --format=json|table                     输出格式（默认 json，机器可读）
  --help | --version

退出码: 0 成功; 1 API 错误; 2 用法/环境错误
HELP;
}

if ($help) {
    echo usage(), "\n";
    exit(0);
}

if ($version) {
    echo 'typecho CLI ', CLIENT_VERSION, " (Api 插件配套客户端)\n";
    exit(0);
}

// ---------------------------------------------------------------- 配置

function configPath(?string $override): string
{
    if (null !== $override && '' !== $override) {
        return $override;
    }

    $home = getenv('HOME');

    if (false === $home || '' === $home) {
        $home = sys_get_temp_dir();
    }

    return $home . '/.typecho/config.json';
}

function loadConfig(?string $override): array
{
    $path = configPath($override);

    if (!is_file($path)) {
        return array();
    }

    $config = json_decode((string) file_get_contents($path), true);

    return is_array($config) ? $config : array();
}

function saveConfig(?string $override, array $config): string
{
    $path = configPath($override);
    $dir = dirname($path);

    if (!is_dir($dir) && !mkdir($dir, 0700, true)) {
        fwrite(STDERR, "无法创建配置目录 {$dir}\n");
        exit(2);
    }

    file_put_contents($path, json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    chmod($path, 0600);

    return $path;
}

// ---------------------------------------------------------------- HTTP

/**
 * 剥离 JSON 之前的前缀噪音（PHP 8.5 的弃用告警可能混入响应体开头）
 */
function cleanBody(string $body): string
{
    $body = ltrim($body);

    if ('' !== $body && ('{' === $body[0] || '[' === $body[0])) {
        return $body;
    }

    $brace = strpos($body, '{');
    $bracket = strpos($body, '[');
    $pos = false === $brace ? $bracket : (false === $bracket ? $brace : min($brace, $bracket));

    return false !== $pos ? substr($body, $pos) : $body;
}

/**
 * 调用 Api 插件端点
 *
 * @return array{0: int, 1: string, 2: array} [HTTP 状态码, 清洗后的响应体, 响应头(小写键)]
 */
function apiCall(string $site, string $token, string $method, string $query,
    ?string $jsonBody = null, ?string $file = null): array
{
    $ch = curl_init();

    curl_setopt_array($ch, array(
        CURLOPT_URL => rtrim($site, '/') . '/action/api' . $query,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => array(
            'Authorization: Bearer ' . $token,
            'Accept: application/json',
        ),
        CURLOPT_HEADERFUNCTION => function ($ch, $header) use (&$headers) {
            $parts = explode(':', $header, 2);

            if (count($parts) === 2) {
                $headers[strtolower(trim($parts[0]))] = trim($parts[1]);
            }

            return strlen($header);
        },
    ));

    if (null !== $file) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, array('file' => new CURLFile($file)));
    } elseif (null !== $jsonBody) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $jsonBody);
        curl_setopt($ch, CURLOPT_HTTPHEADER, array(
            'Authorization: Bearer ' . $token,
            'Accept: application/json',
            'Content-Type: application/json',
        ));
    }

    $body = curl_exec($ch);

    if (false === $body) {
        fwrite(STDERR, '连接失败: ' . curl_error($ch) . "\n");
        curl_close($ch);
        exit(2);
    }

    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);

    // curl_close() is deprecated on PHP 8.5 and pointless since 8.0; only 7.x needs it
    if (PHP_VERSION_ID < 80000) {
        curl_close($ch);
    }

    return array($status, cleanBody((string) $body), $headers);
}

/** 请求并输出；HTTP >= 400 时打印错误并以 1 退出 */
function run(string $site, string $token, string $method, string $query,
    ?array $body = null, ?string $file = null)
{
    list($status, $raw, $headers) = apiCall($site, $token, $method, $query,
        null === $body ? null : json_encode($body), $file);

    if ($status >= 400) {
        $decoded = json_decode($raw, true);
        $message = is_array($decoded) && isset($decoded['message'])
            ? $decoded['message'] : trim($raw);

        fwrite(STDERR, "API 错误 [{$status}] {$message}");

        if (isset($headers['retry-after']) && false === strpos($message, '重试')) {
            fwrite(STDERR, '（' . $headers['retry-after'] . ' 秒后可重试）');
        }

        fwrite(STDERR, "\n");
        exit(1);
    }

    return array($status, $raw, json_decode($raw, true));
}

/** 按输出格式打印响应：json 原样透传（机器可读），table 渲染人读表格 */
function emit(array $result, string $format)
{
    list($raw, $decoded) = array($result[1], $result[2]);

    if ('table' === $format) {
        render(is_array($decoded) ? $decoded : array(), $format);
        return;
    }

    echo $raw, "\n";
}

// ---------------------------------------------------------------- 输出格式化

function render(array $data, string $format)
{
    if ('json' === $format) {
        return; // run() 已原样输出服务端 JSON
    }

    // 列表端点的响应是 {list: [...], page, total} 包装
    if (isset($data['list']) && is_array($data['list'])) {
        renderTable($data['list']);

        if (isset($data['total'])) {
            echo "\n", '共 ', $data['total'], ' 条';
            echo isset($data['page']) ? ' · 第 ' . $data['page'] . ' 页' : '', "\n";
        }

        return;
    }

    if (isset($data[0]) && is_array($data[0])) {
        renderTable($data);
        return;
    }

    foreach ($data as $key => $value) {
        if (is_scalar($value)) {
            echo str_pad((string) $key, 24), ' ', truncate((string) $value, 80), "\n";
        }
    }
}

function renderTable(array $data)
{
    if (isset($data['list']) && is_array($data['list'])) {
        renderTable($data['list']);
        echo "\n", '共 ', $data['total'], ' 条 · 第 ', $data['page'],
            ' 页 / 每页 ', $data['pageSize'], "\n";
        return;
    }

    if (empty($data)) {
        echo "(空)\n";
        return;
    }

    $headers = array_keys($data[0]);
    $widths = array();

    foreach ($headers as $header) {
        $widths[$header] = mb_strlen($header);
    }

    foreach ($data as $row) {
        foreach ($headers as $header) {
            $widths[$header] = max($widths[$header],
                mb_strlen(truncate((string) ($row[$header] ?? ''), 40)));
        }
    }

    echo implode('  ', array_map(function ($h) use ($widths) {
        return str_pad($h, $widths[$h]);
    }, $headers)), "\n";

    foreach ($data as $row) {
        echo implode('  ', array_map(function ($h) use ($widths, $row) {
            return str_pad(truncate((string) ($row[$h] ?? ''), 40), $widths[$h]);
        }, $headers)), "\n";
    }
}

function truncate(string $text, int $max): string
{
    $text = preg_replace('/\s+/', ' ', $text);

    return mb_strlen($text) > $max ? mb_substr($text, 0, $max - 1) . '…' : $text;
}

// ---------------------------------------------------------------- API 体检

/**
 * 对站点执行逐项读写体检，结果以 ✓/✗ 打印；任一失败返回非零退出码。
 * 写入检查使用独立草稿并在成功时自清理；中途失败可能残留草稿。
 */
function verifySite(string $site, string $token): int
{
    $lines = array();
    $failed = 0;

    $check = function (string $name, callable $fn) use (&$lines, &$failed) {
        try {
            $fn();
            $lines[] = '✓ ' . $name;
        } catch (\Throwable $e) {
            $failed++;
            $lines[] = '✗ ' . $name . '：' . $e->getMessage();
        }
    };

    $expect = function (int $status, string $raw, array $ok = array(200)) {
        $data = json_decode(cleanBody($raw), true);

        if (!in_array($status, $ok, true) || !is_array($data)) {
            $message = is_array($data) && isset($data['message']) ? $data['message'] : '';
            throw new RuntimeException('HTTP ' . $status . ($message !== '' ? '：' . $message : ''));
        }

        return $data;
    };

    $version = '';

    $check('站点状态接口', function () use (&$version, $site, $token, $expect) {
        list($status, $raw) = apiCall($site, $token, 'GET', '?do=status');
        $data = $expect($status, $raw);

        if (empty($data['typecho'])) {
            throw new RuntimeException('响应缺少版本信息');
        }

        $version = $data['typecho'];
    });

    $check('文章列表接口', function () use ($site, $token, $expect) {
        list($status, $raw) = apiCall($site, $token, 'GET', '?do=posts');
        $expect($status, $raw);
    });

    $check('文章写入闭环（创建 → 更新 → 删除）', function () use ($site, $token, $expect) {
        $slug = 'verify-' . substr(bin2hex(random_bytes(5)), 0, 10);

        list($status, $raw) = apiCall($site, $token, 'POST', '?do=post', json_encode(array(
            'title' => '[verify] 体检草稿', 'slug' => $slug, 'status' => 'save',
        )));
        $created = $expect($status, $raw);
        $cid = (int) ($created['cid'] ?? 0);

        if ($cid <= 0) {
            throw new RuntimeException('创建失败（未返回 cid）');
        }

        list($status, $raw) = apiCall($site, $token, 'GET', '?do=post&cid=' . $cid);
        $draft = $expect($status, $raw);

        if ('post_draft' !== $draft['type']) {
            throw new RuntimeException('草稿类型异常: ' . $draft['type']);
        }

        list($status, $raw) = apiCall($site, $token, 'PUT', '?do=post&cid=' . $cid,
            json_encode(array('cid' => $cid, 'status' => 'publish', 'title' => '[verify] 已发布')));
        $expect($status, $raw);

        list($status, $raw) = apiCall($site, $token, 'GET', '?do=post&cid=' . $cid);
        $published = $expect($status, $raw);

        if ('publish' !== $published['status'] || 'post' !== $published['type']) {
            throw new RuntimeException('发布状态异常');
        }

        list($status, $raw) = apiCall($site, $token, 'DELETE', '?do=post&cid=' . $cid);
        $expect($status, $raw);

        list($status, $raw) = apiCall($site, $token, 'GET', '?do=post&cid=' . $cid);
        $expect($status, $raw, array(404));
    });

    $check('评论列表接口', function () use ($site, $token, $expect) {
        list($status, $raw) = apiCall($site, $token, 'GET', '?do=comments');
        $expect($status, $raw);
    });

    $check('分类与标签列表接口', function () use ($site, $token, $expect) {
        list($status, $raw) = apiCall($site, $token, 'GET', '?do=categories');
        $expect($status, $raw);

        list($status, $raw) = apiCall($site, $token, 'GET', '?do=tags');
        $expect($status, $raw);
    });

    echo implode("\n", $lines), "\n";

    if ($failed > 0) {
        echo "\n{$failed} 项检查未通过（中途失败可能残留名为 verify-* 的草稿）\n";
        return 1;
    }

    echo "\n全部通过，API 运行正常（Typecho {$version}）\n";
    return 0;
}

// ---------------------------------------------------------------- 命令实现

function requireArgs(array $args, int $index): string
{
    if (!isset($args[$index])) {
        fwrite(STDERR, "缺少必需参数\n");
        exit(2);
    }

    return $args[$index];
}

function buildPostBody(array $flags, ?int $cid = null): array
{
    $body = array();

    foreach (array('title', 'text', 'name', 'slug', 'description', 'parent',
        'visibility', 'password', 'created', 'template', 'order', 'author', 'mail', 'url',
        'allowComment', 'allowPing', 'allowFeed') as $field) {
        if (isset($flags[$field])) {
            $body[$field] = $flags[$field];
        }
    }

    if (isset($flags['file'])) {
        if (!is_file($flags['file'])) {
            fwrite(STDERR, "文件不存在: {$flags['file']}\n");
            exit(2);
        }

        $body['text'] = (string) file_get_contents($flags['file']);
    }

    if (isset($flags['slug'])) {
        $body['slug'] = $flags['slug'];
    }

    if (isset($flags['tags'])) {
        $body['tags'] = $flags['tags'];
    }

    if (isset($flags['categories'])) {
        $body['categories'] = array_filter(array_map('trim', explode(',', $flags['categories'])));
    }

    if (isset($flags['markdown'])) {
        $body['markdown'] = $flags['markdown'] ? 1 : 0;
    }

    if (isset($flags['status'])) {
        $body['status'] = $flags['status'];
    }

    if (null !== $cid) {
        $body['cid'] = $cid;
    }

    return $body;
}

// ---------------------------------------------------------------- 主流程

$config = loadConfig($configPath);
$site = $site ?: ($config['site'] ?? null);
$token = $token ?: ($config['token'] ?? null);

$command = $positional[0] ?? null;
$args = array_slice($positional, 1);

if ($version || $help || null === $command) {
    echo $version ? 'typecho CLI ' . CLIENT_VERSION . "\n" : usage(), "\n";
    exit(0);
}

if ('login' === $command) {
    echo '站点地址 (如 https://example.com): ';
    $site = trim((string) fgets(STDIN));
    echo '应用令牌 (tpa_...): ';
    $token = trim((string) fgets(STDIN));

    if ('' === $site || '' === $token) {
        fwrite(STDERR, "站点与令牌均不能为空\n");
        exit(2);
    }

    $path = saveConfig($configPath, array('site' => $site, 'token' => $token));
    echo "已保存到 {$path}\n";
    exit(0);
}

if (null === $site || null === $token) {
    fwrite(STDERR, "缺少连接信息：请先运行 login，或使用 --site= --token=\n");
    exit(2);
}

switch ($command) {
    case 'status':
        emit(run($site, $token, 'GET', '?do=status'), $format);
        break;

    case 'post:list':
    case 'posts':
        $query = '?do=posts';

        foreach (array('status', 'search', 'page', 'pageSize') as $key) {
            if (isset($flags[$key])) {
                $query .= '&' . $key . '=' . urlencode($flags[$key]);
            }
        }

        emit(run($site, $token, 'GET', $query), $format);
        break;

    case 'post:get':
        emit(run($site, $token, 'GET', '?do=post&cid=' . requireArgs($args, 0)), $format);
        break;

    case 'post:create':
        emit(run($site, $token, 'POST', '?do=post', buildPostBody($flags)), $format);
        break;

    case 'post:update':
        emit(run($site, $token, 'PUT', '?do=post&cid=' . requireArgs($args, 0),
            buildPostBody($flags, (int) $args[0])), $format);
        break;

    case 'post:publish':
        emit(run($site, $token, 'PUT', '?do=post&cid=' . requireArgs($args, 0),
            buildPostBody(array('status' => 'publish'), (int) $args[0])), $format);
        break;

    case 'post:delete':
        run($site, $token, 'DELETE', '?do=post&cid=' . requireArgs($args, 0));
        echo "已删除\n";
        break;

    case 'page:list':
    case 'pages':
        emit(run($site, $token, 'GET', '?do=pages'), $format);
        break;

    case 'page:get':
        emit(run($site, $token, 'GET', '?do=page&cid=' . requireArgs($args, 0)), $format);
        break;

    case 'page:create':
        emit(run($site, $token, 'POST', '?do=page', buildPostBody($flags)), $format);
        break;

    case 'page:update':
        emit(run($site, $token, 'PUT', '?do=page&cid=' . requireArgs($args, 0),
            buildPostBody($flags, (int) $args[0])), $format);
        break;

    case 'page:publish':
        emit(run($site, $token, 'PUT', '?do=page&cid=' . requireArgs($args, 0),
            buildPostBody(array('status' => 'publish'), (int) $args[0])), $format);
        break;

    case 'page:delete':
        run($site, $token, 'DELETE', '?do=page&cid=' . requireArgs($args, 0));
        echo "已删除\n";
        break;

    case 'comment:list':
    case 'comments':
        $query = '?do=comments';

        foreach (array('status', 'page', 'pageSize') as $key) {
            if (isset($flags[$key])) {
                $query .= '&' . $key . '=' . urlencode($flags[$key]);
            }
        }

        emit(run($site, $token, 'GET', $query), $format);
        break;

    case 'comment:update':
    case 'comment:approve':
    case 'comment:spam':
    case 'comment:waiting':
        $coid = requireArgs($args, 0);
        $status = isset($flags['status'])
            ? $flags['status']
            : (0 === strpos($command, 'comment:') ? substr($command, 8) : 'approved');

        emit(run($site, $token, 'PUT', '?do=comment&coid=' . $coid,
            array('coid' => (int) $coid, 'status' => $status)), $format);
        break;

    case 'comment:edit':
        emit(run($site, $token, 'PUT', '?do=comment-edit&coid=' . requireArgs($args, 0),
            buildPostBody($flags)), $format);
        break;

    case 'comment:reply':
        emit(run($site, $token, 'POST', '?do=comment-reply&coid=' . requireArgs($args, 0),
            buildPostBody($flags)), $format);
        break;

    case 'comment:delete':
        run($site, $token, 'DELETE', '?do=comment&coid=' . requireArgs($args, 0));
        echo "已删除\n";
        break;

    case 'category:list':
        emit(run($site, $token, 'GET', '?do=categories'), $format);
        break;

    case 'tag:list':
        emit(run($site, $token, 'GET', '?do=tags'), $format);
        break;

    case 'category:create':
        emit(run($site, $token, 'POST', '?do=category', buildPostBody($flags)), $format);
        break;

    case 'category:update':
        emit(run($site, $token, 'PUT', '?do=category&mid=' . requireArgs($args, 0),
            buildPostBody($flags)), $format);
        break;

    case 'category:delete':
        run($site, $token, 'DELETE', '?do=category&mid=' . requireArgs($args, 0));
        echo "已删除\n";
        break;

    case 'tag:create':
        emit(run($site, $token, 'POST', '?do=tag', buildPostBody($flags)), $format);
        break;

    case 'tag:update':
        emit(run($site, $token, 'PUT', '?do=tag&mid=' . requireArgs($args, 0),
            buildPostBody($flags)), $format);
        break;

    case 'tag:delete':
        run($site, $token, 'DELETE', '?do=tag&mid=' . requireArgs($args, 0));
        echo "已删除\n";
        break;

    case 'media:upload':
        emit(run($site, $token, 'POST', '?do=media', null, requireArgs($args, 0)), $format);
        break;

    case 'verify':
    case 'doctor':
        exit(verifySite($site, $token));

    default:
        fwrite(STDERR, "未知命令: {$command}（--help 查看用法）\n");
        exit(2);
}
