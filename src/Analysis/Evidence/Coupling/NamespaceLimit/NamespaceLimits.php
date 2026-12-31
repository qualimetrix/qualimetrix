<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\Coupling\NamespaceLimit;

use InvalidArgumentException;
use Qualimetrix\Analysis\Configuration\Contract\Document\ConfiguredValueWriters;
use Qualimetrix\Analysis\Configuration\Contract\Document\ResolvedMapInterface;
use Qualimetrix\Analysis\Configuration\Contract\Document\ResolvedValueInterface;
use Qualimetrix\Analysis\Evidence\Coupling\Configuration\FrameworkNamespaceSelectorParser;
use Qualimetrix\Analysis\Evidence\Coupling\Configuration\ThresholdSources;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\RuleOptionKeySet;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\RuleOptionShape;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\RuleOptionWordSet;
use Qualimetrix\Core\Pattern\NamespaceMatcher;
use Qualimetrix\Core\Pattern\NamespacePattern;
use Qualimetrix\Core\Pattern\SelectorKind;

/** Complete bands merge by selector. A bare name never supplies a band. */
final readonly class NamespaceLimits
{
    /** @param list<NamespaceLimit> $entries */
    public function __construct(
        public array $entries = [],
        public ThresholdSources $sources = new ThresholdSources(),
        public ?string $selector = null,
        public NamespaceSelection $selection = new NamespaceSelection(),
    ) {}

    public function overridden(int|float|null $warning, int|float|null $error): self
    {
        if ($warning === null && $error === null) {
            return $this;
        }
        return new self($this->entries, $this->sources->overridden($warning, $error), $this->selector, $this->selection);
    }

    /** @param array<string, RuleOptionShape> $extra */
    public static function keys(array $extra): RuleOptionKeySet
    {
        return RuleOptionKeySet::of([
            'enabled' => RuleOptionShape::boolean()->orNull(),
            'error' => RuleOptionShape::integer()->orNull(),
            'limits' => self::shape(),
            ...$extra,
            'selection' => RuleOptionShape::words(RuleOptionWordSet::of('all', 'named'))->orNull(),
            'threshold' => RuleOptionShape::integer()->orNull(),
            'warning' => RuleOptionShape::integer()->orNull(),
        ])->band('threshold', 'warning', 'error');
    }

    private static function shape(): RuleOptionShape
    {
        return RuleOptionShape::removableMapOf(RuleOptionShape::record([
            'warning' => RuleOptionShape::integer()->orNull(),
            'error' => RuleOptionShape::integer()->orNull(),
        ]))->orNull()->judgedInEachLayer(static function (ResolvedValueInterface $value): void {
            if ($value instanceof ResolvedMapInterface) {
                self::read($value);
            }
        });
    }

    public static function read(?ResolvedMapInterface $map, ?ResolvedValueInterface $warning = null, ?ResolvedValueInterface $error = null, NamespaceSelection $selection = new NamespaceSelection()): self
    {
        $sources = ThresholdSources::resolved($warning, $error);
        if ($map === null) {
            return new self([], $sources, selection: $selection);
        }
        $patterns = [];
        $entries = [];
        foreach ($map->entries() as $key => $body) {
            $pattern = self::pattern((string) $key, $body);
            $patterns[] = $pattern;
            if ($body instanceof ResolvedMapInterface) {
                $entries[] = self::entry($pattern, $body);
            }
        }
        try {
            new NamespaceMatcher($patterns);
        } catch (InvalidArgumentException $exception) {
            $map->refuse(self::location($map) . ': ' . $exception->getMessage());
        }
        return new self($entries, $sources, selection: $selection);
    }

    private static function location(ResolvedValueInterface $value): string
    {
        $writers = $value->contributors();
        $path = $writers[array_key_last($writers)]->refusalPath();
        return $path === '' ? 'namespace.limits' : $path;
    }

    private static function pattern(string $key, ResolvedValueInterface $body): NamespacePattern
    {
        $segment = '[a-zA-Z_\x80-\xff][a-zA-Z_0-9\x80-\xff]*';
        if (preg_match('~[\p{Cc}\p{Cf}\p{Z}]~u', $key) !== 0
            || preg_match('~\A(exact|subtree):(' . $segment . '(?:\\\\' . $segment . ')*)\z~', $key, $parts) !== 1) {
            $body->refuse(self::location($body) . ": Use a namespace limit key such as 'exact:App\Billing' or 'subtree:App' with single quotes in YAML.");
        }
        try {
            return FrameworkNamespaceSelectorParser::pattern($parts[1], $parts[2]);
        } catch (InvalidArgumentException $exception) {
            $body->refuse(self::location($body) . ': ' . $exception->getMessage());
        }
    }

    private static function entry(NamespacePattern $pattern, ResolvedMapInterface $body): NamespaceLimit
    {
        $warning = $body->get('warning')?->plain();
        $error = $body->get('error')?->plain();
        if (!\is_int($warning) || !\is_int($error) || $warning > $error) {
            $body->refuse(self::location($body) . ': Supply both warning and error in each namespace limit, with warning less than or equal to error.');
        }
        return new NamespaceLimit(
            $pattern,
            $warning,
            $error,
            ConfiguredValueWriters::fromProvenance($body->contributors()),
            ThresholdSources::resolved($body->get('warning'), $body->get('error')),
        );
    }

    public function hasDifferentWarning(int $warning): bool
    {
        return array_any($this->entries, static fn(NamespaceLimit $entry): bool => $entry->warning !== $warning);
    }

    /** @return list<string> */
    public function heads(): array
    {
        return array_map(static fn(NamespaceLimit $entry): string => $entry->pattern->definition->value, $this->entries);
    }

    public function winner(string $namespace): ?NamespaceLimit
    {
        $best = null;
        foreach ($this->entries as $limit) {
            if (!$limit->pattern->matches($namespace)) {
                continue;
            }
            if ($limit->pattern->definition->kind === SelectorKind::Exact) {
                return $limit;
            }
            if ($best === null || \strlen($limit->pattern->definition->value) > \strlen($best->pattern->definition->value)) {
                $best = $limit;
            }
        }
        return $best;
    }

    public function selects(string $namespace): bool
    {
        return $this->selection->mode !== 'named' || $this->winner($namespace) !== null;
    }
}
