<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Expectation;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\AttributeSite;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyType;

/**
 * The links of one case: the asked ones first, then the stated facts nobody asked about.
 *
 * @phpstan-type Link array{string, DependencyType, string, ?AttributeSite}
 */
final class CaseLinks
{
    public const array NATIVE_TYPES = [DependencyType::TypeHint, DependencyType::PropertyType, DependencyType::ConstantType];

    private function __construct() {}

    /**
     * @param non-empty-list<string> $classes
     * @param list<DependencyType> $kinds
     * @param array<string, StatedFacts> $facts
     *
     * @return list<Link>
     */
    public static function of(array $classes, array $kinds, array $facts): array
    {
        $links = array_merge(...array_map(static fn(DependencyType $kind): array => self::steps($classes, $kind), $kinds));
        foreach ($facts as $class => $stated) {
            foreach ($stated->types as $fact => $types) {
                foreach ($types as $type) {
                    $link = [$class, self::kindOf($fact), $type, self::siteOf($fact)];
                    $links = \in_array($link, $links, true) ? $links : [...$links, $link];
                }
            }
        }

        return $links;
    }

    /**
     * The kinds one project can carry together. Kinds that state a fact about
     * their source stand alone, and so does every kind when anything else in
     * the project could join a link to a route or a cycle.
     *
     * @param list<DependencyType> $kinds
     * @param array<string, StatedFacts> $facts
     *
     * @return list<non-empty-list<DependencyType>>
     */
    public static function together(int $classes, array $kinds, array $facts): array
    {
        $alone = [DependencyType::Extends, DependencyType::Implements, DependencyType::TraitUse, DependencyType::Attribute];
        $plain = $classes === 2 && array_all($facts, static fn(StatedFacts $stated): bool => $stated->types === [])
            ? array_values(array_filter($kinds, static fn(DependencyType $kind): bool => !\in_array($kind, $alone, true)))
            : [];
        $groups = $plain === [] ? [] : [$plain];
        foreach ($kinds as $kind) {
            if (!\in_array($kind, $plain, true)) {
                $groups[] = [$kind];
            }
        }

        return $groups;
    }

    /**
     * @param non-empty-list<string> $classes
     *
     * @return list<Link>
     */
    private static function steps(array $classes, DependencyType $kind): array
    {
        $site = $kind === DependencyType::Attribute ? AttributeSite::ClassHeader : null;

        return array_map(
            static fn(string $source, string $target): array => [$source, $kind, $target, $site],
            \array_slice($classes, 0, -1),
            \array_slice($classes, 1),
        );
    }

    private static function kindOf(string $fact): DependencyType
    {
        return match ($fact) {
            'implements' => DependencyType::Implements,
            'extends' => DependencyType::Extends,
            default => DependencyType::Attribute,
        };
    }

    private static function siteOf(string $fact): ?AttributeSite
    {
        return match ($fact) {
            'attributes' => AttributeSite::ClassHeader,
            'member_attributes' => AttributeSite::Method,
            default => null,
        };
    }

    /** @param Link $link */
    public static function describe(array $link): string
    {
        [$source, $kind, $target, $site] = $link;

        return \sprintf('%s -%s-> %s', $source, $site === AttributeSite::Method ? 'member_attribute' : $kind->value, $target);
    }
}
