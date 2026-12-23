<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\LayerDeclaration;

use Qualimetrix\Analysis\Finding\Contract\Finding;
use Qualimetrix\Analysis\Finding\Contract\Location;
use Qualimetrix\Analysis\Finding\Contract\OccurrenceKey;
use Qualimetrix\Analysis\Finding\Contract\Severity;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ArchitectureChannels;
use Qualimetrix\Analysis\Policy\Architecture\Observation\LayerEvidence;
use Qualimetrix\Core\Symbol\MetricSubject;
use Qualimetrix\Core\Symbol\SymbolPath;

/** A child layer must have a single certain parent across its logical members. */
final class ViewRefinementDiagnostic
{
    private const string OCCURRENCE_KIND = 'architecture.view-refinement';

    /** @return list<Finding> */
    public static function between(LayerEvidence $child, LayerEvidence $parent): array
    {
        $witnesses = self::witnesses($child, $parent);
        $findings = [];
        foreach ($child->classes->assignments as $class => $member) {
            $layer = $member['layer'];
            if ($layer === null) {
                continue;
            }
            $owner = $parent->classes->assignments[$class];
            $reason = match (true) {
                $member['uncertain'] => 'the child assignment is uncertain',
                $owner['uncertain'] => 'the parent assignment is uncertain',
                $owner['layer'] === null => 'no parent layer owns this class',
                default => self::conflict($witnesses[$layer], $owner['layer']),
            };
            if ($reason !== null) {
                $findings[] = self::finding($child, $parent->architecture->name(), $class, $layer, $reason);
            }
        }

        return $findings;
    }

    /**
     * Only certain assignments can disprove containment for another class.
     *
     * @return array<string, array<string, string>> Child layer => parent layer => example.
     */
    private static function witnesses(LayerEvidence $child, LayerEvidence $parent): array
    {
        $examples = [];
        foreach ($child->classes->assignments as $class => $member) {
            $owner = $parent->classes->assignments[$class];
            if ($member['uncertain'] || $owner['uncertain'] || $member['layer'] === null || $owner['layer'] === null) {
                continue;
            }
            $previous = $examples[$member['layer']][$owner['layer']] ??= $member['display'];
            if (strcmp($member['display'], $previous) < 0) {
                $examples[$member['layer']][$owner['layer']] = $member['display'];
            }
        }
        foreach ($examples as &$group) {
            ksort($group, \SORT_STRING);
        }
        return $examples;
    }

    /** @param array<string,string> $examples */
    private static function conflict(array $examples, string $owner): ?string
    {
        foreach ($examples as $layer => $example) {
            if ((string) $layer !== $owner) {
                return \sprintf('its parent layer is "%s", while %s belongs to "%s"', $owner, $example, $layer);
            }
        }
        return null;
    }

    private static function finding(LayerEvidence $child, string $parent, string $class, string $layer, string $reason): Finding
    {
        $view = $child->architecture->name();
        return new Finding(
            location: Location::none(),
            subject: MetricSubject::aggregate(SymbolPath::forProject()),
            symbolPath: SymbolPath::forProject(),
            ruleName: ArchitectureChannels::VIEW_REFINEMENT,
            code: ArchitectureChannels::VIEW_REFINEMENT,
            message: $child->message(\sprintf('Layer "%s" cannot be placed inside one layer of view "%s" for %s: %s.', $layer, $parent, $child->classes->assignments[$class]['display'], $reason)),
            severity: Severity::Error,
            recommendation: 'Inspect both assignments with qmx snapshot:views:assignment and adjust the layer criteria or the refines declaration.',
            occurrenceKey: OccurrenceKey::semantic(self::OCCURRENCE_KIND, ['view' => $view, 'parent' => $parent, 'layer' => $layer, 'class' => $class]),
        );
    }
}
