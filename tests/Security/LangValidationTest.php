<?php
use Typecho\Config;
use Typecho\I18n;
use Typecho\Plugin;
use Typecho\Request;
use Typecho\Widget;
use Widget\Init;
use Widget\Options;
use Widget\Options\General;

require_once __DIR__ . '/../Support/MoBuilder.php';

final class LangValidationTest extends SqliteTestCase
{
    private array $server;
    private array $directories = [];

    protected function setUp(): void
    {
        parent::setUp();
        Widget::destroy();
        Plugin::init([]);

        $this->server = $_SERVER;
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['HTTP_HOST'] = 'example.com';
        $_SERVER['SCRIPT_NAME'] = '/index.php';
        $_SERVER['REQUEST_URI'] = '/';
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';

        $this->seedOptions('zh_CN');
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->server;
        Widget::destroy();
        Plugin::init([]);

        foreach ($this->directories as $directory) {
            $this->removeDirectory($directory);
        }

        parent::tearDown();
    }

    public function testCoreLanguageIdentifierValidation(): void
    {
        $directory = $this->languageDirectory();
        file_put_contents($directory . '/en_US.mo', MoBuilder::build(['lang' => 'English']));
        file_put_contents($directory . '/ca@valencia.mo', MoBuilder::build(['lang' => 'Catalan']));

        $this->assertTrue(General::isValidLang('zh_CN', $directory));
        $this->assertTrue(General::isValidLang('en_US', $directory));
        $this->assertTrue(General::isValidLang('ca@valencia', $directory));

        foreach (['', '../en_US', '..\\en_US', '/tmp/en_US', 'en_US.mo', 'en-US ',
            'unknown', '.', '..', "en_US\0", 'fr'] as $lang) {
            $this->assertFalse(General::isValidLang($lang, $directory), $lang);
        }
    }

    public function testSingleLanguageFormStillValidatesSubmittedLanguage(): void
    {
        $form = General::alloc()->form();
        $this->assertNotNull($form->getInput('lang'));

        $errors = $this->validateForm($form, '../en_US');
        $this->assertArrayHasKey('lang', $errors);

        $errors = $this->validateForm($form, 'zh_CN');
        $this->assertSame([], $errors);
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testInitRejectsStoredTraversalInsteadOfLoadingOutsideCatalog(): void
    {
        $base = $this->languageDirectory();
        $directory = $base . '/langs';
        mkdir($directory);
        file_put_contents($base . '/outside.mo', MoBuilder::build(['source' => 'OUTSIDE']));
        define('__TYPECHO_LANG_DIR__', $directory);
        define('__TYPECHO_DEBUG__', true);
        define('__TYPECHO_ROOT_URL__', 'http://example.com');
        $this->setOption('lang', '../outside');

        Init::alloc();

        $this->assertNull(I18n::getLang());
        $this->assertSame('source', I18n::translate('source'));
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testInitAcceptsAValidCustomLanguageDirectory(): void
    {
        $directory = $this->languageDirectory();
        file_put_contents($directory . '/en_US.mo', MoBuilder::build(['source' => 'TRANSLATED']));
        define('__TYPECHO_LANG_DIR__', $directory);
        define('__TYPECHO_DEBUG__', true);
        define('__TYPECHO_ROOT_URL__', 'http://example.com');
        $this->setOption('lang', 'en_US');

        Init::alloc();

        $this->assertSame($directory . '/en_US.mo', I18n::getLang());
        $this->assertSame('TRANSLATED', I18n::translate('source'));
    }

    public function testInstallerValidatesEveryLanguageSourceInIsolatedProcess(): void
    {
        $directory = $this->languageDirectory();
        file_put_contents($directory . '/en_US.mo', MoBuilder::build(['lang' => 'English']));

        foreach ([
            'valid server' => ['server', 'en_US', 'en_US'],
            'server traversal' => ['server', '../en_US', 'zh_CN'],
            'request traversal' => ['request', '../en_US', 'zh_CN'],
            'cookie traversal' => ['cookie', '../en_US', 'zh_CN'],
            'unknown cookie' => ['cookie', 'unknown', 'zh_CN'],
        ] as $name => $case) {
            [$source, $value, $expected] = $case;
            $result = $this->runInstaller($source, $value, $directory);
            $this->assertSame($expected, $result['lang'], $name);
        }

        $result = $this->runInstaller('request', '../en_US', $directory);
        $this->assertArrayNotHasKey('lang', $result['cookies'], 'Hostile request must not be persisted');
    }

    private function validateForm($form, string $lang): array
    {
        $request = Request::getInstance();
        $request->beginSandbox(new Config([
            'title' => 'Test site',
            'siteUrl' => 'http://example.com',
            'description' => '',
            'keywords' => '',
            'allowRegister' => '0',
            'allowXmlRpc' => '2',
            'lang' => $lang,
            'timezone' => '0',
            'attachmentTypes' => [],
        ]));

        try {
            return $form->validate();
        } finally {
            $request->endSandbox();
        }
    }

    private function seedOptions(string $lang): void
    {
        foreach ([
            'theme' => 'default',
            'plugins' => 'a:0:{}',
            'secret' => 'lang-test-secret',
            'title' => 'Test site',
            'description' => '',
            'keywords' => '',
            'allowRegister' => 0,
            'allowXmlRpc' => 2,
            'lang' => $lang,
            'timezone' => 0,
            'attachmentTypes' => '',
            'siteUrl' => 'http://example.com',
            'rootUrl' => 'http://example.com',
            'rewrite' => 0,
            'installed' => 0,
            'charset' => 'UTF-8',
            'contentType' => 'text/html',
            'routingTable' => json_encode([]),
        ] as $name => $value) {
            $this->db->query($this->db->insert('table.options')
                ->rows(['name' => $name, 'user' => 0, 'value' => $value]));
        }
    }

    private function setOption(string $name, string $value): void
    {
        $this->db->query($this->db->update('table.options')
            ->rows(['value' => $value])->where('name = ?', $name));
    }

    private function languageDirectory(): string
    {
        $directory = sys_get_temp_dir() . '/typecho-lang-' . bin2hex(random_bytes(6));
        mkdir($directory, 0777, true);
        $this->directories[] = $directory;
        return $directory;
    }

    private function runInstaller(string $source, string $value, string $langDirectory): array
    {
        $base = $this->languageDirectory();
        $docroot = $base . '/site';
        mkdir($docroot);
        mkdir($docroot . '/usr');
        copy(__TYPECHO_ROOT_DIR__ . '/install.php', $docroot . '/install.php');
        symlink(__TYPECHO_ROOT_DIR__ . '/var', $docroot . '/var');
        $result = $base . '/result.json';
        $runner = dirname(__DIR__, 2) . '/tests/fixtures/i18n/install-lang.php';

        $process = proc_open([
            PHP_BINARY,
            $runner,
            $docroot,
            $langDirectory,
            $result,
            $source,
            $value,
        ], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $base);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        $this->assertFileExists($result, $stdout . $stderr);
        $decoded = json_decode((string) file_get_contents($result), true);
        $this->assertIsArray($decoded, $stdout . $stderr);
        return $decoded;
    }

    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }

        foreach (scandir($directory) ?: [] as $entry) {
            if ('.' === $entry || '..' === $entry) {
                continue;
            }

            $path = $directory . '/' . $entry;
            if (is_dir($path) && !is_link($path)) {
                $this->removeDirectory($path);
            } else {
                @unlink($path);
            }
        }

        @rmdir($directory);
    }
}
