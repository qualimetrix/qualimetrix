<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\CircularDependency\Edge;

use LogicException;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;
use Qualimetrix\Analysis\Finding\Contract\Finding;
use Qualimetrix\Analysis\Finding\Contract\Location;
use Qualimetrix\Analysis\Finding\Contract\OccurrenceKey;
use Qualimetrix\Analysis\Finding\Contract\Severity;
use Qualimetrix\Core\Symbol\MetricSubject;

final readonly class SiteFinding
{
    public const string CHANNEL = 'architecture.cycle-edge';
    private const string OCCURRENCE_KIND = 'architecture.cycle-edge';

    public static function identity(Dependency $edge): OccurrenceKey
    {
        return OccurrenceKey::semantic(self::OCCURRENCE_KIND, [
            'source' => $edge->source->toCanonical(),
            'target' => $edge->targetLogical()->toCanonical(),
            'type' => $edge->type->value,
        ]);
    }

    public static function of(Dependency $edge, Severity $severity, string $component, string $heading): Finding
    {
        $file = $edge->location->file();
        $line = $edge->location->line();
        if ($file === null || $line === null) {
            throw new LogicException('Cycle sites require an exact dependency location.');
        }
        $label = \sprintf('%s → %s (%s)', $edge->sourceLogical()->toString(), $edge->targetLogical()->toString(), $edge->type->description());

        return new Finding(
            location: new Location($file, $line, precise: true),
            subject: MetricSubject::declaration($edge->source),
            symbolPath: $edge->sourceLogical(),
            ruleName: self::CHANNEL,
            code: self::CHANNEL,
            message: 'Dependency inside a class cycle: ' . $label,
            severity: $severity,
            recommendation: new SiteExplanation($component, $heading, $label . '.'),
            dependencyTarget: $edge->targetLogical(),
            dependencyType: $edge->type,
            occurrenceKey: self::identity($edge),
        );
    }
}
