<?php
use PHPUnit\Framework\TestCase;
use Typecho\I18n\GetText;

require_once __DIR__ . '/../Support/MoBuilder.php';

final class I18nPluralTest extends TestCase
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
    public function testPluralMetadataCannotExecuteCodeInEitherCacheMode(): void
    {
        $sentinel = sys_get_temp_dir() . '/tc_rce_' . bin2hex(random_bytes(6));
        $this->files[] = $sentinel;
        $header = "Content-Type: text/plain; charset=UTF-8\n"
            . "Plural-Forms: nplurals=2; plural=n==1?0:1; touch('{$sentinel}');//\n";
        $file = MoBuilder::write(['x' . chr(0) . 'xs' => 'Y' . chr(0) . 'Z'], $header);
        $this->files[] = $file;

        foreach ([true, false] as $cache) {
            $getText = new GetText($file, $cache);

            $this->assertSame('Z', $getText->ngettext('x', 'xs', 3, $num));
            $this->assertFileDoesNotExist($sentinel);
            unset($getText);
        }
    }

    /**
     * @dataProvider malformedHeaderProvider
     */
    public function testMalformedPluralMetadataFallsBackWithoutDiagnostics(string $expression): void
    {
        $file = MoBuilder::write(
            ['x' . chr(0) . 'xs' => 'Y' . chr(0) . 'Z'],
            'Plural-Forms: nplurals=2; plural=' . $expression . ";\n"
        );
        $this->files[] = $file;

        foreach ([true, false] as $cache) {
            $getText = new GetText($file, $cache);

            $this->assertSame('Z', $getText->ngettext('x', 'xs', 3, $num));
            $this->assertSame('Y', $getText->ngettext('x', 'xs', 1, $num));
            unset($getText);
        }
    }

    public static function malformedHeaderProvider(): array
    {
        return [
            'invalid tokens' => ['@@@BROKEN@@@'],
            'division by zero' => ['1 / 0'],
            'unbalanced conditional' => ['n == 1 ? 0'],
        ];
    }
}
