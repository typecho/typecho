<?php

namespace TypechoPlugin\Api;

use Typecho\Common;
use Typecho\Db;
use Typecho\Widget\Terminal;
use Widget\ActionInterface;
use Widget\Base;
use Widget\Comments\Edit as CommentsEdit;
use Widget\Contents\Post\Edit as PostEdit;
use Widget\Metas\Category\Edit as CategoryEdit;
use Widget\Metas\Tag\Edit as TagEdit;
use Widget\Upload;
use Widget\User;

if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

/**
 * REST 风格内容管理 API。
 *
 * 认证：Authorization: Bearer tpa_{publicId}_{secret}（或 X-Typecho-Token 头），
 * 校验通过后经 User::simpleLogin() 注入登录态——这是核心专为插件提供的入口。
 * 权限双重约束：token scope + 所属用户组，两者取交集。
 * 写操作完全复用既有 Edit Widget（与后台/ XML-RPC 同一条代码路径），
 * 依赖 sandbox + Terminal 捕获 Widget 内部的 goBack()/redirect 退出。
 *
 * @package Api
 */
class Api extends Base implements ActionInterface
{
    /** method + do 查询参数 → [scope, 用户组]；单端点分发与 XML-RPC 的挂载方式一致 */
    private const ROUTES = [
        'GET status'           => ['read', 'subscriber'],
        'GET posts'            => ['read', 'subscriber'],
        'GET post'             => ['read', 'subscriber'],
        'POST post'            => ['posts:write', 'contributor'],
        'PUT post'             => ['posts:write', 'contributor'],
        'DELETE post'          => ['posts:write', 'editor'],
        'GET pages'            => ['read', 'subscriber'],
        'GET page'             => ['read', 'subscriber'],
        'POST page'            => ['posts:write', 'contributor'],
        'PUT page'             => ['posts:write', 'contributor'],
        'DELETE page'          => ['posts:write', 'editor'],
        'GET comments'         => ['read', 'subscriber'],
        'PUT comment'          => ['comments:moderate', 'editor'],
        'PUT comment-edit'     => ['comments:moderate', 'editor'],
        'POST comment-reply'   => ['comments:moderate', 'editor'],
        'DELETE comment'       => ['comments:moderate', 'editor'],
        'GET categories'       => ['read', 'subscriber'],
        'POST category'        => ['metas:write', 'editor'],
        'PUT category'         => ['metas:write', 'editor'],
        'DELETE category'      => ['metas:write', 'editor'],
        'GET tags'             => ['read', 'subscriber'],
        'POST tag'             => ['metas:write', 'editor'],
        'PUT tag'              => ['metas:write', 'editor'],
        'DELETE tag'           => ['metas:write', 'editor'],
        'POST media'           => ['media:write', 'contributor'],
    ];

    /** @var array|null 当前令牌行 */
    private ?array $token = null;

    public function execute()
    {
        $authorization = $this->request->getHeader('Authorization') ?? '';
        $token = $this->request->getHeader('X-Typecho-Token')
            ?? preg_replace('/^Bearer\s+/i', '', $authorization);

        if (!preg_match('/^tpa_([0-9a-f]{12})_([A-Za-z0-9_-]{40,})$/', (string) $token, $matches)) {
            $this->fail(401, 'missing or malformed token');
        }

        $row = $this->db->fetchRow($this->db->select()
            ->from('table.apptokens')
            ->where('publicId = ?', $matches[1])
            ->limit(1));

        if (!$row || !hash_equals($row['tokenHash'], hash('sha256', $matches[2]))) {
            $this->fail(401, 'invalid token');
        }

        $this->rateLimit($row);

        if (!User::alloc()->simpleLogin((int) $row['uid'], true)) {
            $this->fail(401, 'token owner no longer exists');
        }

        $this->token = $row;
        $this->db->query($this->db->update('table.apptokens')
            ->rows(['lastUsed' => time()])
            ->where('publicId = ?', $row['publicId']), Db::WRITE);
    }

    /**
     * 按令牌的固定时间窗口限速（窗口/上限来自插件设置）。
     * 计数落在 apptokens 行内：窗口过期则重置，超限则丢弃请求并给出 Retry-After。
     */
    private function rateLimit(array $token)
    {
        $rate = Plugin::rateConfig($this->options);

        if (!$rate['enabled']) {
            return;
        }

        $now = time();
        $stamp = (int) $token['rateStamp'];
        $count = (int) $token['rateCount'];

        if ($now - $stamp >= $rate['window']) {
            $this->db->query($this->db->update('table.apptokens')
                ->rows(['rateCount' => 1, 'rateStamp' => $now])
                ->where('publicId = ?', $token['publicId']), Db::WRITE);
            return;
        }

        if ($count >= $rate['max']) {
            $retry = max(1, $rate['window'] - ($now - $stamp));
            $this->response->setHeader('Retry-After', (string) $retry);
            $this->fail(429, '调用频率超限，请 ' . $retry . ' 秒后重试');
        }

        $this->db->query($this->db->update('table.apptokens')
            ->expression('rateCount', 'rateCount + 1')
            ->where('publicId = ?', $token['publicId']), Db::WRITE);
    }

    public function action()
    {
        $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
        $do = (string) $this->request->get('do', '');
        $route = $method . ' ' . $do;

        if (!isset(self::ROUTES[$route])) {
            $this->fail(404, 'unknown endpoint: ' . $route);
        }

        [$scope, $group] = self::ROUTES[$route];
        $this->authorize($scope, $group);

        switch ($route) {
            case 'GET status':
                $this->json($this->status());
                break;
            case 'GET posts':
                $this->json($this->posts());
                break;
            case 'GET post':
                $this->json($this->post($this->requestCid()));
                break;
            case 'POST post':
                $this->json($this->writePost(null));
                break;
            case 'PUT post':
                $this->json($this->writePost($this->requestCid()));
                break;
            case 'DELETE post':
                $this->json($this->deletePost($this->requestCid()));
                break;
            case 'GET pages':
                $this->json($this->pages());
                break;
            case 'GET page':
                $this->json($this->page($this->requestCid()));
                break;
            case 'POST page':
                $this->json($this->writePage(null));
                break;
            case 'PUT page':
                $this->json($this->writePage($this->requestCid()));
                break;
            case 'DELETE page':
                $this->json($this->deletePage($this->requestCid()));
                break;
            case 'GET comments':
                $this->json($this->comments());
                break;
            case 'PUT comment':
                $body = $this->body();
                $this->json($this->markComment(
                    (int) ($body['coid'] ?? $this->request->filter('int')->get('coid', 0)),
                    (string) ($body['status'] ?? $this->request->get('status', ''))
                ));
                break;
            case 'PUT comment-edit':
                $this->json($this->editComment($this->request->filter('int')->get('coid', 0)));
                break;
            case 'POST comment-reply':
                $this->json($this->replyComment($this->request->filter('int')->get('coid', 0)));
                break;
            case 'DELETE comment':
                $this->json($this->deleteComment($this->request->filter('int')->get('coid', 0)));
                break;
            case 'PUT category':
                $this->json($this->updateMeta('category'));
                break;
            case 'DELETE category':
                $this->json($this->deleteMeta('category'));
                break;
            case 'PUT tag':
                $this->json($this->updateMeta('tag'));
                break;
            case 'DELETE tag':
                $this->json($this->deleteMeta('tag'));
                break;
            case 'GET categories':
                $this->json($this->metas('category'));
                break;
            case 'POST category':
                $this->json($this->createMeta('category'));
                break;
            case 'GET tags':
                $this->json($this->metas('tag'));
                break;
            case 'POST tag':
                $this->json($this->createMeta('tag'));
                break;
            case 'POST media':
                // upload() 自行输出 JSON 并结束请求
                Upload::alloc()->upload();
                break;
        }
    }

    private function requestCid(): int
    {
        $cid = (int) $this->request->filter('int')->get('cid', 0);

        if ($cid <= 0) {
            $this->fail(400, 'cid 参数缺失');
        }

        return $cid;
    }

    // ---------------------------------------------------------------- auth

    private function authorize(string $scope, string $group)
    {
        $scopes = explode(',', $this->token['scope']);

        if (!in_array($scope, $scopes, true)) {
            $this->fail(403, 'token scope 不足: 需要 ' . $scope);
        }

        if (!User::alloc()->pass($group, true)) {
            $this->fail(403, '权限不足');
        }
    }

    // ---------------------------------------------------------------- helpers

    private function fail(int $code, string $message)
    {
        $this->response->setStatus($code);
        $this->response->throwJson(['code' => $code, 'message' => $message]);
    }

    private function json($data)
    {
        $this->response->setStatus(200);
        $this->response->throwJson($data);
    }

    private function body(): array
    {
        $raw = file_get_contents('php://input');
        return is_string($raw) && '' !== $raw ? (json_decode($raw, true) ?: []) : [];
    }

    /** 在 sandbox 中运行 Widget 调用，把 goBack()/redirect 抛出的 Terminal 吞掉 */
    private function sandbox(callable $callback)
    {
        \Typecho\Response::getInstance()->beginSandbox();

        try {
            return $callback();
        } catch (Terminal $e) {
            // Widget 内部的重定向/退出在 sandbox 中以 Terminal 呈现，属正常返回
            return null;
        } finally {
            \Typecho\Response::getInstance()->endSandbox();
        }
    }

    private function metaMid(string $type, string $name): ?int
    {
        $row = $this->db->fetchRow($this->db->select('mid')
            ->from('table.metas')
            ->where('type = ? AND name = ?', $type, $name)
            ->limit(1));

        return $row ? (int) $row['mid'] : null;
    }

    // ---------------------------------------------------------------- status

    private function status(): array
    {
        $count = function (\Typecho\Db\Query $query): int {
            return (int) $this->db->fetchObject($query->select(['COUNT(*)' => 'count']))->count;
        };

        return [
            'typecho' => Common::VERSION,
            'php' => PHP_VERSION,
            'posts' => $count($this->db->select()->from('table.contents')
                ->where('type = ? AND status = ?', 'post', 'publish')),
            'pages' => $count($this->db->select()->from('table.contents')->where('type = ?', 'page')),
            'comments' => $count($this->db->select()->from('table.comments')),
            'commentsWaiting' => $count($this->db->select()->from('table.comments')
                ->where('status = ?', 'waiting')),
            'categories' => $count($this->db->select()->from('table.metas')->where('type = ?', 'category')),
            'tags' => $count($this->db->select()->from('table.metas')->where('type = ?', 'tag')),
            'user' => User::alloc()->name,
        ];
    }

    // ---------------------------------------------------------------- posts

    private function posts(): array
    {
        $page = max(1, (int) ($this->body()['page'] ?? $this->request->get('page', 1)));
        $pageSize = min(100, max(1, (int) ($this->body()['pageSize'] ?? $this->request->get('pageSize', 20))));
        $status = (string) $this->request->get('status', 'all');
        $search = trim((string) $this->request->get('search', ''));

        $total = (int) $this->db->fetchObject(
            $this->postsQuery($status, $search)->select(['COUNT(*)' => 'total'])
        )->total;

        $rows = $this->db->fetchAll($this->postsQuery($status, $search)
            ->order('created', Db::SORT_DESC)
            ->page($page, $pageSize));

        return [
            'list' => $rows,
            'page' => $page,
            'pageSize' => $pageSize,
            'total' => $total,
        ];
    }

    /**
     * 独立构建列表查询；count 与 rows 必须各自新建 Query，
     * 因为 Query 的字段方法会修改对象本身而不是返回副本
     */
    private function postsQuery(string $status, string $search): \Typecho\Db\Query
    {
        $select = $this->db->select('cid', 'title', 'slug', 'created', 'modified',
            'status', 'type', 'authorId', 'commentsNum')
            ->from('table.contents')
            ->where('type = ? OR type = ?', 'post', 'post_draft');

        if ('all' !== $status) {
            $select->where('status = ?', $status);

            if ('publish' === $status) {
                $select->where('type = ?', 'post');
            }
        }

        if ('' !== $search) {
            $select->where('title LIKE ?', '%' . $search . '%');
        }

        return $select;
    }

    private function post(int $cid): array
    {
        $row = $this->db->fetchRow($this->db->select()
            ->from('table.contents')
            ->where('cid = ? AND (type = ? OR type = ?)', $cid, 'post', 'post_draft')
            ->limit(1));

        if (!$row) {
            $this->fail(404, '文章不存在');
        }

        return $row;
    }

    private function writePost(?int $cid): array
    {
        $body = $this->body();

        $title = trim((string) ($body['title'] ?? ''));
        if ('' === $title && null === $cid) {
            $this->fail(400, 'title 不能为空');
        }

        $input = [];
        foreach (['title', 'text', 'visibility', 'password', 'created'] as $field) {
            if (isset($body[$field])) {
                $input[$field] = $body[$field];
            }
        }

        // tags 与后台/XML-RPC 同构：逗号分隔字符串
        if (isset($body['tags'])) {
            $input['tags'] = is_array($body['tags'])
                ? implode(',', array_map('strval', $body['tags']))
                : (string) $body['tags'];
        }

        // 布尔开关：把 JSON 的 true/false 规范化为表单语义的 '1'/'0' 字符串
        foreach (['allowComment', 'allowPing', 'allowFeed'] as $flag) {
            if (array_key_exists($flag, $body)) {
                $input[$flag] = !empty($body[$flag]) ? '1' : '0';
            }
        }

        // slug 缺省时从标题生成，避免 EditTrait::trim(null) 触发弃用告警
        $slug = isset($body['slug']) ? trim((string) $body['slug']) : '';
        $input['slug'] = '' !== $slug
            ? $slug
            : Common::slugName(Common::strBy($title, 'post-' . time()));

        if (isset($body['markdown'])) {
            $input['markdown'] = $body['markdown'] ? 1 : 0;
        }

        // 分类：名称数组；缺省时回退默认分类。
        // 不能传空数组 —— Request::getArray() 对"存在但为空"的参数会返回 [null]，
        // setCategories() 的 array_map('trim') 随之触发 trim(null) 弃用告警
        $input['category'] = [];
        foreach ((array) ($body['categories'] ?? []) as $category) {
            $mid = $this->metaMid('category', (string) $category);

            if (null === $mid) {
                $mid = $this->createMetaMid('category', (string) $category);
            }

            $input['category'][] = $mid;
        }

        if (empty($input['category'])) {
            $input['category'][] = (int) $this->options->defaultCategory;
        }

        // 状态映射：与 XML-RPC 的 wordpressToTypechoStatus 语义一致
        $input['do'] = 'save';
        if (isset($body['status'])) {
            if ('publish' === $body['status'] || 'waiting' === $body['status']) {
                $input['do'] = 'publish';
            } elseif ('private' === $body['status']) {
                $input['do'] = 'publish';
                $input['private'] = 1;
            }
        }

        if (null !== $cid) {
            $input['cid'] = $cid;
        }

        /** @var PostEdit|null $widget */
        $widget = null;
        $this->sandbox(function () use (&$widget, $input) {
            $widget = PostEdit::alloc(null, $input, function (PostEdit $post) {
                $post->prepare()->writePost();
            });
        });

        if (!$widget || !$widget->cid) {
            $this->fail(500, '文章写入失败');
        }

        return ['cid' => (int) $widget->cid, 'do' => $input['do']];
    }

    private function deletePost(int $cid): array
    {
        $exists = $this->db->fetchObject($this->db->select('cid')
            ->from('table.contents')
            ->where('cid = ? AND (type = ? OR type = ?)', $cid, 'post', 'post_draft'));

        if (!$exists) {
            $this->fail(404, '文章不存在');
        }

        $this->sandbox(function () use ($cid) {
            PostEdit::alloc(null, ['cid' => $cid])->deletePost();
        });

        $left = $this->db->fetchObject($this->db->select('cid')
            ->from('table.contents')->where('cid = ?', $cid));

        return ['cid' => $cid, 'deleted' => null === $left];
    }

    // ---------------------------------------------------------------- pages

    private function pages(): array
    {
        $rows = $this->db->fetchAll($this->db->select('cid', 'title', 'slug', 'created',
            'modified', 'status', 'type', 'authorId', 'commentsNum')
            ->from('table.contents')
            ->where('type = ? OR type = ?', 'page', 'page_draft')
            ->order('created', Db::SORT_DESC));

        return ['list' => $rows];
    }

    private function page(int $cid): array
    {
        $row = $this->db->fetchRow($this->db->select()
            ->from('table.contents')
            ->where('cid = ? AND (type = ? OR type = ?)', $cid, 'page', 'page_draft')
            ->limit(1));

        if (!$row) {
            $this->fail(404, '页面不存在');
        }

        return $row;
    }

    /** 页面写入：字段与后台 writePage 一致（无分类/标签，有模板/顺序） */
    private function writePage(?int $cid): array
    {
        $body = $this->body();
        $current = null !== $cid ? $this->page($cid) : null;
        $data = array_merge($current ?? [], $body);
        $title = trim((string) ($data['title'] ?? ''));

        if ('' === $title && null === $cid) {
            $this->fail(400, 'title 不能为空');
        }

        // 隐藏页面使用 status 存储；更新时映射回核心表单的 visibility 字段
        if ($current && !array_key_exists('visibility', $body)) {
            $data['visibility'] = $current['status'];
        }

        $input = [];
        foreach (['title', 'text', 'slug', 'template', 'order', 'visibility',
            'allowComment', 'allowPing', 'allowFeed', 'created'] as $field) {
            if (array_key_exists($field, $data)) {
                $input[$field] = $data[$field];
            }
        }

        // 布尔开关规范化为表单字符串
        foreach (['allowComment', 'allowPing', 'allowFeed'] as $flag) {
            if (array_key_exists($flag, $data)) {
                $input[$flag] = !empty($data[$flag]) ? '1' : '0';
            }
        }

        $slug = isset($data['slug']) ? trim((string) $data['slug']) : '';
        $input['slug'] = '' !== $slug
            ? $slug
            : Common::slugName(Common::strBy($title, 'page-' . time()));

        $input['markdown'] = array_key_exists('markdown', $body)
            ? (!empty($body['markdown']) ? 1 : 0)
            : ($current && 0 === strpos((string) $current['text'], '<!--markdown-->') ? 1 : 0);
        if (isset($input['text'])) {
            // 核心会按 markdown=1 添加前缀，合并旧正文时先移除已有前缀
            $input['text'] = preg_replace('/^<!--markdown-->/', '', $input['text'], 1);
        }

        // 未显式变更状态时保留发布/草稿形态，避免 PUT 标题却生成修订草稿
        $input['do'] = $current && 'page' === $current['type'] ? 'publish' : 'save';
        if (isset($body['status'])) {
            $input['do'] = 'publish' === $body['status'] ? 'publish' : 'save';
        }

        if (null !== $cid) {
            $input['cid'] = $cid;
        }

        $widget = null;
        $this->sandbox(function () use (&$widget, $input) {
            $widget = \Widget\Contents\Page\Edit::alloc(null, $input, function ($page) {
                $page->prepare()->writePage();
            });
        });

        if (!$widget || !$widget->cid) {
            $this->fail(500, '页面写入失败');
        }

        return ['cid' => (int) $widget->cid];
    }

    private function deletePage(int $cid): array
    {
        $exists = $this->db->fetchObject($this->db->select('cid')
            ->from('table.contents')
            ->where('cid = ? AND (type = ? OR type = ?)', $cid, 'page', 'page_draft'));

        if (!$exists) {
            $this->fail(404, '页面不存在');
        }

        $this->sandbox(function () use ($cid) {
            \Widget\Contents\Page\Edit::alloc(null, ['cid' => $cid])->deletePage();
        });

        $left = $this->db->fetchObject($this->db->select('cid')
            ->from('table.contents')->where('cid = ?', $cid));

        return ['cid' => $cid, 'deleted' => null === $left];
    }

    // ---------------------------------------------------------------- comments

    private function comments(): array
    {
        $page = max(1, (int) $this->request->get('page', 1));
        $pageSize = min(100, max(1, (int) $this->request->get('pageSize', 20)));
        $status = (string) $this->request->get('status', 'all');

        $base = $this->db->select('coid', 'cid', 'author', 'authorId', 'mail',
            'text', 'created', 'status', 'parent')
            ->from('table.comments');

        $count = $this->db->select(['COUNT(*)' => 'total'])->from('table.comments');

        if ('all' !== $status) {
            $base->where('status = ?', $status);
            $count->where('status = ?', $status);
        }

        $total = (int) $this->db->fetchObject($count)->total;

        $rows = $this->db->fetchAll($base
            ->order('created', Db::SORT_DESC)
            ->page($page, $pageSize));

        return [
            'list' => $rows,
            'page' => $page,
            'pageSize' => $pageSize,
            'total' => $total,
        ];
    }

    private function markComment(int $coid, string $status): array
    {
        $edit = CommentsEdit::alloc(null, ['coid' => $coid]);
        $this->sandbox(function () use ($edit, $status) {
            $edit->{'approved' === $status ? 'approvedComment'
                : ('spam' === $status ? 'spamComment' : 'waitingComment')}();
        });

        $row = $this->db->fetchRow($this->db->select('coid', 'status')
            ->from('table.comments')->where('coid = ?', $coid));

        if (!$row) {
            $this->fail(404, '评论不存在');
        }

        return ['coid' => $coid, 'status' => $row['status']];
    }

    /** 编辑评论的作者/正文/邮箱/链接/时间，复用核心 Comments\Edit::editComment() */
    private function editComment(int $coid): array
    {
        if ($coid <= 0) {
            $this->fail(400, 'coid 参数缺失');
        }

        // JSON body 不会自动进 \$_POST：把字段合并进 widget 的请求参数，
        // 让核心的 request->get() 在 proxy 模式下优先读取它们
        $edit = CommentsEdit::alloc(null, array_merge(['coid' => $coid], $this->body()));
        $this->sandbox(function () use ($edit) {
            $edit->editComment();
        });

        $row = $this->db->fetchRow($this->db->select('coid', 'author', 'mail', 'url', 'text', 'created')
            ->from('table.comments')->where('coid = ?', $coid));

        if (!$row) {
            $this->fail(404, '评论不存在');
        }

        return $row;
    }

    /** 回复评论（复用核心 replyComment，JSON body 注入 widget 参数） */
    private function replyComment(int $coid): array
    {
        if ($coid <= 0) {
            $this->fail(400, 'coid 参数缺失');
        }

        $body = $this->body();
        if ('' === trim((string) ($body['text'] ?? ''))) {
            $this->fail(400, 'text 不能为空');
        }

        $parent = $this->db->fetchObject($this->db->select('coid')
            ->from('table.comments')->where('coid = ?', $coid));
        if (!$parent) {
            $this->fail(404, '父评论不存在');
        }

        // 机器客户端可以不发送 User-Agent，核心 Comments::insert 需要字符串
        $_SERVER['HTTP_USER_AGENT'] ??= '';

        $edit = CommentsEdit::alloc(null, array_merge(['coid' => $coid], $body));
        $this->sandbox(function () use ($edit) {
            $edit->replyComment();
        });

        $row = $this->db->fetchRow($this->db->select('coid', 'cid', 'author', 'text', 'parent', 'status')
            ->from('table.comments')->where('parent = ?', $coid)
            ->order('coid', Db::SORT_DESC)->limit(1));

        if (!$row) {
            $this->fail(500, '回复评论失败');
        }

        return $row;
    }

    /** 更新分类/标签（复用核心 updateCategory/updateTag） */
    private function updateMeta(string $type): array
    {
        $body = $this->body();
        $mid = (int) ($body['mid'] ?? $this->request->filter('int')->get('mid', 0));

        if ($mid <= 0) {
            $this->fail(400, 'mid 参数缺失');
        }

        $current = $this->db->fetchRow($this->db->select()
            ->from('table.metas')->where('mid = ? AND type = ?', $mid, $type)->limit(1));
        if (!$current) {
            $this->fail(404, ucfirst($type) . ' 不存在');
        }

        // PUT 允许只提交部分字段；核心表单需要的其他值沿用当前记录
        $input = array_merge([
            'name' => $current['name'],
            'slug' => $current['slug'],
            'description' => $current['description'],
            'parent' => $current['parent'],
        ], $body, ['mid' => $mid]);

        if ('' === trim((string) $input['name'])) {
            $this->fail(400, 'name 不能为空');
        }

        // 显式清空 slug 时从名称重新生成；未提交 slug 则保留原值
        if (array_key_exists('slug', $body) && '' === trim((string) $body['slug'])) {
            $input['slug'] = Common::slugName(Common::strBy($input['name'], 'meta-' . time()));
        }

        // Form::getParams() 读取全局 Request，必须通过 callback 同时开启请求沙箱
        $class = 'category' === $type ? CategoryEdit::class : TagEdit::class;
        $errors = [];
        $this->sandbox(function () use ($class, $type, $input, &$errors) {
            $class::allocWithAlias(uniqid('meta-'), null, $input,
                function ($edit) use ($type, &$errors) {
                    $errors = $edit->form('update')->validate();
                    if (!$errors) {
                        $edit->{'update' . ucfirst($type)}();
                    }
                });
        });

        if ($errors) {
            $this->fail(400, implode('；', $errors));
        }

        return $this->db->fetchRow($this->db->select('mid', 'name', 'slug', 'description', 'parent', 'count')
            ->from('table.metas')->where('mid = ?', $mid));
    }

    /** 删除分类/标签（复用核心 deleteCategory/deleteTag，清理关联与子级） */
    private function deleteMeta(string $type): array
    {
        $body = $this->body();
        $mid = (int) ($body['mid'] ?? $this->request->filter('int')->get('mid', 0));

        if ($mid <= 0) {
            $this->fail(400, 'mid 参数缺失');
        }

        $exists = $this->db->fetchObject($this->db->select('mid')
            ->from('table.metas')->where('mid = ? AND type = ?', $mid, $type));
        if (!$exists) {
            $this->fail(404, ucfirst($type) . ' 不存在');
        }

        $class = 'category' === $type ? CategoryEdit::class : TagEdit::class;
        $edit = $class::allocWithAlias(uniqid('meta-'), null, ['mid' => $mid]);
        $this->sandbox(function () use ($edit, $type) {
            $edit->{'delete' . ucfirst($type)}();
        });

        $row = $this->db->fetchRow($this->db->select('mid')
            ->from('table.metas')->where('mid = ?', $mid));

        return ['mid' => $mid, 'deleted' => null === $row];
    }

    private function deleteComment(int $coid): array
    {
        $edit = CommentsEdit::alloc(null, ['coid' => $coid]);
        $this->sandbox(function () use ($edit) {
            $edit->deleteComment();
        });

        $left = $this->db->fetchObject($this->db->select('coid')
            ->from('table.comments')->where('coid = ?', $coid));

        return ['coid' => $coid, 'deleted' => null === $left];
    }

    // ---------------------------------------------------------------- metas

    private function metas(string $type): array
    {
        return [
            'list' => $this->db->fetchAll($this->db->select('mid', 'name', 'slug',
                'description', 'count')
                ->from('table.metas')
                ->where('type = ?', $type)
                ->order('name')),
        ];
    }

    private function createMeta(string $type): array
    {
        $body = $this->body();
        $name = trim((string) ($body['name'] ?? ''));

        if ('' === $name) {
            $this->fail(400, 'name 不能为空');
        }

        $mid = $this->createMetaMid($type, $name, $body['slug'] ?? null,
            $body['description'] ?? null, (int) ($body['parent'] ?? 0));

        if ($mid <= 0) {
            $this->fail(500, ucfirst($type) . ' 创建失败');
        }

        return ['mid' => $mid, 'name' => $name];
    }

    /**
     * 通过既有 Edit Widget 创建一个分类或标签并返回 mid
     */
    private function createMetaMid(string $type, string $name,
        $slug = null, $description = null, int $parent = 0): int
    {
        $input = [
            'name' => $name,
            'slug' => $slug,
            'description' => $description,
            'parent' => $parent,
        ];

        $widget = null;
        $this->sandbox(function () use (&$widget, $type, $input) {
            if ('category' === $type) {
                $widget = CategoryEdit::alloc(null, $input, function (CategoryEdit $category) {
                    $category->insertCategory();
                });
            } else {
                $widget = TagEdit::alloc(null, $input, function (TagEdit $tag) {
                    $tag->insertTag();
                });
            }
        });

        return $widget ? (int) $widget->mid : 0;
    }
}
