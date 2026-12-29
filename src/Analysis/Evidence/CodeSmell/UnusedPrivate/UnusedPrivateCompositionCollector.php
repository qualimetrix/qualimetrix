<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\CodeSmell\UnusedPrivate;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyGraphInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\GlobalContextCollectorInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricBag;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricDefinition;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricName;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricReach;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricRepositoryInterface;
use Qualimetrix\Core\Symbol\SymbolLevel;

/**
 * Publishes the unused private members of a class once the traits of other files are known.
 *
 * A trait requires private methods of its class by declaring them abstract, and reads any private
 * member by name, so a class file alone cannot decide. When a member is left over and a used trait
 * was not read, the class publishes nothing: the member may be the one that trait needs.
 */
final class UnusedPrivateCompositionCollector implements GlobalContextCollectorInterface
{
    private const array ENTRIES = [
        UnusedPrivateFacts::METHOD => MetricName::CODE_SMELL_UNUSED_PRIVATE_METHOD,
        UnusedPrivateFacts::PROPERTY => MetricName::CODE_SMELL_UNUSED_PRIVATE_PROPERTY,
        UnusedPrivateFacts::CONSTANT => MetricName::CODE_SMELL_UNUSED_PRIVATE_CONSTANT,
    ];

    public function getName(): string
    {
        return 'unused-private-composition';
    }

    public function getMetricReach(): MetricReach
    {
        return MetricReach::Run;
    }

    /** @return list<string> */
    public function provides(): array
    {
        return [...array_values(self::ENTRIES), MetricName::CODE_SMELL_UNUSED_PRIVATE_TOTAL];
    }

    /** @return list<MetricDefinition> */
    public function getMetricDefinitions(): array
    {
        return array_map(
            static fn(string $name): MetricDefinition => new MetricDefinition(name: $name, collectedAt: SymbolLevel::Class_, entryOnly: \in_array($name, self::ENTRIES, true)),
            $this->provides(),
        );
    }

    /** @return list<string> */
    public function requires(): array
    {
        return [UnusedPrivateFacts::KEY];
    }

    public function calculate(DependencyGraphInterface $graph, MetricRepositoryInterface $repository): void
    {
        $classes = $traits = [];
        foreach ($repository->allClassDeclarations() as $info) {
            $rows = $info->subject === null ? [] : $repository->getSubject($info->subject)->entries(UnusedPrivateFacts::KEY);
            if ($info->subject === null || $rows === []) {
                continue;
            }
            $facts = UnusedPrivateFacts::fromRows($rows);
            if ($facts->isTrait) {
                $traits[strtolower($info->symbolPath->toString())][] = $facts;
            } else {
                $classes[] = [$info->subject, $facts];
            }
        }

        $readTraits = new ReadTraits($traits);
        foreach ($classes as [$subject, $facts]) {
            $unused = $readTraits->leftUnused($facts);
            if ($unused !== null) {
                $repository->addSubject($subject, self::metrics($unused), null, null);
            }
        }
    }

    /** @param list<array{kind: string, name: string, line: int}> $unused */
    private static function metrics(array $unused): MetricBag
    {
        $bag = (new MetricBag())->with(MetricName::CODE_SMELL_UNUSED_PRIVATE_TOTAL, \count($unused));
        foreach ($unused as $member) {
            $bag = $bag->withEntry(self::ENTRIES[$member['kind']], ['line' => $member['line'], 'name' => $member['name']]);
        }

        return $bag;
    }
}
