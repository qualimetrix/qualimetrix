<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\LayerDeclaration;

use Qualimetrix\Analysis\Finding\Contract\Finding;
use Qualimetrix\Analysis\Finding\Contract\Location;
use Qualimetrix\Analysis\Finding\Contract\OccurrenceKey;
use Qualimetrix\Analysis\Finding\Contract\Severity;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ArchitectureChannels;
use Qualimetrix\Analysis\Policy\Architecture\Observation\DiagnosticSampleList;
use Qualimetrix\Analysis\Policy\Architecture\Observation\LayerEvidence;
use Qualimetrix\Core\Symbol\MetricSubject;
use Qualimetrix\Core\Symbol\SymbolPath;

/**
 * Builds `architecture.empty-template`: a template the run gave no instance.
 * The policy attached to it is inert, so the declaration no longer describes
 * the code.
 *
 * The severity is fixed at {@see Severity::Error} for the reason
 * {@see DeclaredLayerReachability} gives for every declaration verdict.
 *
 * @internal Consumed by {@see LayerDeclarationValidator}.
 */
final class TemplateInstanceDiagnostic
{
    private const string OCCURRENCE_KIND = 'architecture.layer-declaration';

    /** @return list<Finding> */
    public static function emptyTemplates(LayerEvidence $evidence): array
    {
        $findings = [];
        foreach ($evidence->architecture->emptyTemplateNames() as $template) {
            [$cause, $recommendation] = self::cause($evidence, $template);
            $findings[] = self::finding(
                $evidence,
                $template,
                \sprintf('Template layer "%s" expanded to zero concrete layers — %s', $template, $cause),
                $recommendation,
            );
        }

        return $findings;
    }

    /** @return array{string, string} Cause and recommendation. */
    private static function cause(LayerEvidence $evidence, string $template): array
    {
        $templates = $evidence->architecture->templates;
        $taken = $templates->takenFrom($template);
        $excluded = $templates->excludeRemoved($template);
        if ($taken !== []) {
            return [
                'earlier layers own the classes it matches: ' . self::owners($taken) . '.'
                    . ($excluded ? ' Its own "exclude" removed the rest.' : ''),
                'Declare the template before those layers if it should own the classes, or remove it.',
            ];
        }
        if ($excluded) {
            return [
                'its own "exclude" removed every class its criteria match.',
                'Narrow the "exclude", or remove the template if it should own nothing.',
            ];
        }

        return [
            'no class in the analysed codebase '
            . 'matched the template\'s criteria. Common causes: (1) a typo in the template name or '
            . 'pattern, (2) matching classes were filtered out by file discovery (`suppress_paths` / '
            . '`suppress_namespaces` at top level or in rule options), (3) the module disappeared in a '
            . 'recent refactor, or (4) a single-segment capture `{var}` is used where the binding spans '
            . 'multiple namespace segments — try `{var:**}` for cross-segment captures.',
            'Verify the template patterns against the project structure, or remove the template if no longer relevant.',
        ];
    }

    /** @param array<string, non-empty-list<string>> $taken */
    private static function owners(array $taken): string
    {
        return implode('; ', array_map(
            static fn(string $layer, array $classes): string => \sprintf('"%s" took %d (%s)', $layer, \count($classes), DiagnosticSampleList::format($classes)),
            array_keys($taken),
            $taken,
        ));
    }

    private static function finding(LayerEvidence $evidence, string $layer, string $message, string $recommendation): Finding
    {
        $channel = ArchitectureChannels::EMPTY_TEMPLATE_DIAGNOSTIC_NAME;

        return new Finding(
            location: Location::none(),
            subject: MetricSubject::aggregate(SymbolPath::forProject()),
            symbolPath: SymbolPath::forProject(),
            ruleName: $channel,
            code: $channel,
            message: $evidence->message($message . $evidence->architecture->layerWritersSentence()),
            severity: Severity::Error,
            occurrenceKey: OccurrenceKey::semantic(self::OCCURRENCE_KIND, ['view' => $evidence->architecture->name(), 'channel' => $channel, 'layer' => $layer]),
            recommendation: $recommendation,
        );
    }
}
