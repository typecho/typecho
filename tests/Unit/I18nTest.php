<?php
use PHPUnit\Framework\TestCase;
use Typecho\I18n;

require_once __DIR__ . '/../Support/MoBuilder.php';

final class I18nTest extends TestCase
{
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testMissingCatalogUsesSameSingularFallbackAsGetText(): void
    {
        $this->assertSame('items', I18n::ngettext('item', 'items', 0));
        $this->assertSame('item', I18n::ngettext('item', 'items', 1));
        $this->assertSame('items', I18n::ngettext('item', 'items', 2));
        $this->assertSame('items', I18n::ngettext('item', 'items', -1));
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testAddLangIsSafeWithoutInitializationOrWithMissingFiles(): void
    {
        I18n::addLang('/path/which/does/not/exist.mo');
        $this->assertSame('source', I18n::translate('source'));

        $file = MoBuilder::write(['alpha' => 'A_ALPHA']);
        $this->files[] = $file;
        I18n::setLang($file);
        $this->assertSame('A_ALPHA', I18n::translate('alpha'));
        I18n::addLang('/path/which/does/not/exist.mo');
        $this->assertSame('A_ALPHA', I18n::translate('alpha'));
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testPluginCatalogCanStillUseAnAbsolutePath(): void
    {
        $base = MoBuilder::write(['alpha' => 'A_ALPHA']);
        $plugin = MoBuilder::write(['plugin' => 'PLUGIN_TRANSLATION']);
        $this->files[] = $base;
        $this->files[] = $plugin;

        I18n::setLang($base);
        $this->assertSame('A_ALPHA', I18n::translate('alpha'));
        I18n::addLang($plugin);
        $this->assertSame('PLUGIN_TRANSLATION', I18n::translate('plugin'));
    }
}
