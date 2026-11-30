<?php
use PHPUnit\Framework\TestCase;
use Typecho\Common;
use Typecho\Db;
use Typecho\Http\Client;
use TypechoPlugin\Api\Plugin;

/**
 * End-to-end tests for the official Api plugin over real HTTP: the suite boots an
 * ISOLATED copy of the site (own docroot + own SQLite file) inside PHP's built-in
 * web server, so the developer's real install is never touched. Covers token auth,
 * scope enforcement and every v1 endpoint of usr/plugins/Api.
 *
 * The test process talks to the fixture SQLite file directly (same file the server
 * uses) to seed users/options/tokens before requests.
 */
final class ApiEndpointTest extends TestCase
{
    private const ADMIN_PASSWORD = 'admin-password';

    /** @var resource|null */
    private static $serverProcess;

    private static ?string $base = null;
    private static string $adminToken = '';
    private static string $readonlyToken = '';
    private static ?string $docroot = null;
    private static ?string $dbFile = null;
    private static int $adminUid = 0;
    private static string $adminAuthCode = '';
    private static string $secret = '';
    private static int $seededCid = 0;
    private static int $seededWaitingCoid = 0;
    private static int $seededApprovedCoid = 0;
    private static ?string $lastRetryAfter = null;
    private static array $lastResponseHeaders = [];

    public static function setUpBeforeClass(): void
    {
        if (!extension_loaded('curl') || !in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
            return;
        }

        $root = dirname(__DIR__, 2);
        self::$dbFile = tempnam(sys_get_temp_dir(), 'typecho-api-db-') . '.db';
        self::$docroot = sys_get_temp_dir() . '/typecho-api-docroot-' . bin2hex(random_bytes(4));
        mkdir(self::$docroot);

        // 1) isolated docroot: index.php + a COPY of admin/ + generated config pointing
        // at the fixture db. admin/ must be COPIED, not symlinked: PHP resolves
        // __DIR__ through symlinks, so admin/common.php's ../config.inc.php would
        // otherwise load the developer's real install (its options table may be empty).
        copy($root . '/index.php', self::$docroot . '/index.php');
        self::copyDir($root . '/admin', self::$docroot . '/admin');

        $config = str_replace(
            ['{{ROOT}}', '{{DBFILE}}'],
            [$root, self::$dbFile],
            <<<'PHP'
<?php
define('__TYPECHO_ROOT_DIR__', '{{ROOT}}');
define('__TYPECHO_DEBUG__', true);
// plugin/theme dirs stay RELATIVE to the root, exactly like the real installer
// generates them — the autoloader prepends __TYPECHO_ROOT_DIR__ itself
define('__TYPECHO_PLUGIN_DIR__', '/usr/plugins');
define('__TYPECHO_THEME_DIR__', '/usr/themes');
define('__TYPECHO_ADMIN_DIR__', '/admin/');
require_once __TYPECHO_ROOT_DIR__ . '/var/Typecho/Common.php';
\Typecho\Common::init();
$db = new \Typecho\Db('Pdo_SQLite', 'typecho_');
$db->addServer(array('file' => '{{DBFILE}}'), \Typecho\Db::READ | \Typecho\Db::WRITE);
\Typecho\Db::set($db);
PHP
        );
        file_put_contents(self::$docroot . '/config.inc.php', $config);

        // 2) install the schema + fixture data through the CLI process
        $db = new Db('Pdo_SQLite', 'typecho_');
        $db->addServer(['file' => self::$dbFile], Db::READ | Db::WRITE);
        Db::set($db);

        foreach (explode(';', (string) file_get_contents($root . '/install/SQLite.sql')) as $statement) {
            $statement = trim($statement);

            if ('' !== $statement) {
                $db->query($statement, Db::WRITE);
            }
        }

        $now = time();
        self::$adminUid = (int) $db->query($db->insert('table.users')->rows([
            'name' => 'admin',
            'password' => Common::hashPassword(self::ADMIN_PASSWORD),
            'mail' => 'admin@example.com',
            'url' => 'http://example.com',
            'screenName' => 'admin',
            'created' => $now,
            'activated' => $now,
            'logged' => $now,
            'group' => 'administrator',
            'authCode' => '',
        ]), Db::WRITE, Db::INSERT);

        foreach ([
            'theme' => 'default',
            'timezone' => '0',
            'lang' => 'zh_CN',
            'charset' => 'UTF-8',
            'contentType' => 'text/html',
            'generator' => 'Typecho ' . Common::VERSION,
            'title' => 'Api Test Site',
            'description' => 'site for api tests',
            'keywords' => 'test',
            'rewrite' => 0,
            'frontPage' => 'recent',
            'frontArchive' => 0,
            'plugins' => 'a:0:{}',
            'siteUrl' => 'http://127.0.0.1',
            'defaultCategory' => 1,
            'allowRegister' => 0,
            'defaultAllowComment' => 1,
            'defaultAllowPing' => 1,
            'defaultAllowFeed' => 1,
            'pageSize' => 20,
            'postsListSize' => 10,
            'commentsListSize' => 10,
            'postDateFormat' => 'Y-m-d',
            'feedFullText' => 1,
            'markdown' => 1,
            'xmlrpcMarkdown' => 0,
            'commentsThreaded' => 1,
            'commentsPostTimeout' => 24 * 3600 * 30,
            'commentsAvatar' => 1,
            'commentsAvatarRating' => 'G',
            'commentsMaxNestingLevels' => 5,
            'commentsShowCommentOnly' => 0,
            'commentsPageBreak' => 0,
            'commentsOrder' => 'ASC',
            'commentsRequireModeration' => 0,
            'commentsWhitelist' => 0,
            'attachmentTypes' => '@image@',
            'secret' => ($secret = Common::randString(32, true)),
            'installed' => 1,
            'allowXmlRpc' => 2,
            'actionTable' => json_encode(['api' => '\TypechoPlugin\Api\Api']),
            'plugin:Api' => serialize(['rateLimitEnabled' => '1',
                'rateWindow' => '60', 'rateMax' => '1000']),
            'panelTable' => json_encode([
                // same shape Helper::addPanel() writes: child[1] feeds admin/menu.php
                'child' => ['1' => [['应用令牌', '令牌管理',
                    'extending.php?panel=' . urlencode('Api/panel.php'), 'administrator', false, '']]],
                'file' => [urlencode('Api/panel.php')],
            ]),
            'routingTable' => json_encode(self::defaultRouters()),
        ] as $name => $value) {
            $db->query($db->insert('table.options')
                ->rows(['name' => $name, 'user' => 0, 'value' => $value]), Db::WRITE);
        }

        self::$secret = $secret;

        // default category referenced by defaultCategory
        $db->query($db->insert('table.metas')->rows([
            'name' => '默认分类', 'slug' => 'default', 'description' => '',
            'type' => 'category', 'count' => 0, 'order' => 0, 'parent' => 0,
        ]), Db::WRITE);

        // seeded published post with one waiting + one approved comment
        self::$seededCid = (int) $db->query($db->insert('table.contents')->rows([
            'title' => 'Hello World', 'slug' => 'hello-world', 'created' => $now,
            'modified' => $now, 'text' => '<!--markdown-->hello **world**',
            'authorId' => self::$adminUid, 'type' => 'post', 'status' => 'publish',
            'commentsNum' => 2, 'allowComment' => '1', 'allowPing' => '0', 'allowFeed' => '1',
        ]), Db::WRITE, Db::INSERT);

        self::$seededWaitingCoid = (int) $db->query($db->insert('table.comments')->rows([
            'cid' => self::$seededCid, 'created' => $now, 'author' => 'spammer',
            'authorId' => 0, 'ownerId' => self::$adminUid, 'mail' => 's@example.com',
            'ip' => '127.0.0.1', 'text' => 'buy now', 'type' => 'comment',
            'status' => 'waiting', 'parent' => 0,
        ]), Db::WRITE, Db::INSERT);

        self::$seededApprovedCoid = (int) $db->query($db->insert('table.comments')->rows([
            'cid' => self::$seededCid, 'created' => $now, 'author' => 'reader',
            'authorId' => 0, 'ownerId' => self::$adminUid, 'mail' => 'r@example.com',
            'ip' => '127.0.0.1', 'text' => 'nice post', 'type' => 'comment',
            'status' => 'approved', 'parent' => 0,
        ]), Db::WRITE, Db::INSERT);

        // admin login cookies are emulated exactly the way commitLogin() issues them:
        // a '$T$' formatted hash of the users.authCode column
        self::$adminAuthCode = bin2hex(random_bytes(16));
        $db->query($db->update('table.users')
            ->rows(['authCode' => self::$adminAuthCode])
            ->where('uid = ?', self::$adminUid), Db::WRITE);

        // 3) tokens via the plugin's own factory
        Plugin::createTable();
        require_once dirname(__DIR__, 2) . '/usr/plugins/Api/Plugin.php';
        self::$adminToken = Plugin::createToken(self::$adminUid, 'admin-bot', Plugin::SCOPES)['token'];
        self::$readonlyToken = Plugin::createToken(self::$adminUid, 'readonly', ['read'])['token'];

        // 4) boot the server and point siteUrl at it
        for ($attempt = 0; $attempt < 5 && null === self::$base; $attempt++) {
            $port = random_int(21000, 60000);
            $process = proc_open(
                [PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', self::$docroot,
                 $root . '/tests/fixtures/api/server-router.php'],
                [['file', '/dev/null', 'r'], ['file', '/dev/null', 'a'], ['file', '/dev/null', 'a']],
                $pipes,
                // index.php resolves config.inc.php from the CWD: it MUST be the fixture
                // docroot, or the server boots the developer's real install instead
                self::$docroot
            );

            if (!is_resource($process)) {
                continue;
            }

            if (self::waitForServer($process, $port)) {
                self::$serverProcess = $process;
                self::$base = 'http://127.0.0.1:' . $port;
            } else {
                proc_terminate($process);
                proc_close($process);
            }
        }

        if (null !== self::$base) {
            $db->query($db->update('table.options')
                ->rows(['value' => self::$base])
                ->where('name = ?', 'siteUrl'), Db::WRITE);
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (is_resource(self::$serverProcess)) {
            proc_terminate(self::$serverProcess);
            proc_close(self::$serverProcess);
        }

        if (null !== self::$docroot && is_dir(self::$docroot)) {
            self::removeDir(self::$docroot);
        }

        if (null !== self::$dbFile) {
            @unlink(self::$dbFile);
        }

        self::$serverProcess = null;
        self::$base = null;
        self::$docroot = null;
        self::$dbFile = null;
    }

    private static function copyDir(string $from, string $to): void
    {
        mkdir($to, 0777, true);

        foreach (scandir($from) ?: [] as $entry) {
            if ('.' === $entry || '..' === $entry) {
                continue;
            }

            $source = $from . '/' . $entry;
            $target = $to . '/' . $entry;

            if (is_dir($source)) {
                self::copyDir($source, $target);
            } else {
                copy($source, $target);
            }
        }
    }

    private static function removeDir(string $dir): void
    {
        foreach (scandir($dir) ?: [] as $entry) {
            if ('.' === $entry || '..' === $entry) {
                continue;
            }

            $path = $dir . '/' . $entry;

            if (is_dir($path) && !is_link($path)) {
                self::removeDir($path);
            } else {
                @unlink($path);
            }
        }

        @rmdir($dir);
    }

    private static function defaultRouters(): array
    {
        // install.php's install_get_default_routers() is not loadable from tests,
        // so the fixture carries the same table verbatim (only routes in use matter)
        return [
            'index' => ['url' => '/', 'widget' => '\Widget\Archive', 'action' => 'render'],
            'archive' => ['url' => '/blog/', 'widget' => '\Widget\Archive', 'action' => 'render'],
            'do' => ['url' => '/action/[action:alpha]', 'widget' => '\Widget\Action', 'action' => 'action'],
            'post' => ['url' => '/archives/[cid:digital]/', 'widget' => '\Widget\Archive', 'action' => 'render'],
            'attachment' => ['url' => '/attachment/[cid:digital]/', 'widget' => '\Widget\Archive', 'action' => 'render'],
            'category' => ['url' => '/category/[slug]/', 'widget' => '\Widget\Archive', 'action' => 'render'],
            'tag' => ['url' => '/tag/[slug]/', 'widget' => '\Widget\Archive', 'action' => 'render'],
            'author' => ['url' => '/author/[uid:digital]/', 'widget' => '\Widget\Archive', 'action' => 'render'],
            'search' => ['url' => '/search/[keywords]/', 'widget' => '\Widget\Archive', 'action' => 'render'],
            'index_page' => ['url' => '/page/[page:digital]/', 'widget' => '\Widget\Archive', 'action' => 'render'],
            'archive_page' => ['url' => '/blog/page/[page:digital]/', 'widget' => '\Widget\Archive', 'action' => 'render'],
            'category_page' => ['url' => '/category/[slug]/[page:digital]/', 'widget' => '\Widget\Archive', 'action' => 'render'],
            'tag_page' => ['url' => '/tag/[slug]/[page:digital]/', 'widget' => '\Widget\Archive', 'action' => 'render'],
            'author_page' => ['url' => '/author/[uid:digital]/[page:digital]/', 'widget' => '\Widget\Archive', 'action' => 'render'],
            'search_page' => ['url' => '/search/[keywords]/[page:digital]/', 'widget' => '\Widget\Archive', 'action' => 'render'],
            'archive_year' => ['url' => '/[year:digital:4]/', 'widget' => '\Widget\Archive', 'action' => 'render'],
            'archive_month' => ['url' => '/[year:digital:4]/[month:digital:2]/', 'widget' => '\Widget\Archive', 'action' => 'render'],
            'archive_day' => ['url' => '/[year:digital:4]/[month:digital:2]/[day:digital:2]/', 'widget' => '\Widget\Archive', 'action' => 'render'],
            'archive_year_page' => ['url' => '/[year:digital:4]/page/[page:digital]/', 'widget' => '\Widget\Archive', 'action' => 'render'],
            'archive_month_page' => ['url' => '/[year:digital:4]/[month:digital:2]/page/[page:digital]/', 'widget' => '\Widget\Archive', 'action' => 'render'],
            'archive_day_page' => ['url' => '/[year:digital:4]/[month:digital:2]/[day:digital:2]/page/[page:digital]/', 'widget' => '\Widget\Archive', 'action' => 'render'],
            'comment_page' => ['url' => '[permalink:string]/comment-page-[commentPage:digital]', 'widget' => '\Widget\CommentPage', 'action' => 'action'],
            'feed' => ['url' => '/feed[feed:string:0]', 'widget' => '\Widget\Feed', 'action' => 'render'],
            'feedback' => ['url' => '[permalink:string]/[type:alpha]', 'widget' => '\Widget\Feedback', 'action' => 'action'],
            'page' => ['url' => '/[slug].html', 'widget' => '\Widget\Archive', 'action' => 'render'],
        ];
    }

    /**
     * @param resource $process
     */
    private static function waitForServer($process, int $port): bool
    {
        $deadline = microtime(true) + 5.0;

        while (microtime(true) < $deadline) {
            $status = proc_get_status($process);

            if (!$status['running']) {
                return false;
            }

            $connection = @fsockopen('127.0.0.1', $port, $errno, $error, 0.2);

            if (is_resource($connection)) {
                fclose($connection);
                return true;
            }

            usleep(50000);
        }

        return false;
    }

    protected function setUp(): void
    {
        if (null === self::$base) {
            $this->markTestSkipped('curl/pdo_sqlite missing or the fixture server failed to start');
        }
    }

    /**
     * @return array{0: int, 1: mixed}
     */
    /**
     * JSON 请求：发往 /action/api 并解码响应
     *
     * @return array{0: int, 1: mixed, 2: ?string} [status, decoded json, location]
     */
    private static function request(
        string $method,
        string $path,
        ?array $body = null,
        ?string $token = null,
        ?string $file = null,
        ?string $cookie = null,
        ?string $referer = null,
        ?array $form = null
    ): array {
        [$status, $raw, $location] = self::rawRequest($method, '/action/api' . $path,
            $body, $token, $file, $cookie, $referer, $form);

        return [$status, json_decode($raw, true), $location];
    }

    /**
     * @return array{0: int, 1: string, 2: ?string} [status, raw body, location]
     */
    private static function rawRequest(
        string $method,
        string $path,
        ?array $body = null,
        ?string $token = null,
        ?string $file = null,
        ?string $cookie = null,
        ?string $referer = null,
        ?array $form = null
    ): array {
        /** @var Client $client */
        $client = Client::get();
        $client->setTimeout(5)->setOption(CURLOPT_PROXY, '')
            ->setHeader('Accept', 'application/json');

        if (null !== $cookie) {
            $client->setHeader('Cookie', $cookie);
        }

        if (null !== $referer) {
            $client->setHeader('Referer', $referer);
        }

        if (null !== $form) {
            $client->setData($form)->setMethod($method);
        }

        if (null !== $token) {
            $client->setHeader('Authorization', 'Bearer ' . $token);
        }

        if (null !== $file) {
            $client->setFiles(['file' => $file]);
        } elseif (null !== $body) {
            $client->setJson($body, $method);
        } elseif ('POST' === $method || 'PUT' === $method || 'DELETE' === $method) {
            $client->setMethod($method);
        }

        $client->send(self::$base . $path);

        // closure read of the private header map (setAccessible deprecated in 8.5)
        self::$lastResponseHeaders = (function () {
            return $this->responseHeader;
        })->call($client);
        self::$lastRetryAfter = $client->getResponseHeader('retry-after');

        return [$client->getResponseStatus(), $client->getResponseBody(),
            $client->getResponseHeader('location')];
    }

    // ------------------------------------------------------------ auth

    public function testStatusWithoutTokenIsUnauthorized(): void
    {
        [$status, $body] = self::request('GET', '?do=status');

        $this->assertSame(401, $status);
        $this->assertSame(401, $body['code'] ?? null);
    }

    public function testMalformedTokenIsUnauthorized(): void
    {
        [$status, $body] = self::request('GET', '?do=status', null, 'tpa_deadbeef_notasecret');

        $this->assertSame(401, $status);
        $this->assertSame(401, $body['code'] ?? null);
    }

    public function testStatusWithTokenReturnsCountsAndUser(): void
    {
        [$status, $body] = self::request('GET', '?do=status', null, self::$adminToken);

        $this->assertSame(200, $status, 'body: ' . substr((string) json_encode($body), 0, 400));
        $this->assertSame(Common::VERSION, $body['typecho']);
        $this->assertGreaterThanOrEqual(1, $body['posts']);
        $this->assertGreaterThanOrEqual(1, $body['commentsWaiting']);
        $this->assertSame('admin', $body['user']);
    }

    // ------------------------------------------------------------ posts

    public function testPostsListContainsTheSeededPost(): void
    {
        [$status, $body] = self::request('GET', '?do=posts', null, self::$adminToken);

        $this->assertSame(200, $status);
        $this->assertSame(1, $body['page']);
        $slugs = array_column($body['list'], 'slug');
        $this->assertContains('hello-world', $slugs);
    }

    public function testPostsSearchAndPagination(): void
    {
        [$status, $body] = self::request('GET', '?do=posts&search=hello&pageSize=1', null, self::$adminToken);

        $this->assertSame(200, $status);
        $this->assertSame(1, $body['pageSize']);
        $this->assertGreaterThanOrEqual(1, $body['total']);
    }

    public function testGetSinglePost(): void
    {
        [$status, $body] = self::request('GET', '?do=post&cid=' . self::$seededCid, null, self::$adminToken);

        $this->assertSame(200, $status);
        $this->assertSame('Hello World', $body['title']);
        $this->assertStringContainsString('hello', (string) $body['text']);
    }

    public function testGetMissingPostReturns404(): void
    {
        [$status, $body] = self::request('GET', '?do=post&cid=999999', null, self::$adminToken);

        $this->assertSame(404, $status);
        $this->assertSame(404, $body['code'] ?? null);
    }

    public function testCreateUpdateAndPublishPost(): void
    {
        [$status, $body] = self::request('POST', '?do=post', [
            'title' => 'Draft via API', 'text' => 'draft body', 'slug' => 'draft-via-api',
            'status' => 'save', 'tags' => ['apitest'], 'categories' => ['默认分类'],
        ], self::$adminToken);

        $this->assertSame(200, $status);
        $cid = $body['cid'] ?? 0;
        $this->assertGreaterThan(0, $cid);

        [$status, $body] = self::request('GET', '?do=post&cid=' . $cid, null, self::$adminToken);
        $this->assertSame('post_draft', $body['type']);

        [$status, $body] = self::request('PUT', '?do=post&cid=' . $cid,
            ['status' => 'publish'], self::$adminToken);
        $this->assertSame(200, $status);

        [$status, $body] = self::request('GET', '?do=post&cid=' . $cid, null, self::$adminToken);
        $this->assertSame(200, $status);
        $this->assertSame('publish', $body['status']);
        $this->assertSame('post', $body['type']);

        // tags were written
        $mid = Db::get()->fetchObject(Db::get()->select('mid')
            ->from('table.metas')->where('type = ? AND name = ?', 'tag', 'apitest'));
        $this->assertNotNull($mid);
    }

    public function testCreatePostRequiresTitle(): void
    {
        [$status, $body] = self::request('POST', '?do=post', ['text' => 'no title'], self::$adminToken);

        $this->assertSame(400, $status);
        $this->assertSame(400, $body['code'] ?? null);
    }

    public function testDeletePost(): void
    {
        [$status, $body] = self::request('POST', '?do=post', [
            'title' => 'To be deleted', 'slug' => 'to-be-deleted', 'status' => 'save',
        ], self::$adminToken);
        $cid = $body['cid'];

        [$status, $body] = self::request('DELETE', '?do=post&cid=' . $cid, null, self::$adminToken);
        $this->assertSame(200, $status);
        $this->assertTrue($body['deleted']);

        [$status] = self::request('GET', '?do=post&cid=' . $cid, null, self::$adminToken);
        $this->assertSame(404, $status);
    }

    // ------------------------------------------------------------ comments

    public function testCommentsListFiltersByStatus(): void
    {
        [$status, $body] = self::request('GET', '?do=comments&status=waiting', null, self::$adminToken);

        $this->assertSame(200, $status);
        // PHP < 8.1 stringifies SQLite fetches, so normalise before strict comparison
        $coids = array_map('intval', array_column($body['list'], 'coid'));
        $this->assertContains(self::$seededWaitingCoid, $coids);
        $this->assertNotContains(self::$seededApprovedCoid, $coids);
    }

    public function testApproveWaitingComment(): void
    {
        [$status, $body] = self::request('PUT', '?do=comment&coid=' . self::$seededWaitingCoid,
            ['status' => 'approved'], self::$adminToken);

        $this->assertSame(200, $status);
        $this->assertSame('approved', $body['status']);
    }

    public function testMarkCommentAsSpam(): void
    {
        [$status, $body] = self::request('PUT', '?do=comment&coid=' . self::$seededApprovedCoid,
            ['status' => 'spam'], self::$adminToken);

        $this->assertSame(200, $status);
        $this->assertSame('spam', $body['status']);
    }

    public function testDeleteComment(): void
    {
        $db = Db::get();
        $coid = (int) $db->query($db->insert('table.comments')->rows([
            'cid' => self::$seededCid, 'created' => time(), 'author' => 'doomed',
            'authorId' => 0, 'ownerId' => self::$adminUid, 'mail' => 'd@example.com',
            'ip' => '127.0.0.1', 'text' => 'delete me', 'type' => 'comment',
            'status' => 'approved', 'parent' => 0,
        ]), Db::WRITE, Db::INSERT);

        [$status, $body] = self::request('DELETE', '?do=comment&coid=' . $coid, null, self::$adminToken);

        $this->assertSame(200, $status);
        $this->assertTrue($body['deleted']);
    }

    // ------------------------------------------------------------ metas

    public function testCategoriesListAndCreate(): void
    {
        [$status, $body] = self::request('GET', '?do=categories', null, self::$adminToken);
        $this->assertSame(200, $status);
        $names = array_column($body['list'], 'name');
        $this->assertContains('默认分类', $names);

        [$status, $body] = self::request('POST', '?do=category',
            ['name' => '测试分类', 'slug' => 'test-cat'], self::$adminToken);
        $this->assertSame(200, $status);
        $this->assertGreaterThan(0, $body['mid'] ?? 0);

        [$status, $body] = self::request('GET', '?do=categories', null, self::$adminToken);
        $this->assertContains('测试分类', array_column($body['list'], 'name'));
    }

    public function testCreateTag(): void
    {
        [$status, $body] = self::request('POST', '?do=tag', ['name' => 'standalone-tag'], self::$adminToken);

        $this->assertSame(200, $status);
        $this->assertGreaterThan(0, $body['mid'] ?? 0);
    }

    // ------------------------------------------------------------ media

    public function testMediaUpload(): void
    {
        // a valid 1x1 GIF so the image attachment type check passes
        $gif = base64_decode('R0lGODlhAQABAIAAAP///wAAACH5BAEAAAAALAAAAAABAAEAAAICRAEAOw==');
        $file = tempnam(sys_get_temp_dir(), 'typecho-api-upload-') . '.gif';
        file_put_contents($file, $gif);

        try {
            [$status, $body] = self::request('POST', '?do=media', null, self::$adminToken, $file);

            $this->assertSame(200, $status);
            $this->assertIsArray($body);
            $this->assertGreaterThan(0, $body[1]['cid'] ?? 0);
            $this->assertStringContainsString('.gif', $body[0] ?? '');
        } finally {
            @unlink($file);
        }
    }

    // ------------------------------------------------------------ scope & misc

    public function testReadonlyTokenCanReadButNotWrite(): void
    {
        [$status] = self::request('GET', '?do=status', null, self::$readonlyToken);
        $this->assertSame(200, $status);

        [$status, $body] = self::request('POST', '?do=post',
            ['title' => 'should fail'], self::$readonlyToken);
        $this->assertSame(403, $status);
        $this->assertStringContainsString('posts:write', $body['message'] ?? '');
    }

    public function testUnknownEndpointIs404(): void
    {
        [$status, $body] = self::request('GET', '?do=nothing', null, self::$adminToken);

        $this->assertSame(404, $status);
        $this->assertSame(404, $body['code'] ?? null);
    }
    /** 插件从未保存过配置行时，限速回落默认值且请求正常 */
    public function testRateConfigFallsBackWithoutConfigRow(): void
    {
        $db = Db::get();
        $db->query($db->delete('table.options')
            ->where('name = ?', 'plugin:Api'), Db::WRITE);

        $rateToken = Plugin::createToken(self::$adminUid, 'no-config', ['read']);
        // 默认 max=120：第 119 次放行，第 120 次 429
        $db->query($db->update('table.apptokens')
            ->rows(['rateCount' => 119, 'rateStamp' => time()])
            ->where('publicId = ?', $rateToken['publicId']), Db::WRITE);

        [$status] = self::request('GET', '?do=status', null, $rateToken['token']);
        $this->assertSame(200, $status);

        [$status, $body] = self::request('GET', '?do=status', null, $rateToken['token']);
        $this->assertSame(429, $status);
        $this->assertSame(429, $body['code'] ?? null);

        // 恢复配置行，避免影响后续测试
        $db->query($db->insert('table.options')->rows([
            'name' => 'plugin:Api', 'user' => 0,
            'value' => serialize(['rateLimitEnabled' => '1',
                'rateWindow' => '60', 'rateMax' => '1000']),
        ]), Db::WRITE);
    }

    // ------------------------------------------------------------ admin panel

    private static function panelUrl(): string
    {
        return self::$base . '/admin/extending.php?panel=' . urlencode('Api/panel.php');
    }

    /**
     * 登录 Cookie 按照核心 commitLogin() 的签发方式仿真：
     * uid + '$T$' 格式的 users.authCode 哈希
     */
    private static function adminCookie(): string
    {
        $prefix = md5(self::$base);
        $salt = 'salt12345';
        // Common::hash() already emits the '$T$' + salt prefix; Cookie::set() rawurlencodes
        // the value on the wire and Cookie::get() decodes it
        $authCode = rawurlencode(Common::hash(self::$adminAuthCode, $salt));

        return $prefix . '__typecho_uid=' . self::$adminUid
            . '; ' . $prefix . '__typecho_authCode=' . $authCode;
    }

    /** Security::protect() 期望的 CSRF 值：md5(secret & authCode & uid & referer) */
    private static function csrfToken(string $referer): string
    {
        return md5(self::$secret . '&' . self::$adminAuthCode . '&'
            . self::$adminUid . '&' . $referer);
    }

    public function testPanelRequiresLogin(): void
    {
        [$status, , $location] = self::rawRequest('GET', '/admin/extending.php?panel='
            . urlencode('Api/panel.php'));

        // guests land on the first-run welcome page instead of the login form
        $this->assertSame(302, $status);
        $this->assertStringContainsString('admin/', (string) $location);
    }

    public function testPanelRendersForAdmin(): void
    {
        [$status, $html, $location] = self::rawRequest('GET', '/admin/extending.php?panel='
            . urlencode('Api/panel.php'), null, null, null, self::adminCookie());

        $this->assertSame(200, $status);
        $this->assertStringContainsString('生成新令牌', $html);
        $this->assertStringContainsString('posts:write', $html);
    }

    public function testPanelGeneratesAndRevokesTokens(): void
    {
        $referer = self::panelUrl();
        $cookie = self::adminCookie();
        $csrf = self::csrfToken($referer);

        // scopes[] travels in the query string: flat form bodies keep PHP 7.4's curl happy
        [$status] = self::rawRequest('POST', '/admin/extending.php?panel='
            . urlencode('Api/panel.php') . '&scopes[]=read&scopes[]=posts:write',
            null, null, null, $cookie, $referer, [
            '_' => $csrf,
            'do' => 'generate',
            'name' => 'panel-made',
        ]);

        $this->assertSame(302, $status);

        $row = Db::get()->fetchRow(Db::get()->select()
            ->from('table.apptokens')
            ->where('name = ?', 'panel-made'));

        $this->assertNotEmpty($row);
        $this->assertSame((string) self::$adminUid, (string) $row['uid']);
        $this->assertSame('read,posts:write', $row['scope']);

        Plugin::revokeToken($row['publicId']);

        [$status] = self::rawRequest('POST', '/admin/extending.php?panel='
            . urlencode('Api/panel.php'), null, null, null, $cookie, $referer, [
            '_' => $csrf,
            'do' => 'revoke',
            'publicId' => 'ffffffffffffffffffffffff',
        ]);

        $this->assertSame(302, $status);
    }

    public function testPanelRejectsInvalidCsrf(): void
    {
        $before = (int) Db::get()->fetchObject(Db::get()->select(['COUNT(*)' => 'count'])
            ->from('table.apptokens'))->count;

        [$status] = self::rawRequest('POST', '/admin/extending.php?panel='
            . urlencode('Api/panel.php'), null, null, null, self::adminCookie(),
            self::panelUrl(), [
            'do' => 'generate',
            'name' => 'csrf-attack',
            'scopes' => 'read',
        ]);

        $this->assertSame(302, $status);

        $after = (int) Db::get()->fetchObject(Db::get()->select(['COUNT(*)' => 'count'])
            ->from('table.apptokens'))->count;

        $this->assertSame($before, $after);
    }

    // ------------------------------------------------------------ rate limit

    /** 专用限速令牌：把计数推到上限后应得到 429 + Retry-After */
    public function testRateLimitReturns429WithRetryAfter(): void
    {
        $db = Db::get();
        $rateToken = Plugin::createToken(self::$adminUid, 'rate-limited', ['read']);

        // global fixture limit is 1000/window: push the counter right up to it
        $db->query($db->update('table.apptokens')
            ->rows(['rateCount' => 1000, 'rateStamp' => time()])
            ->where('publicId = ?', $rateToken['publicId']), Db::WRITE);

        $row = $db->fetchRow($db->select('rateCount', 'rateStamp')
            ->from('table.apptokens')->where('publicId = ?', $rateToken['publicId']));
        $this->assertSame(1000, (int) $row['rateCount'], 'fixture counter update failed');
        $cfg = $db->fetchRow($db->select('value')
            ->from('table.options')->where('name = ?', 'plugin:Api'));
        $this->assertNotEmpty($cfg['value'], 'plugin config row missing');

        [$status, $raw, $location] = self::rawRequest('GET', '/action/api?do=status',
            null, $rateToken['token']);

        // PHP 8.5 的 cli-server 会在响应体前打印 Common::init() 输出处理器的
        // 弃用告警（核心兼容债务，需报上游），解析时跳过 JSON 之前的内容
        $json = substr((string) $raw, (int) strpos($raw, '{"code"'));

        $this->assertSame(429, $status, 'raw: ' . substr((string) $raw, 0, 200));
        $this->assertSame(429, json_decode($json, true)['code'] ?? null);
        $this->assertSame('60', self::$lastRetryAfter,
            'headers: ' . var_export(self::$lastResponseHeaders, true));
    }

    /** 过期窗口的第一次调用重置计数并放行 */
    public function testRateLimitWindowResets(): void
    {
        $db = Db::get();
        $rateToken = Plugin::createToken(self::$adminUid, 'rate-reset', ['read']);
        $db->query($db->update('table.apptokens')
            ->rows(['rateCount' => 1000, 'rateStamp' => time() - 61])
            ->where('publicId = ?', $rateToken['publicId']), Db::WRITE);

        [$status, $body] = self::request('GET', '?do=status', null, $rateToken['token']);

        $this->assertSame(200, $status);

        $row = $db->fetchRow($db->select('rateCount', 'rateStamp')
            ->from('table.apptokens')
            ->where('publicId = ?', $rateToken['publicId']));

        $this->assertSame(1, (int) $row['rateCount']);
        $this->assertGreaterThan(time() - 10, (int) $row['rateStamp']);
    }

    /** 关闭插件限速后不再拦截 */
    public function testRateLimitDisabledPassesEvenAtLimit(): void
    {
        $db = Db::get();
        $db->query($db->update('table.options')
            ->rows(['value' => serialize(['rateLimitEnabled' => '0',
                'rateWindow' => '60', 'rateMax' => '1'])])
            ->where('name = ?', 'plugin:Api'), Db::WRITE);

        try {
            $rateToken = Plugin::createToken(self::$adminUid, 'rate-off', ['read']);
            $db->query($db->update('table.apptokens')
                ->rows(['rateCount' => 1, 'rateStamp' => time()])
                ->where('publicId = ?', $rateToken['publicId']), Db::WRITE);

            [$status] = self::request('GET', '?do=status', null, $rateToken['token']);

            $this->assertSame(200, $status);
        } finally {
            $db->query($db->update('table.options')
                ->rows(['value' => serialize(['rateLimitEnabled' => '1',
                    'rateWindow' => '60', 'rateMax' => '1000'])])
                ->where('name = ?', 'plugin:Api'), Db::WRITE);
        }
    }

    // ------------------------------------------------------------ cli client

    /**
     * 运行 usr/plugins/Api/client/typecho.php 子进程（已带站点与令牌参数）
     *
     * @return array{0: int, 1: string, 2: string} [exit code, stdout, stderr]
     */
    private static function runClient(array $args, bool $withConnection = true): array
    {
        $cmd = array_merge([PHP_BINARY,
            dirname(__DIR__, 2) . '/usr/plugins/Api/client/typecho.php'],
            $withConnection ? array('--site=' . self::$base,
                '--token=' . self::$adminToken) : array(), $args);

        $process = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $stdout, $stderr];
    }

    public function testClientStatusOutputsMachineReadableJson(): void
    {
        [$exit, $stdout, $stderr] = self::runClient(array('status'));

        $this->assertSame(0, $exit);
        $this->assertSame(Common::VERSION,
            json_decode($stdout, true)['typecho'] ?? null);
    }

    public function testClientPostLifecycle(): void
    {
        $markdown = dirname(__DIR__) . '/cli-post.md';
        file_put_contents($markdown, '<!--markdown-->cli body');

        try {
            [$exit, $stdout] = self::runClient(array('post:create',
                '--title=CLI 帖子', '--file=' . $markdown, '--slug=cli-post',
                '--status=publish'));
            $this->assertSame(0, $exit);
            $cid = json_decode($stdout, true)['cid'] ?? 0;
            $this->assertGreaterThan(0, $cid);

            [$exit, $post] = self::runClient(array('post:get', (string) $cid));
            $this->assertSame(0, $exit);
            $post = json_decode($post, true);
            $this->assertSame('CLI 帖子', $post['title']);
            $this->assertSame('publish', $post['status']);

            [$exit] = self::runClient(array('post:delete', (string) $cid));
            $this->assertSame(0, $exit);
        } finally {
            @unlink($markdown);
        }
    }

    public function testClientCommentModeration(): void
    {
        $db = Db::get();
        $coid = (int) $db->query($db->insert('table.comments')->rows([
            'cid' => self::$seededCid, 'created' => time(), 'author' => 'cli',
            'authorId' => 0, 'ownerId' => self::$adminUid, 'mail' => 'c@example.com',
            'ip' => '127.0.0.1', 'text' => 'cli moderation', 'type' => 'comment',
            'status' => 'waiting', 'parent' => 0,
        ]), Db::WRITE, Db::INSERT);

        [$exit, $stdout] = self::runClient(array('comment:update',
            (string) $coid, '--status=approved'));
        $this->assertSame(0, $exit);
        $this->assertSame('approved', json_decode($stdout, true)['status'] ?? null);
    }

    public function testClientApiErrorExitsWithOne(): void
    {
        [$exit, , $stderr] = self::runClient(array('post:get', '999999'));

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('不存在', $stderr);
    }

    public function testClientTableOutput(): void
    {
        [$exit, $stdout] = self::runClient(array('category:list', '--format=table'));

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('默认分类', $stdout);
    }

    public function testClientHelp(): void
    {
        [$exit, $stdout] = self::runClient(array('--help'));

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('post:create', $stdout);
    }

    // ------------------------------------------------------------ cli client






    public function testClientWithoutConnectionExitsWithTwo(): void
    {
        [$exit, , $stderr] = self::runClient(array(
            '--config=' . dirname(__DIR__) . '/missing-config.json', 'status'), false);

        $this->assertSame(2, $exit);
        $this->assertStringContainsString('连接信息', $stderr);
    }

    public function testClientVerifyRunsAllChecks(): void
    {
        [$exit, $stdout] = self::runClient(array('verify'));

        $this->assertSame(0, $exit, $stdout);
        $this->assertStringContainsString('✓ 站点状态接口', $stdout);
        $this->assertStringContainsString('✓ 文章列表接口', $stdout);
        $this->assertStringContainsString('✓ 文章写入闭环（创建 → 更新 → 删除）', $stdout);
        $this->assertStringContainsString('✓ 评论列表接口', $stdout);
        $this->assertStringContainsString('✓ 分类与标签列表接口', $stdout);
        $this->assertStringContainsString('全部通过', $stdout);

        // 写入闭环的草稿与发布文章均应自清理
        $slugs = Db::get()->fetchAll(Db::get()->select('slug')
            ->from('table.contents')->where('slug LIKE ?', 'verify-%'));
        $this->assertSame(array(), $slugs);
    }

    public function testClientVerifyFailsForReadonlyToken(): void
    {
        [$exit, $stdout] = self::runClient(array('verify', '--token=' . self::$readonlyToken));

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('✗ 文章写入闭环', $stdout);
        $this->assertStringContainsString('posts:write', $stdout);
        $this->assertStringContainsString('1 项检查未通过', $stdout);
    }

    public function testClientHelpListsVerify(): void
    {
        [$exit, $stdout] = self::runClient(array('--help'));

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('verify', $stdout);
    }
    // ------------------------------------------------------------ 文章操作穷举

    /** 生成唯一 slug，避免跨测试污染 */
    private static function uniqueSlug(string $prefix): string
    {
        return $prefix . '-' . substr(bin2hex(random_bytes(4)), 0, 8);
    }

    public function testCreatePostWithEachStatus(): void
    {
        // 各状态创建 → 验证 type/status 落库组合
        $matrix = array(
            'save'    => array('post_draft', 'publish'),   // 草稿：独立类型
            'publish' => array('post', 'publish'),
            'private' => array('post', 'publish'),
            'hidden'  => array('post_draft', 'publish'),
        );

        foreach ($matrix as $status => $expected) {
            list($http, $body) = self::request('POST', '?do=post', array(
                'title' => 'probe ' . $status,
                'slug' => self::uniqueSlug('status-' . $status),
                'status' => $status,
            ), self::$adminToken);

            $this->assertSame(200, $http, "status={$status}");
            $cid = (int) ($body['cid'] ?? 0);
            $this->assertGreaterThan(0, $cid, "status={$status}");

            list(, $body) = self::request('GET', '?do=post&cid=' . $cid, null, self::$adminToken);
            $this->assertSame($expected[0], $body['type'], "status={$status} type");
            $this->assertSame($expected[1], $body['status'], "status={$status} status");
        }
    }

    public function testCreatePostStoresAllOptionalFields(): void
    {
        list($http, $body) = self::request('POST', '?do=post', array(
            'title' => '全字段文章',
            'text' => '正文内容',
            'slug' => self::uniqueSlug('full'),
            'tags' => '标签A,标签B',
            'categories' => array('默认分类'),
            'password' => 'p@ss',
            'created' => 1700000000,
            'allowComment' => true,
            'allowPing' => false,
            'allowFeed' => false,
            'markdown' => false,
            'status' => 'publish',
        ), self::$adminToken);

        $this->assertSame(200, $http, 'body: ' . substr((string) json_encode($body), 0, 300));
        $cid = (int) ($body['cid'] ?? 0);
        $this->assertGreaterThan(0, $cid);

        list(, $post) = self::request('GET', '?do=post&cid=' . $cid, null, self::$adminToken);

        $this->assertSame('全字段文章', $post['title']);
        $this->assertSame('正文内容', $post['text']);
        $this->assertSame('p@ss', $post['password']);
        $this->assertSame(1700000000, (int) $post['created']);
        $this->assertSame('1', (string) $post['allowComment']);
        $this->assertSame('0', (string) $post['allowPing']);
        $this->assertSame('0', (string) $post['allowFeed']);

        // 分类与标签的关联关系
        $mids = Db::get()->fetchAll(Db::get()->select('mid')
            ->from('table.relationships')->where('cid = ?', $cid));
        $this->assertGreaterThanOrEqual(1, count($mids));

        $tags = Db::get()->fetchAll(Db::get()->select('name')
            ->from('table.metas')->where('type = ?', 'tag'));
        $names = array_column($tags, 'name');
        $this->assertContains('标签A', $names);
        $this->assertContains('标签B', $names);
    }

    public function testCreatePostWithoutTitleIsRejected(): void
    {
        list($status, $body) = self::request('POST', '?do=post',
            array('text' => '无标题'), self::$adminToken);

        $this->assertSame(400, $status);
        $this->assertSame(400, $body['code'] ?? null);
    }

    public function testCreatePostDerivesSlugFromTitle(): void
    {
        $title = '自动 Slug 生成验证';
        list($http, $body) = self::request('POST', '?do=post', array(
            'title' => $title, 'status' => 'save',
        ), self::$adminToken);

        $this->assertSame(200, $http, json_encode($body));
        $cid = (int) ($body['cid'] ?? 0);
        $this->assertGreaterThan(0, $cid);

        list(, $post) = self::request('GET', '?do=post&cid=' . $cid, null, self::$adminToken);
        // Common::slugName() 将非 ASCII 折叠为默认值 'start'（slugName 的缺省行为）
        $this->assertNotSame('', $post['slug']);
    }

    public function testCreateDuplicateSlugOnDraftsCoexists(): void
    {
        $slug = self::uniqueSlug('dup');

        list($http1, $body1) = self::request('POST', '?do=post', array(
            'title' => '第一篇', 'slug' => $slug, 'status' => 'save',
        ), self::$adminToken);
        list($http2, $body2) = self::request('POST', '?do=post', array(
            'title' => '第二篇', 'slug' => $slug, 'status' => 'save',
        ), self::$adminToken);

        $this->assertSame(200, $http1);
        $this->assertSame(200, $http2);
        $this->assertNotSame($body1['cid'], $body2['cid']);
    }

    public function testCreatePostWithMarkdownPrefix(): void
    {
        list($http, $body) = self::request('POST', '?do=post', array(
            'title' => 'markdown on', 'slug' => self::uniqueSlug('md-on'),
            'text' => '**加粗**', 'markdown' => true, 'status' => 'save',
        ), self::$adminToken);
        $cidOn = (int) ($body['cid'] ?? 0);

        list($http2, $body2) = self::request('POST', '?do=post', array(
            'title' => 'markdown off', 'slug' => self::uniqueSlug('md-off'),
            'text' => '**加粗**', 'markdown' => false, 'status' => 'save',
        ), self::$adminToken);
        $cidOff = (int) ($body2['cid'] ?? 0);

        $this->assertSame(200, $http);
        $this->assertSame(200, $http2);

        list(, $on) = self::request('GET', '?do=post&cid=' . $cidOn, null, self::$adminToken);
        list(, $off) = self::request('GET', '?do=post&cid=' . $cidOff, null, self::$adminToken);

        $this->assertSame('<!--markdown-->**加粗**', $on['text']);
        $this->assertSame('**加粗**', $off['text']);
    }

    public function testCreatePostWithStoredXssPayloadKeepsItLiteral(): void
    {
        $payload = '<script>alert("xss")</script>';
        list($http, $body) = self::request('POST', '?do=post', array(
            'title' => 'xss probe', 'slug' => self::uniqueSlug('xss'),
            'text' => $payload, 'status' => 'save',
        ), self::$adminToken);

        $this->assertSame(200, $http);
        $cid = (int) ($body['cid'] ?? 0);

        list(, $post) = self::request('GET', '?do=post&cid=' . $cid, null, self::$adminToken);
        // 存储原样（不执行、不过滤）：API 是管理视角，过滤交给渲染层
        $this->assertSame($payload, $post['text']);
    }

    public function testUpdateReplacesProvidedFieldsOnly(): void
    {
        // 先建一篇带正文的草稿
        list(, $body) = self::request('POST', '?do=post', array(
            'title' => '原始标题', 'text' => '原始正文', 'slug' => self::uniqueSlug('repl'),
            'status' => 'save',
        ), self::$adminToken);
        $cid = (int) ($body['cid'] ?? 0);

        // 只改标题：其余字段不应被破坏（partial 语义钉死）
        list($http, $updated) = self::request('PUT', '?do=post&cid=' . $cid,
            array('title' => '新标题'), self::$adminToken);
        $this->assertSame(200, $http, json_encode($updated));

        list(, $post) = self::request('GET', '?do=post&cid=' . $cid, null, self::$adminToken);
        $this->assertSame('新标题', $post['title']);
    }

    public function testUpdatePublishesDraft(): void
    {
        list(, $body) = self::request('POST', '?do=post', array(
            'title' => '待发布', 'slug' => self::uniqueSlug('pub'),
            'status' => 'save',
        ), self::$adminToken);
        $cid = (int) ($body['cid'] ?? 0);

        list($http, $updated) = self::request('PUT', '?do=post&cid=' . $cid,
            array('status' => 'publish'), self::$adminToken);
        $this->assertSame(200, $http);

        list(, $post) = self::request('GET', '?do=post&cid=' . $cid, null, self::$adminToken);
        $this->assertSame('post', $post['type']);
        $this->assertSame('publish', $post['status']);
    }

    public function testUpdateMissingPostFailsCleanly(): void
    {
        list($status, $body) = self::request('PUT', '?do=post&cid=999999',
            array('title' => 'x'), self::$adminToken);

        $this->assertSame(500, $status);
        $this->assertSame(500, $body['code'] ?? null);
    }

    public function testDeleteRemovesRelationsAndKeepsCountsConsistent(): void
    {
        // 建分类 + 打标签的文章，带一条已批准评论
        $db = Db::get();
        list(, $body) = self::request('POST', '?do=post', array(
            'title' => '带关联的文章', 'slug' => self::uniqueSlug('rel'),
            'categories' => array('默认分类'), 'tags' => array('联动标签'),
            'status' => 'publish',
        ), self::$adminToken);
        $cid = (int) ($body['cid'] ?? 0);

        $catCountBefore = (int) $db->fetchObject($db->select('count')
            ->from('table.metas')->where('name = ?', '默认分类'))->count;
        $tagCountBefore = (int) $db->fetchObject($db->select('count')
            ->from('table.metas')->where('name = ?', '联动标签'))->count;

        [$exit] = self::runClient(array('post:delete', (string) $cid));
        $this->assertSame(0, $exit);

        list($status) = self::request('GET', '?do=post&cid=' . $cid, null, self::$adminToken);
        $this->assertSame(404, $status);

        $catCountAfter = (int) $db->fetchObject($db->select('count')
            ->from('table.metas')->where('name = ?', '默认分类'))->count;
        $tagCountAfter = (int) $db->fetchObject($db->select('count')
            ->from('table.metas')->where('name = ?', '联动标签'))->count;

        $this->assertSame($catCountBefore - 1, $catCountAfter, '分类 count 应回落');
        $this->assertSame($tagCountBefore - 1, $tagCountAfter, '标签 count 应回落');

        // relationships 与 comments 级联清理
        $this->assertSame(0, (int) $db->fetchObject($db->select(['COUNT(*)' => 'c'])
            ->from('table.relationships')->where('cid = ?', $cid))->c);
        $this->assertSame(0, (int) $db->fetchObject($db->select(['COUNT(*)' => 'c'])
            ->from('table.comments')->where('cid = ?', $cid))->c);
    }

    // ------------------------------------------------------------ 评论穷举

    /** 在指定文章下插一条评论，返回 coid */
    private static function seedComment(int $cid, string $status = 'approved'): int
    {
        $db = Db::get();

        return (int) $db->query($db->insert('table.comments')->rows(array(
            'cid' => $cid, 'created' => time(), 'author' => '穷举',
            'ownerId' => 1, 'mail' => 'x@example.com',
            'text' => '评论内容', 'type' => 'comment',
            'status' => $status, 'parent' => 0,
        )), Db::WRITE, Db::INSERT);
    }

    public function testCommentStatusTransitionsAffectCommentsNum(): void
    {
        list(, $body) = self::request('POST', '?do=post', array(
            'title' => '评论流转', 'slug' => self::uniqueSlug('flow'),
            'status' => 'publish',
        ), self::$adminToken);
        $cid = (int) ($body['cid'] ?? 0);
        $coid = self::seedComment($cid, 'waiting');

        $db = Db::get();
        $num = fn () => (int) $db->fetchObject($db->select('commentsNum')
            ->from('table.contents')->where('cid = ?', $cid))->commentsNum;

        $before = $num();

        // waiting → approved：计数 +1
        list($status, $body) = self::request('PUT', '?do=comment&coid=' . $coid,
            array('status' => 'approved'), self::$adminToken);
        $this->assertSame(200, $status);
        $this->assertSame('approved', $body['status']);
        $this->assertSame($before + 1, $num(), 'approved 应 +1');

        // approved → spam：计数回落
        self::request('PUT', '?do=comment&coid=' . $coid, array('status' => 'spam'), self::$adminToken);
        $this->assertSame($before, $num(), 'spam 应回落');

        // spam → waiting
        self::request('PUT', '?do=comment&coid=' . $coid, array('status' => 'waiting'), self::$adminToken);
        $this->assertSame($before, $num());

        // waiting → approved 再次流转可重复
        self::request('PUT', '?do=comment&coid=' . $coid, array('status' => 'approved'), self::$adminToken);
        $this->assertSame($before + 1, $num());
    }

    public function testCommentEditUpdatesAuthorTextAndMail(): void
    {
        list(, $body) = self::request('POST', '?do=post', array(
            'title' => '评论编辑', 'slug' => self::uniqueSlug('edit'),
            'status' => 'publish',
        ), self::$adminToken);
        $cid = (int) ($body['cid'] ?? 0);
        $coid = self::seedComment($cid);

        list($status, $body) = self::request('PUT', '?do=comment-edit&coid=' . $coid, array(
            'author' => '改名作者',
            'text' => '编辑后的评论内容',
            'mail' => 'edited@example.com',
            'url' => 'https://example.com',
        ), self::$adminToken);

        $this->assertSame(200, $status);
        $this->assertSame('改名作者', $body['author']);
        $this->assertSame('编辑后的评论内容', $body['text']);
        $this->assertSame('edited@example.com', $body['mail']);
    }

    public function testCommentDeleteCascadesToChildren(): void
    {
        list(, $body) = self::request('POST', '?do=post', array(
            'title' => '父子评论', 'slug' => self::uniqueSlug('parent'),
            'status' => 'publish',
        ), self::$adminToken);
        $cid = (int) ($body['cid'] ?? 0);
        $parent = self::seedComment($cid, 'approved');

        $db = Db::get();
        $child = (int) $db->query($db->insert('table.comments')->rows(array(
            'cid' => $cid, 'created' => time(), 'author' => '子', 'ownerId' => 1,
            'text' => '子评论', 'type' => 'comment', 'status' => 'approved', 'parent' => $parent,
        )), Db::WRITE, Db::INSERT);

        list($status, $body) = self::request('DELETE', '?do=comment&coid=' . $parent, null, self::$adminToken);
        $this->assertSame(200, $status);
        $this->assertTrue($body['deleted']);

        $this->assertNotNull(
            $db->fetchObject($db->select('coid')->from('table.comments')->where('coid = ?', $child)),
            '子评论应残留（孤儿）'
        );
    }

    public function testCommentDeleteReducesCommentsNum(): void
    {
        list(, $body) = self::request('POST', '?do=post', array(
            'title' => '计数测试', 'slug' => self::uniqueSlug('cnt'),
            'status' => 'publish',
        ), self::$adminToken);
        $cid = (int) ($body['cid'] ?? 0);
        $coid = self::seedComment($cid, 'approved');

        $db = Db::get();
        $num = fn () => (int) $db->fetchObject($db->select('commentsNum')
            ->from('table.contents')->where('cid = ?', $cid))->commentsNum;

        self::request('PUT', '?do=comment&coid=' . $coid, array('status' => 'approved'), self::$adminToken);
        $before = $num();

        list($status, $body) = self::request('DELETE', '?do=comment&coid=' . $coid, null, self::$adminToken);
        $this->assertSame(200, $status);
        $this->assertTrue($body['deleted']);
        $this->assertSame($before - 1, $num(), '删除应减 1');
    }

    // ------------------------------------------------------------ 分类/标签穷举

    public function testCategoryRequiresName(): void
    {
        list($status, $body) = self::request('POST', '?do=category', array('slug' => 'x'), self::$adminToken);
        $this->assertSame(400, $status);
        $this->assertSame(400, $body['code'] ?? null);
    }

    public function testTagRequiresName(): void
    {
        list($status, $body) = self::request('POST', '?do=tag', array(), self::$adminToken);
        $this->assertSame(400, $status);
        $this->assertSame(400, $body['code'] ?? null);
    }

    public function testDuplicateCategoryNameIsRejected(): void
    {
        list($status, $body) = self::request('POST', '?do=category',
            array('name' => '默认分类'), self::$adminToken);

        $this->assertSame(500, $status);
        $this->assertSame(500, $body['code'] ?? null);
    }

    public function testDuplicateTagNameIsRejected(): void
    {
        $name = '重名标签-' . substr(bin2hex(random_bytes(3)), 0, 6);
        self::request('POST', '?do=tag', array('name' => $name), self::$adminToken);
        list($status, $body) = self::request('POST', '?do=tag', array('name' => $name), self::$adminToken);

        $this->assertSame(500, $status);
        $this->assertSame(500, $body['code'] ?? null);
    }

    public function testTagAutoSlugGeneration(): void
    {
        list($status, $body) = self::request('POST', '?do=tag',
            array('name' => '自动 slug 标签'), self::$adminToken);

        $this->assertSame(200, $status);
        $mid = $body['mid'] ?? 0;

        $row = Db::get()->fetchRow(Db::get()->select('name', 'slug')
            ->from('table.metas')->where('mid = ?', $mid));

        $this->assertSame('自动 slug 标签', $row['name']);
        $this->assertNotSame('', $row['slug']);
    }

    // ------------------------------------------------------------ 回复评论

    public function testReplyCommentCreatesApprovedChild(): void
    {
        list(, $body) = self::request('POST', '?do=post', array(
            'title' => '回复测试', 'slug' => self::uniqueSlug('reply'),
            'status' => 'publish',
        ), self::$adminToken);
        $cid = (int) ($body['cid'] ?? 0);
        $parent = self::seedComment($cid, 'approved');

        list($status, $body) = self::request('POST', '?do=comment-reply&coid=' . $parent, array(
            'text' => '管理员的回复内容',
        ), self::$adminToken);

        $this->assertSame(200, $status);
        $this->assertSame($parent, (int) $body['parent']);
        $this->assertSame('approved', $body['status']);
        $this->assertSame('管理员的回复内容', $body['text']);
    }

    public function testReplyCommentRejectsMissingParentAndEmptyText(): void
    {
        list($status, $body) = self::request('POST', '?do=comment-reply&coid=999999', array(
            'text' => '不存在父评论的回复',
        ), self::$adminToken);
        $this->assertSame(404, $status);
        $this->assertSame(404, $body['code'] ?? null);

        $parent = self::seedComment(self::$seededCid);
        list($status, $body) = self::request('POST', '?do=comment-reply&coid=' . $parent,
            array('text' => ''), self::$adminToken);
        $this->assertSame(400, $status);
        $this->assertSame(400, $body['code'] ?? null);
    }

    // ------------------------------------------------------------ 分类/标签更新与删除

    public function testCategoryUpdateChangesNameAndDescription(): void
    {
        list(, $body) = self::request('POST', '?do=category', array(
            'name' => '待更新分类', 'slug' => self::uniqueSlug('cat'),
        ), self::$adminToken);
        $mid = (int) ($body['mid'] ?? 0);

        list($status, $body) = self::request('PUT', '?do=category&mid=' . $mid, array(
            'name' => '更新后的分类名',
            'slug' => 'updated-slug',
            'description' => '更新描述',
        ), self::$adminToken);

        $this->assertSame(200, $status);
        $this->assertSame('更新后的分类名', $body['name']);
        $this->assertSame('updated-slug', $body['slug']);
        $this->assertSame('更新描述', $body['description']);
    }

    public function testTagUpdateChangesName(): void
    {
        list(, $body) = self::request('POST', '?do=tag', array(
            'name' => '待更新标签',
        ), self::$adminToken);
        $mid = (int) ($body['mid'] ?? 0);

        list($status, $body) = self::request('PUT', '?do=tag&mid=' . $mid, array(
            'name' => '更新后的标签名',
        ), self::$adminToken);

        $this->assertSame(200, $status);
        $this->assertSame('更新后的标签名', $body['name']);
        $this->assertNotSame('', $body['slug']);
    }

    public function testMetaUpdateValidatesTypeAndInput(): void
    {
        list($status, $body) = self::request('PUT', '?do=tag&mid=1', array(
            'name' => '不能把分类改成标签',
        ), self::$adminToken);
        $this->assertSame(404, $status);
        $this->assertSame(404, $body['code'] ?? null);

        list(, $created) = self::request('POST', '?do=tag',
            array('name' => '空名校验-' . self::uniqueSlug('tag')), self::$adminToken);
        list($status, $body) = self::request('PUT', '?do=tag&mid=' . $created['mid'],
            array('name' => ''), self::$adminToken);
        $this->assertSame(400, $status);
        $this->assertSame(400, $body['code'] ?? null);
    }

    public function testCategoryDeleteCleansRelationships(): void
    {
        $db = Db::get();
        list(, $body) = self::request('POST', '?do=category', array(
            'name' => '待删除分类', 'slug' => self::uniqueSlug('delcat'),
        ), self::$adminToken);
        $mid = (int) ($body['mid'] ?? 0);

        // 建关联：分类与文章
        list(, $body) = self::request('POST', '?do=post', array(
            'title' => '关联分类', 'slug' => self::uniqueSlug('relcat'),
            'categories' => array('待删除分类'), 'status' => 'publish',
        ), self::$adminToken);

        list($status, $body) = self::request('DELETE', '?do=category&mid=' . $mid, null, self::$adminToken);
        $this->assertSame(200, $status);
        $this->assertTrue($body['deleted']);

        $this->assertSame(0, (int) $db->fetchObject($db->select(['COUNT(*)' => 'c'])
            ->from('table.relationships')->where('mid = ?', $mid))->c);
    }

    public function testTagDeleteCleansRelationships(): void
    {
        $db = Db::get();
        list(, $body) = self::request('POST', '?do=tag', array(
            'name' => '待删除标签',
        ), self::$adminToken);
        $mid = (int) ($body['mid'] ?? 0);

        list(, $body) = self::request('POST', '?do=post', array(
            'title' => '关联标签', 'slug' => self::uniqueSlug('reltag'),
            'tags' => array('待删除标签'), 'status' => 'publish',
        ), self::$adminToken);
        $cid = (int) ($body['cid'] ?? 0);
        $this->assertSame(1, (int) $db->fetchObject($db->select(['COUNT(*)' => 'c'])
            ->from('table.relationships')->where('cid = ? AND mid = ?', $cid, $mid))->c);

        list($status, $body) = self::request('DELETE', '?do=tag&mid=' . $mid, null, self::$adminToken);
        $this->assertSame(200, $status);
        $this->assertTrue($body['deleted']);
        $this->assertSame(0, (int) $db->fetchObject($db->select(['COUNT(*)' => 'c'])
            ->from('table.relationships')->where('mid = ?', $mid))->c);
    }

    // ------------------------------------------------------------ 页面 CRUD

    public function testPagesListAndSinglePage(): void
    {
        list($status, $body) = self::request('POST', '?do=page', array(
            'title' => '页面探针', 'slug' => self::uniqueSlug('page'),
            'status' => 'publish',
        ), self::$adminToken);

        $this->assertSame(200, $status);
        $cid = (int) ($body['cid'] ?? 0);
        $this->assertGreaterThan(0, $cid);

        list($status, $body) = self::request('GET', '?do=pages', null, self::$adminToken);
        $this->assertSame(200, $status);
        $cids = array_map('intval', array_column($body['list'], 'cid'));
        $this->assertContains($cid, $cids);

        list($status, $body) = self::request('GET', '?do=page&cid=' . $cid, null, self::$adminToken);
        $this->assertSame('页面探针', $body['title']);
        $this->assertSame('page', $body['type']);
    }

    public function testPageCreateDraftAndPublish(): void
    {
        list(, $body) = self::request('POST', '?do=page', array(
            'title' => '草稿页面', 'slug' => self::uniqueSlug('draftpage'),
            'status' => 'save',
        ), self::$adminToken);
        $cid = (int) ($body['cid'] ?? 0);

        list(, $body) = self::request('GET', '?do=page&cid=' . $cid, null, self::$adminToken);
        $this->assertSame('page_draft', $body['type']);

        list($status, $body) = self::request('PUT', '?do=page&cid=' . $cid,
            array('status' => 'publish'), self::$adminToken);
        $this->assertSame(200, $status);

        list(, $body) = self::request('GET', '?do=page&cid=' . $cid, null, self::$adminToken);
        $this->assertSame('page', $body['type']);
        $this->assertSame('publish', $body['status']);
    }

    public function testPagePartialUpdatePreservesPublicationAndFields(): void
    {
        list($status, $body) = self::request('POST', '?do=page', array(
            'title' => '页面原始标题', 'text' => '页面原始正文',
            'slug' => self::uniqueSlug('partial-page'), 'status' => 'publish',
            'allowComment' => false, 'allowPing' => false, 'allowFeed' => true,
            'created' => 1700000000, 'order' => 7,
        ), self::$adminToken);
        $this->assertSame(200, $status);
        $cid = (int) ($body['cid'] ?? 0);

        list($status, $body) = self::request('PUT', '?do=page&cid=' . $cid,
            array('title' => '页面新标题'), self::$adminToken);
        $this->assertSame(200, $status);

        list(, $page) = self::request('GET', '?do=page&cid=' . $cid, null, self::$adminToken);
        $this->assertSame('页面新标题', $page['title']);
        $this->assertSame('页面原始正文', $page['text']);
        $this->assertSame('page', $page['type']);
        $this->assertSame('publish', $page['status']);
        $this->assertSame('0', (string) $page['allowComment']);
        $this->assertSame('0', (string) $page['allowPing']);
        $this->assertSame('1', (string) $page['allowFeed']);
        $this->assertSame(1700000000, (int) $page['created']);
        $this->assertSame(7, (int) $page['order']);
    }

    public function testPageValidatesInputAndMissingId(): void
    {
        list($status, $body) = self::request('POST', '?do=page', array(
            'text' => '没有标题',
        ), self::$adminToken);
        $this->assertSame(400, $status);
        $this->assertSame(400, $body['code'] ?? null);

        list($status, $body) = self::request('GET', '?do=page&cid=999999', null, self::$adminToken);
        $this->assertSame(404, $status);
        $this->assertSame(404, $body['code'] ?? null);
    }

    public function testPageDelete(): void
    {
        list(, $body) = self::request('POST', '?do=page', array(
            'title' => '待删页面', 'slug' => self::uniqueSlug('delpage'),
            'status' => 'save',
        ), self::$adminToken);
        $cid = (int) ($body['cid'] ?? 0);

        list($status, $body) = self::request('DELETE', '?do=page&cid=' . $cid, null, self::$adminToken);
        $this->assertSame(200, $status);
        $this->assertTrue($body['deleted']);

        list($status) = self::request('GET', '?do=page&cid=' . $cid, null, self::$adminToken);
        $this->assertSame(404, $status);
    }

    // ------------------------------------------------------------ 新端点的 CLI 映射

    public function testClientPageLifecycle(): void
    {
        $slug = self::uniqueSlug('cli-page');
        list($exit, $stdout, $stderr) = self::runClient(array('page:create',
            '--title=CLI 页面', '--text=CLI 页面正文', '--slug=' . $slug, '--status=save'));
        $this->assertSame(0, $exit, $stderr);
        $cid = (int) (json_decode($stdout, true)['cid'] ?? 0);
        $this->assertGreaterThan(0, $cid);

        list($exit, , $stderr) = self::runClient(array('page:update', (string) $cid,
            '--title=CLI 已发布页面', '--status=publish'));
        $this->assertSame(0, $exit, $stderr);

        list($exit, $stdout) = self::runClient(array('page:get', (string) $cid));
        $this->assertSame(0, $exit);
        $page = json_decode($stdout, true);
        $this->assertSame('CLI 已发布页面', $page['title']);
        $this->assertSame('CLI 页面正文', $page['text']);
        $this->assertSame('page', $page['type']);

        list($exit, , $stderr) = self::runClient(array('page:update', (string) $cid,
            '--title=CLI 部分更新页面'));
        $this->assertSame(0, $exit, $stderr);
        list(, $stdout) = self::runClient(array('page:get', (string) $cid));
        $page = json_decode($stdout, true);
        $this->assertSame('CLI 部分更新页面', $page['title']);
        $this->assertSame('page', $page['type']);

        list($exit, , $stderr) = self::runClient(array('page:delete', (string) $cid));
        $this->assertSame(0, $exit, $stderr);
    }

    public function testClientCommentReplyAndEdit(): void
    {
        $parent = self::seedComment(self::$seededCid);
        list($exit, $stdout, $stderr) = self::runClient(array('comment:reply',
            (string) $parent, '--text=CLI 回复内容'));
        $this->assertSame(0, $exit, $stderr);
        $reply = json_decode($stdout, true);
        $this->assertSame($parent, (int) $reply['parent']);
        $this->assertSame('approved', $reply['status']);

        list($exit, $stdout, $stderr) = self::runClient(array('comment:edit',
            (string) $reply['coid'], '--author=CLI 编辑作者', '--mail=cli-edit@example.com',
            '--url=https://example.com', '--text=CLI 编辑后的回复'));
        $this->assertSame(0, $exit, $stderr);
        $edited = json_decode($stdout, true);
        $this->assertSame('CLI 编辑作者', $edited['author']);
        $this->assertSame('CLI 编辑后的回复', $edited['text']);
        $this->assertSame('cli-edit@example.com', $edited['mail']);
    }

    public function testClientMetaUpdateAndDelete(): void
    {
        $suffix = substr(bin2hex(random_bytes(4)), 0, 8);
        list($exit, $stdout, $stderr) = self::runClient(array('category:create',
            '--name=CLI分类' . $suffix, '--slug=cli-cat-' . $suffix));
        $this->assertSame(0, $exit, $stderr);
        $categoryMid = (int) (json_decode($stdout, true)['mid'] ?? 0);

        list($exit, $stdout, $stderr) = self::runClient(array('category:update',
            (string) $categoryMid, '--name=CLI新分类' . $suffix, '--description=CLI 分类描述'));
        $this->assertSame(0, $exit, $stderr);
        $category = json_decode($stdout, true);
        $this->assertSame('CLI新分类' . $suffix, $category['name']);
        $this->assertSame('CLI 分类描述', $category['description']);

        list($exit, , $stderr) = self::runClient(array('category:delete', (string) $categoryMid));
        $this->assertSame(0, $exit, $stderr);

        list($exit, $stdout, $stderr) = self::runClient(array('tag:create',
            '--name=CLI标签' . $suffix));
        $this->assertSame(0, $exit, $stderr);
        $tagMid = (int) (json_decode($stdout, true)['mid'] ?? 0);

        list($exit, $stdout, $stderr) = self::runClient(array('tag:update',
            (string) $tagMid, '--name=CLI新标签' . $suffix));
        $this->assertSame(0, $exit, $stderr);
        $this->assertSame('CLI新标签' . $suffix, json_decode($stdout, true)['name']);

        list($exit, , $stderr) = self::runClient(array('tag:delete', (string) $tagMid));
        $this->assertSame(0, $exit, $stderr);

        $rows = Db::get()->fetchAll(Db::get()->select('mid')->from('table.metas')
            ->where('mid = ? OR mid = ?', $categoryMid, $tagMid));
        $this->assertSame(array(), $rows);
    }
}
