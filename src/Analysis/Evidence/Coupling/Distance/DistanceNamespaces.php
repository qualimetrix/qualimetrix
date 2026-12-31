<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\Coupling\Distance;

use InvalidArgumentException;
use LogicException;
use Qualimetrix\Analysis\Configuration\Contract\Document\ResolvedListInterface;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\RuleOptionRefusal;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\RuleOptionShape;
use Qualimetrix\Core\Pattern\NamespaceMatcher;
use Qualimetrix\Core\Pattern\NamespacePattern;
use Qualimetrix\Core\Pattern\SelectorDefinition;
use Throwable;

final class DistanceNamespaces
{
    public static function shape(): RuleOptionShape
    {
        return RuleOptionShape::listOf(RuleOptionShape::mapOf(RuleOptionShape::nonEmptyText())->judgedInEachLayer(
            static function (\Qualimetrix\Analysis\Configuration\Contract\Document\ResolvedValueInterface $value, array $path): void {
                if (!$value instanceof \Qualimetrix\Analysis\Configuration\Contract\Document\ResolvedMapInterface) {
                    throw new LogicException('A namespace selector judgement requires its declared mapping.');
                }
                try {
                    if ($path === []) {
                        throw new LogicException('A namespace selector judgement requires its exact element position.');
                    }
                    self::namespacePattern($value->plain(), $path[\count($path) - 1]);
                } catch (RuleOptionRefusal $error) {
                    $value->refuse($error->getMessage());
                }
            },
        ))->judgedInEachLayer(
            static function (\Qualimetrix\Analysis\Configuration\Contract\Document\ResolvedValueInterface $value): void {
                if (!$value instanceof ResolvedListInterface) {
                    throw new LogicException('A namespace selector list judgement requires its declared list.');
                }
                try {
                    self::read($value);
                } catch (RuleOptionRefusal $error) {
                    $value->refuse($error->getMessage());
                }
            },
        );
    }

    /** @return list<NamespacePattern>|null */
    public static function read(?ResolvedListInterface $value): ?array
    {
        if ($value === null) {
            return null;
        }

        $patterns = [];
        foreach ($value->items() as $index => $selector) {
            $patterns[] = self::namespacePattern($selector->plain(), $index);
        }

        try {
            new NamespaceMatcher($patterns);
        } catch (InvalidArgumentException $e) {
            throw self::selectorRefusal($e->getMessage(), $e);
        }

        return $patterns;
    }

    private static function namespacePattern(mixed $selector, int|string $index): NamespacePattern
    {
        if (!\is_array($selector) || \count($selector) !== 1) {
            throw self::selectorRefusal(\sprintf('entry %s must be a one-entry mapping: {exact: value}, {subtree: value}, or {regex: value}; bare strings are not supported', $index));
        }

        $kind = array_key_first($selector);
        $pattern = \is_string($kind) ? $selector[$kind] : null;
        if (!\is_string($kind) || !\is_string($pattern) || $pattern === '') {
            throw self::selectorRefusal(\sprintf('entry %s must name exact, subtree, or regex with a non-empty string value', $index));
        }

        try {
            return new NamespacePattern(SelectorDefinition::fromKindAndValue($kind, $pattern));
        } catch (InvalidArgumentException $e) {
            throw self::selectorRefusal(\sprintf('entry %s is invalid: %s', $index, $e->getMessage()), $e);
        }
    }

    private static function selectorRefusal(string $problem, ?Throwable $previous = null): RuleOptionRefusal
    {
        return new RuleOptionRefusal(['include-namespaces'], \sprintf(
            'Option "include_namespaces" for rule "%s" %s.',
            'coupling.distance',
            $problem,
        ));
    }
}
