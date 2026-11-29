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
    private static int $seededCid = 0;
    private static int $seededWaitingCoid = 0;
    private static int $seededApprovedCoid = 0;

    public static function setUpBeforeClass(): void
    {
        if (!extension_loaded('curl') || !in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
            return;
        }

        $root = dirname(__DIR__, 2);
        self::$dbFile = tempnam(sys_get_temp_dir(), 'typecho-api-db-') . '.db';
        self::$docroot = sys_get_temp_dir() . '/typecho-api-docroot-' . bin2hex(random_bytes(4));
        mkdir(self::$docroot);

        // 1) isolated docroot: index.php + generated config pointing at the fixture db
        copy($root . '/index.php', self::$docroot . '/index.php');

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
            'secret' => Common::randString(32, true),
            'installed' => 1,
            'allowXmlRpc' => 2,
            'actionTable' => json_encode(['api' => '\TypechoPlugin\Api\Api']),
            'routingTable' => json_encode(self::defaultRouters()),
        ] as $name => $value) {
            $db->query($db->insert('table.options')
                ->rows(['name' => $name, 'user' => 0, 'value' => $value]), Db::WRITE);
        }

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
            foreach (glob(self::$docroot . '/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir(self::$docroot);
        }

        if (null !== self::$dbFile) {
            @unlink(self::$dbFile);
        }

        self::$serverProcess = null;
        self::$base = null;
        self::$docroot = null;
        self::$dbFile = null;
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
    private static function request(
        string $method,
        string $path,
        ?array $body = null,
        ?string $token = null,
        ?string $file = null
    ): array {
        /** @var Client $client */
        $client = Client::get();
        $client->setTimeout(5)->setOption(CURLOPT_PROXY, '')
            ->setHeader('Accept', 'application/json');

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

        $client->send(self::$base . '/action/api' . $path);

        $decoded = json_decode($client->getResponseBody(), true);

        return [$client->getResponseStatus(), $decoded, $client->getResponseHeader('location')];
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
}
