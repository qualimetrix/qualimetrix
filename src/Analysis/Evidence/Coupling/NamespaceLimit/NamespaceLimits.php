<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\Coupling\NamespaceLimit;

use InvalidArgumentException;
use Qualimetrix\Analysis\Configuration\Contract\Document\ConfiguredValueWriters;
use Qualimetrix\Analysis\Configuration\Contract\Document\ResolvedMapInterface;
use Qualimetrix\Analysis\Configuration\Contract\Document\ResolvedValueInterface;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\RuleOptionShape;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\ThresholdPair;
use Qualimetrix\Core\Pattern\NamespacePattern;
use Qualimetrix\Core\Pattern\SelectorDefinition;
use Qualimetrix\Core\Pattern\SelectorKind;

/** Complete bands merge by selector. A bare name never supplies a band. */
final readonly class NamespaceLimits
{
    /** @param list<NamespaceLimit> $entries */
    public function __construct(public array $entries = []) {}

    public static function shape(): RuleOptionShape
    {
        return RuleOptionShape::mapOf(RuleOptionShape::record([
            'warning' => RuleOptionShape::integer()->orNull(),
            'error' => RuleOptionShape::integer()->orNull(),
        ]))->orNull()->judgedInEachLayer(static function (ResolvedValueInterface $value): void {
            if ($value instanceof ResolvedMapInterface) {
                self::read($value);
            }
        });
    }

    public static function read(?ResolvedMapInterface $map): self
    {
        if ($map === null) {
            return new self();
        }
        if (\count($map->entries()) > SelectorDefinition::MAX_SELECTOR_COUNT) {
            $map->refuse('Use at most 256 namespace limit selectors per rule.');
        }
        $entries = [];
        foreach ($map->entries() as $key => $body) {
            $pattern = self::pattern((string) $key, $body);
            if ($body instanceof ResolvedMapInterface) {
                $entries[] = new NamespaceLimit($pattern, self::band($body), ConfiguredValueWriters::fromProvenance($body->contributors()));
            }
        }
        return new self($entries);
    }

    private static function pattern(string $key, ResolvedValueInterface $body): NamespacePattern
    {
        $segment = '[a-zA-Z_\x80-\xff][a-zA-Z_0-9\x80-\xff]*';
        if (preg_match('~[\p{Cc}\p{Z}]~u', $key) !== 0
            || preg_match('~\A(exact|subtree):(' . $segment . '(?:\\\\' . $segment . ')*)\z~', $key, $parts) !== 1) {
            $body->refuse("Use a namespace limit key such as 'exact:App\Billing' or 'subtree:App' with single quotes in YAML.");
        }
        try {
            return new NamespacePattern(SelectorDefinition::fromKindAndValue($parts[1], $parts[2]));
        } catch (InvalidArgumentException $exception) {
            $body->refuse($exception->getMessage());
        }
    }

    private static function band(ResolvedMapInterface $body): ThresholdPair
    {
        $warning = $body->get('warning')?->plain();
        $error = $body->get('error')?->plain();
        if (!\is_int($warning) || !\is_int($error) || $warning > $error) {
            $body->refuse('Supply both warning and error in each namespace limit, with warning less than or equal to error.');
        }
        return new ThresholdPair($warning, $error);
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
}
