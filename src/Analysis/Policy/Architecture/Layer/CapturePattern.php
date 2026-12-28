<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Layer;

use InvalidArgumentException;
use Qualimetrix\Analysis\Policy\Architecture\Layer\Pattern\CapturePatternCompiler;
use Qualimetrix\Analysis\Policy\Architecture\Layer\Pattern\PatternEvaluationFailed;

/**
 * Compiles the Architecture namespace-pattern DSL into an anchored PCRE
 * expression with optional named captures. Used by
 * {@see \Qualimetrix\Analysis\Policy\Architecture\Layer\Expansion\LayerExpansionStage} to extract
 * observed binding tuples from the project's class set when expanding a
 * {@see TemplateLayerDefinition}, and by {@see TemplateLayerDefinition}
 * itself for the construction-time "variable in name → variable in some
 * capture-producing pattern" invariant.
 *
 * **Grammar.**
 *
 * | Source                | Regex                                                                   | Semantics                                                                                    |
 * | --------------------- | ----------------------------------------------------------------------- | -------------------------------------------------------------------------------------------- |
 * | {@code class(FQN)}    | exact byte comparison                                                   | Matches one literal class-like name without descendants.                                     |
 * | {@code {var}}         | {@code (?P<var>[^\\]+)}                                                 | Captures exactly one namespace segment (between backslashes), at least one char.             |
 * | {@code {var:**}}      | {@code (?P<var>[^\\]+(?:\\[^\\]+)*)}                                    | Captures one or more namespace segments, separator-aware.                                    |
 * | {@code **}            | contextual                                                              | Cross-segment wildcard; a trailing {@code \**} selects strict descendants.                   |
 * | {@code *}             | {@code [^\\]*}                                                          | Matches any chars within one segment.                                                        |
 * | {@code ?}             | {@code [^\\]}                                                           | Matches one char within one segment.                                                         |
 * | {@code \}             | {@code \\}                                                              | Namespace separator — always literal; no escape semantics.                                   |
 * | other                 | {@code preg_quote()}                                                    | Literal char.                                                                                |
 *
 * A bare name denotes an inclusive namespace subtree: both the
 * named namespace and its descendants match. Wildcard patterns are anchored
 * and must match the complete FQN. Character classes and raw PCRE syntax are
 * deliberately outside this DSL.
 *
 * Unlike the {@see \Qualimetrix\Analysis\Policy\Architecture\Allow\LayerSelectorParser}
 * grammar (which treats {@code \{} / {@code \}} as escaped literal braces),
 * FQN patterns reserve {@code \} as the namespace separator only. PHP FQNs
 * never contain literal {@code &#123;} / {@code &#125;}, so the escape
 * affordance has no use case and is omitted. This is an intentionally
 * independent, closed DSL; it is not a Core selector and does not accept the
 * public {@code exact/subtree/regex} selector shape.
 *
 * **Variable name regex** ({@see VARIABLE_NAME_REGEX}) intentionally mirrors
 * {@see \Qualimetrix\Analysis\Policy\Architecture\Allow\LayerSelectorParser::VARIABLE_NAME_REGEX}.
 * The two grammars share the same identifier rules but live in independent
 * namespaces so {@code Layer/} need not depend on {@code Allow/} — the
 * duplication is local and intentional.
 *
 * @internal Consumed by {@see TemplateLayerDefinition} and {@see \Qualimetrix\Analysis\Policy\Architecture\Layer\Expansion\LayerExpansionStage}.
 */
final readonly class CapturePattern
{
    private const int CACHE_SLOTS = 1024;

    /**
     * A regex takes at most six bytes per source byte; with the source, the
     * literal prefix and both name lists a slot stays below 4,096 string bytes.
     */
    private const int CACHED_SOURCE_BYTES = 400;

    /**
     * Regex defining a capture-variable identifier — same shape as
     * {@see \Qualimetrix\Analysis\Policy\Architecture\Allow\LayerSelectorParser::VARIABLE_NAME_REGEX}.
     */
    public const string VARIABLE_NAME_REGEX = CapturePatternCompiler::VARIABLE_NAME_REGEX;

    /**
     * @param string $rawPattern Source pattern (as written by the user).
     * @param string $regex Compiled PCRE pattern with delimiters and anchors.
     * @param list<string> $variableNames Capture variables referenced in
     *                                    {@code rawPattern}, in first-occurrence order.
     * @param list<string> $multiSegmentVariableNames Variables declared with {@code :**}.
     */
    private function __construct(
        public string $rawPattern,
        public string $regex,
        public array $variableNames,
        public array $multiSegmentVariableNames,
        private ?string $literalSubtreePrefix,
        public ?string $exactName = null,
    ) {}

    /**
     * Compiles a pattern string into a {@see CapturePattern}.
     *
     * @throws InvalidArgumentException If the grammar is violated (unbalanced
     *                                  braces, empty capture, duplicate name,
     *                                  unknown quantifier, invalid identifier,
     *                                  dangling backslash).
     */
    public static function compile(string $rawPattern): self
    {
        if ($rawPattern === '') {
            throw new InvalidArgumentException('CapturePattern: source pattern must not be empty.');
        }

        $exactName = CapturePatternCompiler::exactNameOf($rawPattern);
        if ($exactName !== null) {
            return new self($rawPattern, '~\A' . preg_quote($exactName, '~') . '\z~', [], [], null, $exactName);
        }

        if (CapturePatternCompiler::hasEmptySegment($rawPattern)) {
            throw new InvalidArgumentException(\sprintf(
                'CapturePattern: pattern "%s" must not have leading, trailing, or empty namespace segments.',
                $rawPattern,
            ));
        }
        self::rejectRawRegexSyntax($rawPattern);

        $hasWildcardOrCapture = strpbrk($rawPattern, '*?{}') !== false;
        if (!$hasWildcardOrCapture) {
            return new self(
                $rawPattern,
                '~\\A(?:' . preg_quote($rawPattern, '~') . ')(?:\\\\.+)?\\z~',
                [],
                [],
                $rawPattern,
            );
        }

        [$regex, $variables, $multiSegmentVariables, $literalSubtreePrefix] = (new CapturePatternCompiler($rawPattern))->compile();

        return new self($rawPattern, $regex, $variables, $multiSegmentVariables, $literalSubtreePrefix);
    }

    public function literalSubtreePrefix(): ?string
    {
        return $this->literalSubtreePrefix;
    }

    public function withLiteralSubtreePrefix(string $prefix): ?string
    {
        return $this->literalSubtreePrefix === null
            ? null
            : $prefix . substr($this->rawPattern, \strlen($this->literalSubtreePrefix));
    }

    /**
     * Returns the list of variable names referenced by a pattern, without
     * compiling the regex. Used by {@see TemplateLayerDefinition} for the
     * construction-time invariant check.
     *
     * @return list<string>
     */
    public static function extractVariables(string $rawPattern): array
    {
        return self::compile($rawPattern)->variableNames;
    }

    /** @return list<string> */
    public static function extractMultiSegmentVariables(string $rawPattern): array
    {
        return self::compile($rawPattern)->multiSegmentVariableNames;
    }

    /**
     * Returns true if the pattern references at least one capture variable.
     */
    public static function isCaptureProducing(string $rawPattern): bool
    {
        return self::extractVariables($rawPattern) !== [];
    }

    /** Whether {@see matches()} evaluates a compiled regex against the FQN. */
    public static function needsRegex(string $rawPattern): bool
    {
        return CapturePatternCompiler::subtreePrefixLength($rawPattern) === null
            && CapturePatternCompiler::exactNameOf($rawPattern) === null;
    }

    public static function matches(string $rawPattern, string $fqn): bool
    {
        $prefix = CapturePatternCompiler::subtreePrefixLength($rawPattern);
        if ($prefix !== null) {
            return self::matchesSubtree($rawPattern, $prefix, $fqn);
        }

        $exactName = CapturePatternCompiler::exactNameOf($rawPattern);
        if ($exactName !== null) {
            return $exactName === $fqn;
        }

        /** @var array<string, self> $compiled */
        static $compiled = [];
        $pattern = $compiled[$rawPattern] ?? null;
        if ($pattern === null) {
            $pattern = self::compile($rawPattern);
            if (\strlen($rawPattern) <= self::CACHED_SOURCE_BYTES) {
                // Evict in insertion order so repeated layer sweeps never reorder hits.
                if (\count($compiled) === self::CACHE_SLOTS) {
                    unset($compiled[array_key_first($compiled)]);
                }
                $compiled[$rawPattern] = $pattern;
            }
        }

        return $pattern->match($fqn) !== null;
    }

    /** Agrees with the compiled regex, whose {@code .} does not match a line feed. */
    private static function matchesSubtree(string $rawPattern, int $prefix, string $fqn): bool
    {
        if (strncmp($rawPattern, $fqn, $prefix) !== 0) {
            return false;
        }
        if (\strlen($fqn) === $prefix) {
            return \strlen($rawPattern) === $prefix;
        }

        return \strlen($fqn) > $prefix + 1
            && $fqn[$prefix] === '\\'
            && strpos($fqn, "\n", $prefix) === false;
    }

    /**
     * Attempts to match the FQN. Returns the captured bindings (variable name →
     * captured value) on success, or null if the pattern does not match.
     *
     * For a non-capturing pattern (no variables), an empty array signals a
     * match; null signals a non-match.
     *
     * @return array<string, string>|null
     */
    public function match(string $fqn): ?array
    {
        if ($this->exactName !== null) {
            return $this->exactName === $fqn ? [] : null;
        }

        if ($fqn === '') {
            return null;
        }

        $matches = [];
        $matched = $this->variableNames === []
            ? preg_match($this->regex, $fqn)
            : preg_match($this->regex, $fqn, $matches);
        if ($matched === false) {
            throw new PatternEvaluationFailed(\sprintf(
                'CapturePattern: PCRE compile/match failure for compiled regex %s (source pattern %s).',
                $this->regex,
                $this->rawPattern,
            ));
        }

        if ($matched !== 1) {
            return null;
        }

        $bindings = [];
        foreach ($this->variableNames as $name) {
            // Named captures are always present in $matches on a successful
            // preg_match when the pattern requires them (no optional groups
            // in our grammar).
            $bindings[$name] = $matches[$name];
        }

        return $bindings;
    }

    /**
     * Substitutes the bindings into the raw pattern, producing another
     * Architecture namespace pattern.
     *
     * The substitution preserves any non-capture glob metacharacters
     * ({@code **}, {@code *}, {@code ?}) verbatim — the result is still a
     * glob pattern, just with the variables resolved.
     *
     * @param array<string, string> $bindings
     */
    public function substitute(array $bindings): string
    {
        return self::applySubstitution($this->rawPattern, $bindings);
    }

    /**
     * The name templates that could produce a layer called `$name`.
     *
     * A captured value is a fragment of one namespace segment, so it holds no
     * hyphen: `Foo-Bar-admin` is no instance of `{bc}-admin`. Which instances
     * exist is known only after expansion.
     *
     * @param list<string> $declared Layer names and name templates of one view.
     *
     * @return list<string>
     */
    public static function templatesFor(string $name, array $declared): array
    {
        if (preg_match('/\A[A-Za-z]/', $name) !== 1) {
            return [];
        }

        return array_values(array_filter($declared, static function (string $template) use ($name): bool {
            $bindings = self::isCaptureProducing($template) ? self::compile($template)->match($name) : null;

            return $bindings !== null && preg_match('/\A[A-Za-z0-9_]+\z/', implode('', $bindings)) === 1;
        }));
    }

    /**
     * Stateless substitution helper. Walks the pattern char-by-char, replacing
     * {@code {var}} / {@code {var:**}} occurrences with their binding values.
     * The {@code \} character is always a literal namespace separator.
     *
     * Bindings not present in {@code $bindings} pass through verbatim — the
     * call site is responsible for providing every variable; this helper is
     * defensive about partial substitutions only insofar as it does not crash.
     *
     * @param array<string, string> $bindings
     */
    public static function applySubstitution(string $template, array $bindings): string
    {
        $result = '';
        $cursor = 0;
        $length = \strlen($template);

        while ($cursor < $length) {
            $char = $template[$cursor];

            if ($char === '{') {
                [$variableName, , $advance] = CapturePatternCompiler::parseCapture($template, $cursor);
                $result .= $bindings[$variableName] ?? '{' . $variableName . '}';
                $cursor = $advance;

                continue;
            }

            $result .= $char;
            $cursor++;
        }

        return $result;
    }

    private static function rejectRawRegexSyntax(string $rawPattern): void
    {
        $insideCapture = false;
        for ($offset = 0, $length = \strlen($rawPattern); $offset < $length; $offset++) {
            $char = $rawPattern[$offset];
            if ($char === '[' || $char === ']') {
                throw new InvalidArgumentException(\sprintf(
                    'CapturePattern: character classes are not supported; found "%s" at offset %d in pattern "%s".',
                    $char,
                    $offset,
                    $rawPattern,
                ));
            }
            if ($char === '{') {
                $insideCapture = true;
            } elseif ($char === '}') {
                $insideCapture = false;
            } elseif (!$insideCapture && str_contains('()|+^$', $char)) {
                throw new InvalidArgumentException(\sprintf(
                    'CapturePattern: raw PCRE syntax is not supported; found "%s" at offset %d in pattern "%s".',
                    $char,
                    $offset,
                    $rawPattern,
                ));
            }
        }
    }
}
