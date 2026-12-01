<?php
use PHPUnit\Framework\TestCase;
use Typecho\I18n\GetText;

require_once __DIR__ . '/../Support/MoBuilder.php';

final class GetTextTest extends TestCase
{
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }
    }

    /**
     * @dataProvider cacheModeProvider
     */
    public function testFrenchHeaderIsUsedInBothCacheModes(bool $cache): void
    {
        $getText = $this->getText(
            ['item' . chr(0) . 'items' => 'SINGULAR' . chr(0) . 'PLURAL'],
            "Content-Type: text/plain; charset=UTF-8\nPlural-Forms: nplurals=2; plural=n > 1;\n",
            $cache
        );

        $this->assertSame('SINGULAR', $getText->ngettext('item', 'items', 0, $num));
        $this->assertSame('SINGULAR', $getText->ngettext('item', 'items', 1, $num));
        $this->assertSame('PLURAL', $getText->ngettext('item', 'items', 2, $num));
    }

    /**
     * @dataProvider cacheModeProvider
     */
    public function testRussianNestedPluralRule(bool $cache): void
    {
        $header = "Plural-Forms: nplurals=3; plural=n%10==1 && n%100!=11 ? 0 : "
            . "n%10>=2 && n%10<=4 && (n%100<10 || n%100>=20) ? 1 : 2;\n";
        $getText = $this->getText([
            'item' . chr(0) . 'items' => 'ONE' . chr(0) . 'FEW' . chr(0) . 'MANY',
        ], $header, $cache);

        foreach ([1 => 'ONE', 2 => 'FEW', 5 => 'MANY', 11 => 'MANY', 21 => 'ONE'] as $number => $expected) {
            $this->assertSame($expected, $getText->ngettext('item', 'items', $number, $num));
        }
    }

    /**
     * @dataProvider headerProvider
     */
    public function testHeaderLayoutVariants(string $header, bool $cache): void
    {
        $getText = $this->getText([
            'item' . chr(0) . 'items' => 'SINGULAR' . chr(0) . 'PLURAL',
        ], $header, $cache);

        $this->assertSame('SINGULAR', $getText->ngettext('item', 'items', 0, $num));
        $this->assertSame('PLURAL', $getText->ngettext('item', 'items', 2, $num));
    }

    public static function headerProvider(): array
    {
        $variants = [
            'LF' => "Content-Type: text/plain; charset=UTF-8\nPlural-Forms: nplurals=2; plural=n > 1;\n",
            'CRLF' => "Content-Type: text/plain; charset=UTF-8\r\nPlural-Forms: nplurals=2; plural=n > 1;\r\n",
            'no final newline' => 'Plural-Forms: nplurals=2; plural=n > 1;',
            'case and horizontal whitespace' => "pLuRaL-FoRmS:\tnplurals=2; plural=n > 1;\n",
            'no space after colon' => "Plural-Forms:nplurals=2; plural=n > 1;\n",
        ];
        $cases = [];

        foreach ($variants as $name => $header) {
            foreach ([true, false] as $cache) {
                $cases[$name . ', cache=' . ($cache ? 'on' : 'off')] = [$header, $cache];
            }
        }

        return $cases;
    }

    /**
     * @dataProvider cacheModeProvider
     */
    public function testMissingHeaderUsesDefaultRule(bool $cache): void
    {
        $getText = $this->getText([
            'item' . chr(0) . 'items' => 'ONE' . chr(0) . 'MANY',
        ], '', $cache);

        $this->assertSame('MANY', $getText->ngettext('item', 'items', 0, $num));
        $this->assertSame('ONE', $getText->ngettext('item', 'items', 1, $num));
        $this->assertSame('MANY', $getText->ngettext('item', 'items', 2, $num));
    }

    /**
     * @dataProvider cacheModeProvider
     */
    public function testMissingSelectedTranslationFallsBackToSource(bool $cache): void
    {
        $getText = $this->getText([
            'item' . chr(0) . 'items' => 'ONLY',
        ], "Plural-Forms: nplurals=2; plural=n > 1;\n", $cache);

        $this->assertSame('ONLY', $getText->ngettext('item', 'items', 0, $num));
        $this->assertSame('items', $getText->ngettext('item', 'items', 2, $num));
    }

    /**
     * @dataProvider cacheModeProvider
     */
    public function testLookupStatusIsAssignedOnHitsAndMisses(bool $cache): void
    {
        $getText = $this->getText([
            'alpha' => 'A_ALPHA',
            'item' . chr(0) . 'items' => 'ONE' . chr(0) . 'MANY',
        ], '', $cache);

        $num = 99;
        $this->assertSame('A_ALPHA', $getText->translate('alpha', $num));
        $this->assertGreaterThanOrEqual(0, $num);

        $this->assertSame('missing', $getText->translate('missing', $num));
        $this->assertSame(-1, $num);

        $this->assertSame('MANY', $getText->ngettext('item', 'items', 2, $num));
        $this->assertGreaterThanOrEqual(0, $num);

        $this->assertSame('things', $getText->ngettext('thing', 'things', 2, $num));
        $this->assertSame(-1, $num);
    }

    public static function cacheModeProvider(): array
    {
        return [[true], [false]];
    }

    private function getText(array $map, string $header, bool $cache): GetText
    {
        $file = MoBuilder::write($map, $header);
        $this->files[] = $file;
        return new GetText($file, $cache);
    }
}
