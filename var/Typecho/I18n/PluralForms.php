<?php

namespace Typecho\I18n;

/**
 * Parser and evaluator for GNU gettext Plural-Forms expressions.
 *
 * Only the C-style expression grammar used by gettext is accepted. The input
 * is never converted to PHP source code.
 */
class PluralForms
{
    private const DEFAULT_FORMS = 'nplurals=2; plural=n == 1 ? 0 : 1;';
    private const MAX_EXPRESSION_LENGTH = 1024;
    private const MAX_TOKENS = 256;
    private const MAX_DEPTH = 64;

    /** @var int */
    private $total;

    /** @var array */
    private $expression;

    /** @var array */
    private $tokens = [];

    /** @var int */
    private $position = 0;

    /** @var int */
    private $depth = 0;

    private function __construct(int $total, array $expression)
    {
        $this->total = $total;
        $this->expression = $expression;
    }

    /**
     * Parse an nplurals/plural rule pair, or return null for invalid input.
     */
    public static function parse(?string $forms): ?self
    {
        if (null === $forms || !preg_match(
            '/^\s*nplurals\s*=\s*([0-9]+)\s*;\s*/',
            $forms,
            $matches,
            PREG_OFFSET_CAPTURE
        )) {
            return null;
        }

        $total = self::decimal($matches[1][0]);
        $offset = $matches[0][1] + strlen($matches[0][0]);
        $rest = substr($forms, $offset);

        if (null === $total || $total < 1 || !preg_match('/^plural\s*=\s*/', $rest, $matches)) {
            return null;
        }

        $expression = trim(substr($rest, strlen($matches[0])));
        if ('' !== $expression && ';' === substr($expression, -1)) {
            $expression = rtrim(substr($expression, 0, -1));
        }

        if ('' === $expression || strlen($expression) > self::MAX_EXPRESSION_LENGTH) {
            return null;
        }

        $parser = new self($total, []);
        $parser->tokens = $parser->tokenize($expression);

        if (null === $parser->tokens) {
            return null;
        }

        $parsed = $parser->parseConditional();
        if (null === $parsed || $parser->position !== count($parser->tokens)) {
            return null;
        }

        $parser->expression = $parsed;
        return $parser;
    }

    /**
     * Parse a rule and select a form, falling back to the default English rule.
     */
    public static function evaluate(?string $forms, int $number): int
    {
        $rules = self::parse($forms) ?: self::defaultRules();
        return $rules->select($number);
    }

    /**
     * Select a plural index using this parsed rule.
     */
    public function select(int $number): int
    {
        $valid = true;
        $selected = $this->evaluateNode($this->expression, $number, $valid);

        if (!$valid) {
            return self::defaultRules()->select($number);
        }

        return max(0, min($this->total - 1, $selected));
    }

    public static function defaultRules(): self
    {
        return new self(2, [
            'conditional',
            ['binary', '==', ['variable'], ['number', 1]],
            ['number', 0],
            ['number', 1],
        ]);
    }

    /** Parse an unsigned decimal integer without accepting overflow. */
    private static function decimal(string $value): ?int
    {
        $value = ltrim($value, '0');
        $value = '' === $value ? '0' : $value;
        $max = (string) PHP_INT_MAX;

        if (strlen($value) > strlen($max)
            || (strlen($value) === strlen($max) && strcmp($value, $max) > 0)) {
            return null;
        }

        return (int) $value;
    }

    /** @return array|null */
    private function tokenize(string $expression): ?array
    {
        $tokens = [];
        $length = strlen($expression);
        $offset = 0;

        while ($offset < $length) {
            $char = $expression[$offset];

            if (ctype_space($char)) {
                $offset++;
                continue;
            }

            if (ctype_digit($char)) {
                $start = $offset;
                while ($offset < $length && ctype_digit($expression[$offset])) {
                    $offset++;
                }

                $number = self::decimal(substr($expression, $start, $offset - $start));
                if (null === $number) {
                    return null;
                }

                $tokens[] = ['number', $number];
            } elseif ('n' === $char) {
                $tokens[] = ['variable'];
                $offset++;
            } else {
                if (ctype_alpha($char) || '_' === $char) {
                    return null;
                }

                $operator = null;
                foreach (['&&', '||', '==', '!=', '<=', '>='] as $candidate) {
                    if (substr($expression, $offset, 2) === $candidate) {
                        $operator = $candidate;
                        $offset += 2;
                        break;
                    }
                }

                if (null === $operator) {
                    if (false === strpos('+-*/%<>!?:()', $char)) {
                        return null;
                    }

                    $operator = $char;
                    $offset++;
                }

                $tokens[] = ['operator', $operator];
            }

            if (count($tokens) > self::MAX_TOKENS) {
                return null;
            }
        }

        return $tokens;
    }

    private function parseConditional(): ?array
    {
        $condition = $this->parseLogicalOr();
        if (null === $condition || !$this->match('?')) {
            return $condition;
        }

        if (!$this->enter()) {
            return null;
        }

        $yes = $this->parseConditional();
        $valid = $this->match(':');
        $no = $valid ? $this->parseConditional() : null;
        $this->depth--;

        if (null === $yes || null === $no) {
            return null;
        }

        return ['conditional', $condition, $yes, $no];
    }

    private function parseLogicalOr(): ?array
    {
        return $this->parseBinary([$this, 'parseLogicalAnd'], ['||']);
    }

    private function parseLogicalAnd(): ?array
    {
        return $this->parseBinary([$this, 'parseEquality'], ['&&']);
    }

    private function parseEquality(): ?array
    {
        return $this->parseBinary([$this, 'parseRelational'], ['==', '!=']);
    }

    private function parseRelational(): ?array
    {
        return $this->parseBinary([$this, 'parseAdditive'], ['<', '<=', '>', '>=']);
    }

    private function parseAdditive(): ?array
    {
        return $this->parseBinary([$this, 'parseMultiplicative'], ['+', '-']);
    }

    private function parseMultiplicative(): ?array
    {
        return $this->parseBinary([$this, 'parseUnary'], ['*', '/', '%']);
    }

    private function parseBinary(callable $next, array $operators): ?array
    {
        $node = $next();

        while (null !== $node && null !== ($operator = $this->matchAny($operators))) {
            $right = $next();
            if (null === $right) {
                return null;
            }

            $node = ['binary', $operator, $node, $right];
        }

        return $node;
    }

    private function parseUnary(): ?array
    {
        $operator = $this->matchAny(['!', '+', '-']);
        if (null === $operator) {
            return $this->parsePrimary();
        }

        if (!$this->enter()) {
            return null;
        }

        $operand = $this->parseUnary();
        $this->depth--;
        return null === $operand ? null : ['unary', $operator, $operand];
    }

    private function parsePrimary(): ?array
    {
        if ($this->position >= count($this->tokens)) {
            return null;
        }

        $token = $this->tokens[$this->position];
        if ('number' === $token[0]) {
            $this->position++;
            return ['number', $token[1]];
        }

        if ('variable' === $token[0]) {
            $this->position++;
            return ['variable'];
        }

        if (!$this->match('(') || !$this->enter()) {
            return null;
        }

        $node = $this->parseConditional();
        $valid = $this->match(')');
        $this->depth--;
        return $valid ? $node : null;
    }

    private function enter(): bool
    {
        $this->depth++;
        return $this->depth <= self::MAX_DEPTH;
    }

    private function match(string $operator): bool
    {
        if ($this->position < count($this->tokens)
            && 'operator' === $this->tokens[$this->position][0]
            && $operator === $this->tokens[$this->position][1]) {
            $this->position++;
            return true;
        }

        return false;
    }

    private function matchAny(array $operators): ?string
    {
        foreach ($operators as $operator) {
            if ($this->match($operator)) {
                return $operator;
            }
        }

        return null;
    }

    private function evaluateNode(array $node, int $number, bool &$valid): int
    {
        if (!$valid) {
            return 0;
        }

        switch ($node[0]) {
            case 'number':
                return $node[1];
            case 'variable':
                return $number;
            case 'unary':
                $value = $this->evaluateNode($node[2], $number, $valid);
                if (!$valid) {
                    return 0;
                }

                if ('!' === $node[1]) {
                    return $value ? 0 : 1;
                }

                if ('-' === $node[1]) {
                    if (PHP_INT_MIN === $value) {
                        $valid = false;
                        return 0;
                    }

                    return -$value;
                }

                return $value;
            case 'conditional':
                $condition = $this->evaluateNode($node[1], $number, $valid);
                if (!$valid) {
                    return 0;
                }

                return $this->evaluateNode($node[$condition ? 2 : 3], $number, $valid);
            case 'binary':
                return $this->evaluateBinary($node, $number, $valid);
        }

        $valid = false;
        return 0;
    }

    private function evaluateBinary(array $node, int $number, bool &$valid): int
    {
        $operator = $node[1];
        $left = $this->evaluateNode($node[2], $number, $valid);
        if (!$valid) {
            return 0;
        }

        if ('&&' === $operator && !$left) {
            return 0;
        }

        if ('||' === $operator && $left) {
            return 1;
        }

        $right = $this->evaluateNode($node[3], $number, $valid);
        if (!$valid) {
            return 0;
        }

        switch ($operator) {
            case '||':
            case '&&':
                return $left && $right ? 1 : 0;
            case '==':
                return $left === $right ? 1 : 0;
            case '!=':
                return $left !== $right ? 1 : 0;
            case '<':
                return $left < $right ? 1 : 0;
            case '<=':
                return $left <= $right ? 1 : 0;
            case '>':
                return $left > $right ? 1 : 0;
            case '>=':
                return $left >= $right ? 1 : 0;
            case '/':
            case '%':
                if (0 === $right || (PHP_INT_MIN === $left && -1 === $right)) {
                    $valid = false;
                    return 0;
                }

                return '/' === $operator ? intdiv($left, $right) : $left % $right;
        }

        $result = null;
        if ('+' === $operator) {
            $result = $left + $right;
        } elseif ('-' === $operator) {
            $result = $left - $right;
        } elseif ('*' === $operator) {
            $result = $left * $right;
        }

        if (!is_int($result)) {
            $valid = false;
            return 0;
        }

        return $result;
    }
}
