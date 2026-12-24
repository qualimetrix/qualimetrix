<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Expectation;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyType;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Expectation\ClassOriginInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ExternalSupertypeSourceInterface;
use Qualimetrix\Core\Symbol\PhpBuiltinClassHierarchy;

/**
 * Tells interfaces from classes by the links between them.
 *
 * What an interface extends is one of its interfaces, so a layer chosen by
 * `implements` owns it; what a class extends is not.
 *
 * @phpstan-import-type Link from CaseLinks
 */
final readonly class ClassKinds
{
    public function __construct(private ExternalSupertypeSourceInterface $packages, private ClassOriginInterface $origin) {}

    /**
     * Whatever is implemented is an interface, and `extends` joins two of one kind.
     *
     * @param list<Link> $links
     *
     * @return array<string, true>
     */
    public function interfaces(array $links): array
    {
        $interfaces = $extends = [];
        foreach ($links as [$source, $kind, $target]) {
            if ($kind === DependencyType::Implements) {
                $interfaces[$target] = true;
            } elseif ($kind === DependencyType::Extends) {
                $extends[] = [$source => true, $target => $this->isInterface($target)];
            }
        }
        // A pair makes the next one known, so there are at most as many steps as pairs.
        foreach ($extends as $_) {
            foreach ($extends as $pair) {
                if (array_intersect_key($interfaces, $pair) !== [] || end($pair) === true) {
                    $interfaces += array_fill_keys(array_keys($pair), true);
                }
            }
        }

        return $interfaces;
    }

    /**
     * Refuses facts that fit neither a class nor an interface, or that leave open which of the two is meant.
     *
     * @param array<string, array<string, list<string>>> $facts
     */
    public function judge(array $facts, EntrySpot $spot): void
    {
        $interfaces = $this->interfaces(CaseLinks::of([], [], $facts));
        foreach ($facts as $class => $stated) {
            $problem = isset($interfaces[$class])
                ? $this->problemOfInterface($stated)
                : $this->problemOfClass($stated, array_diff($stated['extends'] ?? [], array_keys($facts)));
            if ($problem !== null) {
                throw $spot->refusal('given.' . $class, $problem);
            }
        }
    }

    /** @param array<string, list<string>> $stated */
    private function problemOfInterface(array $stated): ?string
    {
        $extendsClass = array_any($stated['extends'] ?? [], fn(string $parent): bool => $this->isInterface($parent) === false);

        return isset($stated['implements']) || $extendsClass
            ? 'another fact makes it an interface, and an interface only extends interfaces.'
            : null;
    }

    /**
     * @param array<string, list<string>> $stated
     * @param array<int, string> $unstatedParents
     */
    private function problemOfClass(array $stated, array $unstatedParents): ?string
    {
        if (\count($stated['extends'] ?? []) > 1) {
            return 'a class has one parent. If it is an interface, state a class that implements it.';
        }
        $unknown = array_find($unstatedParents, fn(string $parent): bool => !$this->origin->belongsToProject($parent) && $this->isInterface($parent) === null);

        return $unknown === null || isset($stated['implements']) ? null : \sprintf(
            'the declaration of %s was not found, so it is unclear whether both are classes or interfaces. State \'%s\': {} for a class, or a class that implements it for an interface.',
            $unknown,
            $unknown,
        );
    }

    /** What PHP or an installed package says, null when neither declares the name; the project's own files say nothing here. */
    private function isInterface(string $class): ?bool
    {
        return PhpBuiltinClassHierarchy::isInterface($class)
            ?? ($this->packages->isConfigured() ? $this->packages->supertypesOf($class)->classType?->isInterface() : null);
    }
}
