<?php
use Typecho\Config;
use Typecho\Db\Query;
use Typecho\Plugin;
use Typecho\Request;
use Typecho\Response;
use Typecho\Router;
use Typecho\Widget;
use Widget\Archive;
use Widget\Options;

/** Search keywords must go through the search filter, not the Location-header URL filter. */
final class ArchiveSearchTest extends SqliteTestCase
{
    private array $server;

    protected function setUp(): void
    {
        parent::setUp();
        Widget::destroy();
        Plugin::init([]);
        Router::setRoutes([
            'search' => ['url' => '/search/[keywords]/', 'widget' => 'Widget\Archive', 'action' => 'render'],
        ]);

        foreach ([
            'theme' => 'default',
            'pageSize' => 20,
            'plugins' => 'a:0:{}',
            'secret' => 'search-test-secret',
            'siteUrl' => 'http://example.com',
            'index' => 'http://example.com/index.php',
            'feedUrl' => 'http://example.com/feed',
            'feedRssUrl' => 'http://example.com/feed/rss',
            'feedAtomUrl' => 'http://example.com/feed/atom',
            'rewrite' => 0,
        ] as $name => $value) {
            $this->db->query($this->db->insert('table.options')
                ->rows(['name' => $name, 'user' => 0, 'value' => $value]));
        }
        Options::alloc();

        $this->server = $_SERVER;
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->server;
        Widget::destroy();
        Plugin::init([]);
        Router::setRoutes([]);
        parent::tearDown();
    }

    /**
     * @dataProvider keywordProvider
     */
    public function testKeywordsAndReverseRouteKeepSearchSemantics(string $input, string $expected): void
    {
        [$keywords, , $routeKeywords] = $this->search($input);

        $this->assertSame($expected, $keywords);
        $this->assertSame(urlencode($expected), $routeKeywords);
    }

    public static function keywordProvider(): array
    {
        return [
            'Chinese' => ['攻壳', '攻壳'],
            'Chinese punctuation' => ['《攻壳》', '攻壳'],
            'multiple words' => ['foo bar', 'foo bar'],
            'C plus plus' => ['C++', 'C'],
        ];
    }

    public function testChineseKeywordsFindMatchingPost(): void
    {
        $this->createPost('攻壳机动队与我', '中文正文');

        [$keywords, $rows] = $this->search('攻壳');

        $this->assertSame('攻壳', $keywords);
        $this->assertSame(['攻壳机动队与我'], array_column($rows, 'title'));
    }

    public function testMultipleWordsAreNotCollapsedBeforeQuerying(): void
    {
        $this->createPost('foo bar in a title', 'plain text');

        [$keywords, $rows] = $this->search('foo bar');

        $this->assertSame('foo bar', $keywords);
        $this->assertSame(['foo bar in a title'], array_column($rows, 'title'));
    }

    private function createPost(string $title, string $text): void
    {
        $now = time();
        $this->db->query($this->db->insert('table.contents')->rows([
            'title' => $title,
            'slug' => strtolower(str_replace(' ', '-', $title)),
            'created' => $now,
            'modified' => $now,
            'text' => $text,
            'authorId' => 1,
            'type' => 'post',
            'status' => 'publish',
        ]));
    }

    /** Execute the production handler and return keywords, matching rows and reverse-route value. */
    private function search(string $keywords): array
    {
        $request = Request::getInstance();
        $archive = new Archive(
            new Widget\Request($request, new Config(['keywords' => $keywords])),
            new Widget\Response($request, Response::getInstance()),
            ['type' => 'search', 'checkPermalink' => false]
        );
        $select = $archive->select();

        $handle = function (Query $select) {
            $hasPushed = false;
            $this->searchHandle($select, $hasPushed);
        };
        $handle->call($archive, $select);

        $pageRow = (function () {
            return $this->pageRow;
        })->call($archive);

        return [
            $archive->getArchiveKeywords(),
            $this->db->fetchAll($select),
            $pageRow->getRouterParam('keywords'),
        ];
    }
}
