<?php
use PHPUnit\Framework\TestCase;
use Typecho\I18n\PluralForms;

final class PluralFormsTest extends TestCase
{
    /**
     * @dataProvider languageRuleProvider
     */
    public function testLanguageRules(string $forms, int $number, int $expected): void
    {
        $this->assertSame($expected, PluralForms::evaluate($forms, $number));
    }

    public static function languageRuleProvider(): array
    {
        $english = 'nplurals=2; plural=n == 1 ? 0 : 1;';
        $french = 'nplurals=2; plural=n > 1;';
        $russian = 'nplurals=3; plural=n%10==1 && n%100!=11 ? 0 : '
            . 'n%10>=2 && n%10<=4 && (n%100<10 || n%100>=20) ? 1 : 2;';
        $arabic = 'nplurals=6; plural=n==0 ? 0 : n==1 ? 1 : n==2 ? 2 : '
            . 'n%100>=3 && n%100<=10 ? 3 : n%100>=11 ? 4 : 5;';

        return [
            'English zero' => [$english, 0, 1],
            'English one' => [$english, 1, 0],
            'English two' => [$english, 2, 1],
            'French zero' => [$french, 0, 0],
            'French one' => [$french, 1, 0],
            'French two' => [$french, 2, 1],
            'Russian one' => [$russian, 1, 0],
            'Russian few' => [$russian, 2, 1],
            'Russian many' => [$russian, 5, 2],
            'Russian eleven' => [$russian, 11, 2],
            'Russian twenty-one' => [$russian, 21, 0],
            'Russian one hundred eleven' => [$russian, 111, 2],
            'Arabic zero' => [$arabic, 0, 0],
            'Arabic one' => [$arabic, 1, 1],
            'Arabic two' => [$arabic, 2, 2],
            'Arabic few' => [$arabic, 3, 3],
            'Arabic eleven' => [$arabic, 11, 4],
            'Arabic one hundred' => [$arabic, 100, 5],
        ];
    }

    /**
     * @dataProvider expressionProvider
     */
    public function testExpressionSemantics(string $expression, int $number, int $expected): void
    {
        $forms = 'nplurals=16; plural=' . $expression . ';';
        $this->assertSame($expected, PluralForms::evaluate($forms, $number));
    }

    public static function expressionProvider(): array
    {
        return [
            'multiplication before addition' => ['1 + 2 * 3', 0, 7],
            'parentheses override precedence' => ['(1 + 2) * 3', 0, 9],
            'integer division' => ['5 / 2', 0, 2],
            'modulo' => ['5 % 2', 0, 1],
            'unary negation and clamping' => ['-n', -2, 2],
            'logical not' => ['!n', 0, 1],
            'and short-circuits division by zero' => ['n && 1 / n', 0, 0],
            'or short-circuits division by zero' => ['n || 1 / n', 2, 1],
            'conditional short-circuits division by zero' => ['1 ? 2 : 1 / 0', 0, 2],
            'nested conditional is right associative' => ['n == 0 ? 0 : n == 1 ? 1 : 2', 2, 2],
            'leading zeroes remain decimal' => ['010', 0, 10],
        ];
    }

    /**
     * @dataProvider invalidRuleProvider
     */
    public function testInvalidRulesAreRejected(string $forms): void
    {
        $this->assertNull(PluralForms::parse($forms));
    }

    public static function invalidRuleProvider(): array
    {
        return [
            'empty' => [''],
            'missing nplurals' => ['plural=n == 1 ? 0 : 1;'],
            'zero nplurals' => ['nplurals=0; plural=0;'],
            'missing plural' => ['nplurals=2;'],
            'unknown variable' => ['nplurals=2; plural=total;'],
            'assignment' => ['nplurals=2; plural=n=1;'],
            'function call' => ["nplurals=2; plural=n == 1 ? 0 : 1; touch('marker');//"],
            'string in expression' => ["nplurals=2; plural='n';"],
            'float' => ['nplurals=2; plural=1.5;'],
            'malformed expression' => ['nplurals=2; plural=@@@BROKEN@@@;'],
            'unbalanced parentheses' => ['nplurals=2; plural=(n == 1;'],
            'trailing tokens' => ['nplurals=2; plural=0; plural=1;'],
            'comment' => ['nplurals=2; plural=0; // comment'],
            'excessive length' => ['nplurals=2; plural=' . str_repeat('1+', 600) . '1;'],
            'excessive nesting' => ['nplurals=2; plural=' . str_repeat('(', 70) . 'n' . str_repeat(')', 70) . ';'],
        ];
    }

    /**
     * @dataProvider evaluationFailureProvider
     */
    public function testEvaluationFailuresUseDefaultRule(string $expression): void
    {
        $forms = 'nplurals=2; plural=' . $expression . ';';

        $this->assertSame(1, PluralForms::evaluate($forms, 0));
        $this->assertSame(0, PluralForms::evaluate($forms, 1));
        $this->assertSame(1, PluralForms::evaluate($forms, 2));
    }

    public static function evaluationFailureProvider(): array
    {
        return [
            'division by zero' => ['1 / (n - n)'],
            'modulo by zero' => ['1 % (n - n)'],
            'addition overflow' => [PHP_INT_MAX . ' + 1'],
            'multiplication overflow' => [PHP_INT_MAX . ' * 2'],
        ];
    }

    public function testInvalidRulesFallBackToDefaultRule(): void
    {
        $forms = 'nplurals=2; plural=@@@BROKEN@@@;';

        $this->assertSame(1, PluralForms::evaluate($forms, 0));
        $this->assertSame(0, PluralForms::evaluate($forms, 1));
        $this->assertSame(1, PluralForms::evaluate($forms, 2));
    }
}
