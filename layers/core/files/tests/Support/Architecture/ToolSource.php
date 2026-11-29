<?php

declare(strict_types=1);

namespace Tests\Support\Architecture;

use PhpToken;

/**
 * What the architecture test of the connector's tools needs to know about one tool file, read with PHP's tokenizer (no reflection,
 * no autoload): the class, its parent, whether it is abstract, its methods, whether it carries the `Description` attribute, and every
 * call it makes (a function, a method or a static method) with the line.
 */
final readonly class ToolSource
{
    /**
     * @param  list<string>  $methods
     * @param  list<array{kind: string, name: string, receiver: ?string, line: int}>  $calls  kind is `function`, `method` or `static`
     */
    private function __construct(
        public string $path,
        public ?string $class,
        public ?string $parent,
        public bool $abstract,
        public array $methods,
        public bool $hasDescriptionAttribute,
        public array $calls,
    ) {}

    public static function fromCode(string $path, string $code): self
    {
        $tokens = array_values(array_filter(
            PhpToken::tokenize($code),
            static fn (PhpToken $token): bool => ! $token->is([T_WHITESPACE, T_COMMENT, T_DOC_COMMENT]),
        ));

        $class = null;
        $parent = null;
        $abstract = false;
        $methods = [];
        $description = false;
        $calls = [];
        $count = count($tokens);

        for ($index = 0; $index < $count; $index++) {
            $token = $tokens[$index];
            $previous = $tokens[$index - 1] ?? null;
            $next = $tokens[$index + 1] ?? null;

            if ($token->is(T_CLASS) && ! $previous?->is([T_DOUBLE_COLON, T_NEW]) && $next?->is(T_STRING) === true) {
                $class = $next->text;
                $abstract = $previous?->is(T_ABSTRACT) === true;

                for ($look = $index + 2; $look < $count && $tokens[$look]->text !== '{'; $look++) {
                    if ($tokens[$look]->is(T_EXTENDS) && $tokens[$look + 1]->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])) {
                        $parent = ltrim($tokens[$look + 1]->text, '\\');
                    }
                }

                continue;
            }

            if ($token->is(T_FUNCTION) && $next?->is(T_STRING) === true) {
                $methods[] = $next->text;

                continue;
            }

            if ($token->is(T_ATTRIBUTE)) {
                for ($look = $index + 1; $look < $count && $tokens[$look]->text !== ']'; $look++) {
                    if ($tokens[$look]->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED]) && str_ends_with(ltrim($tokens[$look]->text, '\\'), 'Description')) {
                        $description = true;
                    }
                }

                continue;
            }

            // Function names are case-insensitive in PHP: they are compared in lower case. `\file_put_contents(` is one T_NAME_FULLY_QUALIFIED token and `eval(` is T_EVAL: neither is a T_STRING.
            if ( ! $token->is([T_STRING, T_NAME_FULLY_QUALIFIED, T_EVAL]) || $next?->text !== '(') {
                continue;
            }

            if ($previous?->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR]) === true) {
                $calls[] = ['kind' => 'method', 'name' => $token->text, 'receiver' => null, 'line' => $token->line];
            } elseif ($previous?->is(T_DOUBLE_COLON) === true) {
                $receiver = $tokens[$index - 2] ?? null;
                $calls[] = ['kind' => 'static', 'name' => $token->text, 'receiver' => $receiver instanceof PhpToken ? ltrim($receiver->text, '\\') : null, 'line' => $token->line];
            } elseif ( ! $previous?->is([T_FUNCTION, T_NEW, T_ATTRIBUTE])) {
                $calls[] = ['kind' => 'function', 'name' => strtolower(ltrim($token->text, '\\')), 'receiver' => null, 'line' => $token->line];
            }
        }

        return new self($path, $class, $parent, $abstract, $methods, $description, $calls);
    }

    public static function fromFile(string $file, string $path): self
    {
        $code = file_get_contents($file);

        return self::fromCode($path, $code === false ? '' : $code);
    }
}
