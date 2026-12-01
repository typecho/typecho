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

    /**
     * @dataProvider cacheModeProvider
     */
    public function testMissingCatalogFallsBackWithoutDiagnostics(bool $cache): void
    {
        $file = sys_get_temp_dir() . '/typecho-missing-' . bin2hex(random_bytes(6)) . '.mo';
        $errors = [];
        set_error_handler(function (int $errno, string $message) use (&$errors): bool {
            $errors[] = $message;
            return true;
        });

        try {
            $getText = new GetText($file, $cache);
            $this->assertNotSame(0, $getText->error);
            $this->assertSame('source', $getText->translate('source', $num));
            $this->assertSame(-1, $num);
            $this->assertSame('sources', $getText->ngettext('source', 'sources', 0, $num));
            $this->assertSame(-1, $num);
            unset($getText);
        } finally {
            restore_error_handler();
        }

        $this->assertSame([], $errors);
    }

    /**
     * @dataProvider malformedCatalogProvider
     */
    public function testMalformedCatalogsFallBackWithoutDiagnostics(string $contents, bool $cache): void
    {
        $file = tempnam(sys_get_temp_dir(), 'typecho-mo-bad-');
        $this->files[] = $file;
        file_put_contents($file, $contents);
        $errors = [];
        set_error_handler(function (int $errno, string $message) use (&$errors): bool {
            $errors[] = $message;
            return true;
        });

        try {
            $getText = new GetText($file, $cache);
            $this->assertSame('alpha', $getText->translate('alpha', $num));
            $this->assertSame(-1, $num);
            $this->assertSame('source', $getText->ngettext('source', 'sources', 1, $num));
            $this->assertSame(-1, $num);
            $this->assertNotSame(0, $getText->error);
            unset($getText);
        } finally {
            restore_error_handler();
        }

        $this->assertSame([], $errors);
    }

    public static function malformedCatalogProvider(): array
    {
        $valid = MoBuilder::build(['alpha' => 'A_ALPHA']);
        $badOriginalOffset = substr_replace($valid, pack('V', PHP_INT_MAX), 12, 4);
        $badTranslationOffset = substr_replace($valid, pack('V', PHP_INT_MAX), 16, 4);
        $hugeCount = substr_replace($valid, pack('V', PHP_INT_MAX), 8, 4);
        $hugeString = substr_replace($valid, pack('V', PHP_INT_MAX), 28, 4);
        $contents = [
            'empty' => '',
            'bad magic' => 'not an mo file',
            'partial magic' => "\xde",
            'truncated fixed header' => pack('V', 0x950412de) . pack('V', 0),
            'truncated tables' => substr($valid, 0, 32),
            'original table beyond EOF' => $badOriginalOffset,
            'translation table beyond EOF' => $badTranslationOffset,
            'excessive entry count' => $hugeCount,
            'original string beyond EOF' => $hugeString,
            'truncated string data' => substr($valid, 0, -2),
        ];
        $cases = [];

        foreach ($contents as $name => $value) {
            foreach ([true, false] as $cache) {
                $cases[$name . ', cache=' . ($cache ? 'on' : 'off')] = [$value, $cache];
            }
        }

        return $cases;
    }

    /**
     * @dataProvider cacheModeProvider
     */
    public function testValidBigEndianAndEmptyCatalogs(bool $cache): void
    {
        $bigEndian = MoBuilder::write(['alpha' => 'A_ALPHA'], '', true);
        $empty = MoBuilder::write([]);
        $headerOnly = MoBuilder::write([], "Content-Type: text/plain; charset=UTF-8\n");
        $this->files[] = $bigEndian;
        $this->files[] = $empty;
        $this->files[] = $headerOnly;

        $getText = new GetText($bigEndian, $cache);
        $this->assertSame(0, $getText->error);
        $this->assertSame('A_ALPHA', $getText->translate('alpha', $num));

        $getText = new GetText($empty, $cache);
        $this->assertSame(0, $getText->error);
        $this->assertSame('missing', $getText->translate('missing', $num));
        $this->assertSame(-1, $num);

        $getText = new GetText($headerOnly, $cache);
        $this->assertSame(0, $getText->error);
        $this->assertSame('missing', $getText->translate('missing', $num));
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
