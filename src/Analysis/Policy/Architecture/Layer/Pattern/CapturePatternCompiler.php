<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Layer\Pattern;

use InvalidArgumentException;

/** Compiles one Architecture capture-pattern source into its immutable parts. */
final class CapturePatternCompiler
{
    public const string VARIABLE_NAME_REGEX = '[A-Za-z_][A-Za-z0-9_]*';

    private const string IDENTIFIER = '[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*+';
    private const string EXACT_PATTERN = '~\Aclass\(' . self::IDENTIFIER . '(?:\\\\' . self::IDENTIFIER . ')*+\)\z~';

    private int $cursor = 0;

    private string $regex = '~\\A(?:';

    /** @var list<string> */
    private array $variables = [];

    /** @var list<string> */
    private array $multiSegmentVariables = [];

    /** @var array<string, true> */
    private array $seenVariables = [];

    private string $literalPrefix = '';

    private bool $projectsLiteralSubtree = true;

    public function __construct(private readonly string $source) {}

    public static function hasEmptySegment(string $source): bool
    {
        return str_starts_with($source, '\\') || str_ends_with($source, '\\') || str_contains($source, '\\\\');
    }

    /** A literal PHP class-like name, retaining the spelling used for byte comparisons. */
    public static function exactNameOf(string $pattern): ?string
    {
        if (!str_starts_with($pattern, 'class(')) {
            return null;
        }

        if (preg_match(self::EXACT_PATTERN, $pattern) !== 1) {
            throw new InvalidArgumentException(\sprintf(
                'CapturePattern: expected class(FQN) with a literal PHP class name; got "%s".',
                $pattern,
            ));
        }

        return substr($pattern, 6, -1);
    }

    /**
     * Prefix length of a bare name, or of that name followed by {@code \**}.
     * Comparing bytes answers those without a regex: large layer rosters hold
     * thousands of them, enough to evict each other from any bounded cache.
     *
     * Null for another form and for a malformed one, whose errors compilation reports.
     */
    public static function subtreePrefixLength(string $source): ?int
    {
        $length = \strlen($source);
        $prefix = strcspn($source, '*?{}[]()|+^$');
        if ($prefix !== $length) {
            if ($prefix !== $length - 2 || !str_ends_with($source, '\\**')) {
                return null;
            }
            --$prefix;
        }

        return $prefix < 1 || self::hasEmptySegment($source)
            ? null
            : $prefix;
    }

    /** @return array{string, list<string>, list<string>, ?string} */
    public function compile(): array
    {
        while ($this->cursor < \strlen($this->source)) {
            $this->consumeToken();
        }

        return [
            $this->regex . ')\\z~',
            $this->variables,
            $this->multiSegmentVariables,
            $this->projectsLiteralSubtree ? $this->literalPrefix : null,
        ];
    }

    private function consumeToken(): void
    {
        $char = $this->source[$this->cursor];

        match ($char) {
            '\\' => $this->consumeSeparator(),
            '}' => $this->rejectClosingBrace(),
            '{' => $this->consumeCapture(),
            '*' => $this->consumeWildcard(),
            '?' => $this->consumeSingleCharacterWildcard(),
            default => $this->consumeLiteral($char),
        };
    }

    private function consumeSeparator(): void
    {
        $remaining = substr($this->source, $this->cursor, 4);
        if ($remaining === '\\**') {
            $this->regex .= '\\\\.+';
            $this->cursor += 3;

            return;
        }

        if (str_starts_with($remaining, '\\**\\')) {
            $this->projectsLiteralSubtree = false;
            $this->regex .= '\\\\(?:[^\\\\]+\\\\)*';
            $this->cursor += 4;

            return;
        }

        $this->regex .= preg_quote('\\', '~');
        $this->literalPrefix .= '\\';
        $this->cursor++;
    }

    private function rejectClosingBrace(): never
    {
        throw new InvalidArgumentException(\sprintf(
            "CapturePattern: unbalanced '}' at offset %d in pattern \"%s\".",
            $this->cursor,
            $this->source,
        ));
    }

    private function consumeCapture(): void
    {
        $this->projectsLiteralSubtree = false;
        [$variableName, $multiSegment, $advance] = self::parseCapture($this->source, $this->cursor);

        if (isset($this->seenVariables[$variableName])) {
            throw new InvalidArgumentException(\sprintf(
                "CapturePattern: duplicate capture name '%s' in pattern \"%s\" — each variable may only appear once.",
                $variableName,
                $this->source,
            ));
        }

        if ($advance < \strlen($this->source) && $this->source[$advance] === '{') {
            throw new InvalidArgumentException(\sprintf(
                "CapturePattern: adjacent captures '{%s}{...}' at offset %d in pattern \"%s\" — "
                . 'insert a namespace separator (\'\\\\\') between consecutive captures.',
                $variableName,
                $advance,
                $this->source,
            ));
        }

        $this->seenVariables[$variableName] = true;
        $this->variables[] = $variableName;
        if ($multiSegment) {
            $this->multiSegmentVariables[] = $variableName;
        }

        $this->regex .= $multiSegment
            ? '(?P<' . $variableName . '>[^\\\\]+(?:\\\\[^\\\\]+)*)'
            : '(?P<' . $variableName . '>[^\\\\]+)';
        $this->cursor = $advance;
    }

    private function consumeWildcard(): void
    {
        $this->projectsLiteralSubtree = false;
        if ($this->cursor === 0 && str_starts_with($this->source, '**\\')) {
            $this->regex .= '(?:[^\\\\]+\\\\)*';
            $this->cursor += 3;

            return;
        }

        if (substr($this->source, $this->cursor, 2) === '**') {
            $this->regex .= '.*';
            $this->cursor += 2;

            return;
        }

        $this->regex .= '[^\\\\]*';
        $this->cursor++;
    }

    private function consumeSingleCharacterWildcard(): void
    {
        $this->projectsLiteralSubtree = false;
        $this->regex .= '[^\\\\]';
        $this->cursor++;
    }

    private function consumeLiteral(string $char): void
    {
        $this->regex .= preg_quote($char, '~');
        $this->literalPrefix .= $char;
        $this->cursor++;
    }

    /** @return array{string, bool, int} */
    public static function parseCapture(string $source, int $openAt): array
    {
        $closeAt = self::closingBrace($source, $openAt);
        $body = substr($source, $openAt + 1, $closeAt - $openAt - 1);
        if ($body === '') {
            throw new InvalidArgumentException(\sprintf(
                "CapturePattern: empty capture '{}' at offset %d in pattern \"%s\".",
                $openAt,
                $source,
            ));
        }

        [$name, $multiSegment] = self::captureBody($body, $source);
        if (preg_match('/^' . self::VARIABLE_NAME_REGEX . '$/', $name) !== 1) {
            throw new InvalidArgumentException(\sprintf(
                "CapturePattern: invalid capture name '%s' in pattern \"%s\" (must match %s).",
                $name,
                $source,
                self::VARIABLE_NAME_REGEX,
            ));
        }

        return [$name, $multiSegment, $closeAt + 1];
    }

    private static function closingBrace(string $source, int $openAt): int
    {
        for ($offset = $openAt + 1, $length = \strlen($source); $offset < $length; $offset++) {
            if ($source[$offset] === '{') {
                throw new InvalidArgumentException(\sprintf(
                    "CapturePattern: nested '{' at offset %d in pattern \"%s\" — captures cannot contain other captures.",
                    $offset,
                    $source,
                ));
            }

            if ($source[$offset] === '}') {
                return $offset;
            }
        }

        throw new InvalidArgumentException(\sprintf(
            "CapturePattern: unbalanced '{' at offset %d in pattern \"%s\".",
            $openAt,
            $source,
        ));
    }

    /** @return array{string, bool} */
    private static function captureBody(string $body, string $source): array
    {
        if (!str_contains($body, ':')) {
            return [$body, false];
        }

        [$name, $quantifier] = explode(':', $body, 2);
        if ($quantifier !== '*' && $quantifier !== '**') {
            throw new InvalidArgumentException(\sprintf(
                "CapturePattern: unknown capture quantifier ':%s' in pattern \"%s\" (only ':*' and ':**' are supported).",
                $quantifier,
                $source,
            ));
        }

        return [$name, $quantifier === '**'];
    }
}
