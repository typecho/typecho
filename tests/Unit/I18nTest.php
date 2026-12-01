<?php
use PHPUnit\Framework\TestCase;
use Typecho\I18n;

final class I18nTest extends TestCase
{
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
}
