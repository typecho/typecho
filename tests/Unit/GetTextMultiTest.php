<?php
use PHPUnit\Framework\TestCase;
use Typecho\I18n\GetTextMulti;

require_once __DIR__ . '/../Support/MoBuilder.php';

final class GetTextMultiTest extends TestCase
{
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }
    }

    public function testTranslationUsesFirstHitAndFallsThroughMisses(): void
    {
        $multi = $this->multi([
            ['alpha' => 'A_ALPHA', 'both' => 'A_BOTH'],
            ['beta' => 'B_BETA', 'both' => 'B_BOTH'],
            ['gamma' => 'C_GAMMA'],
        ]);

        $this->assertSame('A_ALPHA', $multi->translate('alpha'));
        $this->assertSame('B_BETA', $multi->translate('beta'));
        $this->assertSame('C_GAMMA', $multi->translate('gamma'));
        $this->assertSame('A_BOTH', $multi->translate('both'));
        $this->assertSame('missing', $multi->translate('missing'));
    }

    public function testEmptyTranslationIsAHit(): void
    {
        $multi = $this->multi([
            ['empty' => ''],
            ['empty' => 'SECOND'],
        ]);

        $this->assertSame('', $multi->translate('empty'));
    }

    public function testPluralUsesFirstHitAndFallsThroughMisses(): void
    {
        $header = "Plural-Forms: nplurals=2; plural=n == 1 ? 0 : 1;\n";
        $multi = $this->multi([
            [
                'yes' . chr(0) . 'yess' => 'OUI' . chr(0) . 'OUIS',
                'count' . chr(0) . 'counts' => 'ONE_A' . chr(0) . 'MANY_A',
            ],
            [
                'count' . chr(0) . 'counts' => 'ONE_B' . chr(0) . 'MANY_B',
                'other' . chr(0) . 'others' => 'OTHER_B' . chr(0) . 'OTHERS_B',
            ],
        ], $header);

        $this->assertSame('OUI', $multi->ngettext('yes', 'yess', 1));
        $this->assertSame('ONE_A', $multi->ngettext('count', 'counts', 1));
        $this->assertSame('MANY_A', $multi->ngettext('count', 'counts', 2));
        $this->assertSame('OTHERS_B', $multi->ngettext('other', 'others', 2));
        $this->assertSame('thing', $multi->ngettext('thing', 'things', 1));
        $this->assertSame('things', $multi->ngettext('thing', 'things', 0));
    }

    public function testBrokenCatalogsFallThroughAndNeverOverwriteHits(): void
    {
        $missing = sys_get_temp_dir() . '/typecho-missing-' . bin2hex(random_bytes(6)) . '.mo';
        $broken = tempnam(sys_get_temp_dir(), 'typecho-mo-broken-');
        $this->files[] = $broken;
        file_put_contents($broken, 'broken');
        $valid = MoBuilder::write(['alpha' => 'A_ALPHA']);
        $this->files[] = $valid;

        $multi = new GetTextMulti($missing);
        $multi->addFile($broken);
        $multi->addFile($valid);
        $this->assertSame('A_ALPHA', $multi->translate('alpha'));

        $multi = new GetTextMulti($valid);
        $multi->addFile($missing);
        $this->assertSame('A_ALPHA', $multi->translate('alpha'));
    }

    private function multi(array $maps, string $header = ''): GetTextMulti
    {
        $files = [];
        foreach ($maps as $map) {
            $file = MoBuilder::write($map, $header);
            $this->files[] = $file;
            $files[] = $file;
        }

        $multi = new GetTextMulti(array_shift($files));
        foreach ($files as $file) {
            $multi->addFile($file);
        }

        return $multi;
    }
}
