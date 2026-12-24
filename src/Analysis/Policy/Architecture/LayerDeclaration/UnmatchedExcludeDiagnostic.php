<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\LayerDeclaration;

use Generator;
use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelDeclaration;
use Qualimetrix\Analysis\Finding\Contract\Channel\FindingChannel;
use Qualimetrix\Analysis\Finding\Contract\Finding;
use Qualimetrix\Analysis\Finding\Contract\Location;
use Qualimetrix\Analysis\Finding\Contract\OccurrenceKey;
use Qualimetrix\Analysis\Finding\Contract\Population\ContextGuard;
use Qualimetrix\Analysis\Finding\Contract\Population\GateInput;
use Qualimetrix\Analysis\Finding\Contract\Population\PopulationGate;
use Qualimetrix\Analysis\Finding\Contract\Population\PopulationIdentity;
use Qualimetrix\Analysis\Finding\Contract\Rule\AnalysisContext;
use Qualimetrix\Analysis\Finding\Contract\Severity;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ArchitectureChannels;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ExcludeSpec;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerDefinition;
use Qualimetrix\Analysis\Policy\Architecture\Layer\TemplateLayerDefinition;
use Qualimetrix\Analysis\Policy\Architecture\Observation\LayerEvidence;
use Qualimetrix\Core\Symbol\MetricSubject;
use Qualimetrix\Core\Symbol\SymbolLevel;
use Qualimetrix\Core\Symbol\SymbolPath;

/**
 * Builds `architecture.unmatched-exclude`: an `exclude:` clause that removed
 * nothing from a layer whose own criteria caught something.
 *
 * The layer is then wider than its declaration asks for, and every verdict
 * about it — which edges it is allowed, what coverage it accounts for — is
 * drawn from that wider set. Which is why the channel exists: the wrong answer
 * is not refused anywhere, it is simply larger than the author asked for.
 *
 * **Why the rule publishes it and not {@see LayerDeclarationValidator}.** A
 * {@see \Qualimetrix\Analysis\Finding\Contract\ConfigurationValidatorInterface}
 * fails the run regardless of `fail_on` and can never be accepted by a
 * baseline. An inert exclude clause is not that: the declaration parses, every
 * layer resolves, and the consequence is a wider layer — ordinary debt a
 * project may accept and pay down. So the finding goes through
 * {@see LayerDeclarationRule} and answers to `fail_on`, `--disable-rule` and the
 * baseline like any other.
 *
 * A separate finding builder for the reason {@see \Qualimetrix\Analysis\Policy\Architecture\LayerViolation\LayerViolationFinding} and
 * {@see \Qualimetrix\Analysis\Policy\Architecture\UnassignedClass\UnassignedClassSummary} were: the rule owns the decision to report,
 * and a finding's own text and severity are a separate subject that would
 * otherwise put the rule over its coupling ceiling.
 *
 * @internal Consumed by {@see LayerDeclarationRule}.
 */
final class UnmatchedExcludeDiagnostic
{
    /**
     * What one finding here is about: the `exclude:` declaration. Without it
     * every finding on this channel shared one baseline identity, so an
     * accepted entry bounded their number and a clause replaced by another
     * inert one passed under it unnoticed.
     */
    private const string OCCURRENCE_KIND = 'inert-layer-exclude-clause';

    /**
     * The severity the channel reports at, and deliberately not
     * {@see \Qualimetrix\Analysis\Policy\Architecture\LayerViolation\LayerViolationOptions::$severity}: that option is documented as
     * the severity of every reported `architecture.layer-violation`, and a
     * project that raises its forbidden edges to `error` has said nothing
     * about how loudly it wants to hear that one of its exclude clauses is
     * inert. Warning is what the signal is — the run's conclusions are wider
     * than asked for, worth stopping a strict pipeline over, but not a
     * configuration that cannot be honoured.
     */
    private const Severity SEVERITY = Severity::Warning;

    /**
     * One finding per **declaration** whose `exclude:` clause never fired
     * even though the layer's positive criteria caught something.
     *
     * **Why "caught something" is part of the predicate.** `exclude:` is
     * evaluated only after the positive criteria succeed
     * ({@see LayerDefinition::matches()}), so a layer nothing matched has an
     * empty exclusion count for a reason that has nothing to do with the
     * clause. Reporting there would restate `architecture.unreachable-layer`
     * about the same layer in different words.
     *
     * A layer declared `pending: true` is skipped for the same reason that
     * diagnostic skips it: its author has said the code does not exist yet.
     *
     * **"Removed nothing" and "could not answer" are two outcomes.** A clause
     * reading `extends`/`implements`/`attributes` cannot be answered about a
     * class whose inheritance chain leaves the analysed paths; the match then
     * stands with the doubt attached. Such a clause has not been shown to make
     * no difference — the class it cannot answer about may be exactly the one
     * it was written for — so a clause with any unanswered evaluation is not
     * called inert, and "drop the clause" is never advised for it. The doubt
     * itself reaches the reader through `architecture.doubted-assignment` and
     * `snapshot:views:assignment` when it bears on an assignment.
     *
     * **Why the declaration and not the instance.** A template layer
     * `domain-{module}` is one `exclude:` clause in the file and N layers
     * after expansion. Judged per instance, a clause that does its work in one
     * module is reported against every module that holds nothing to exclude —
     * and the recommendation, "drop the clause", would break the module where
     * it works. So the counts are summed across the instances one declaration
     * produced: the clause is inert when it removed nothing *anywhere* while
     * matching something *somewhere*, which is the only shape the author can
     * act on. The cost is that a clause working in one module and stale in
     * another is not reported; that is a claim about an instance, and this
     * channel does not make claims about instances.
     *
     * @param string $channelName The rule name the findings publish under, passed
     *                            in rather than read here so the channel's spelling
     *                            keeps its single home on the producer.
     *
     * @return list<Finding>
     */
    public static function forInertClauses(LayerEvidence $evidence, string $channelName, AnalysisContext $context, ChannelDeclaration $populationDeclaration): array
    {
        $findings = [];

        foreach (self::clauses($evidence, $context, $populationDeclaration) as $declaration => $clause) {
            // An excluded binding leaves no concrete layer to carry the count.
            if (!self::isInert($clause) || isset($evidence->architecture->registry()->appliedExcludes[$declaration])) {
                continue;
            }

            $findings[] = self::finding($declaration, $clause, $channelName, $evidence);
        }

        return $findings;
    }

    /**
     * Each `exclude:` clause with its counts summed over every layer the
     * declaration expands to.
     *
     * @return array<string, array{definition: LayerDefinition, matched: int, excluded: int, unanswered: int, instances: int}>
     */
    private static function clauses(LayerEvidence $evidence, AnalysisContext $context, ChannelDeclaration $populationDeclaration): array
    {
        $admitted = self::admittedClauses($evidence, $context, $populationDeclaration);
        if ($admitted === []) {
            return [];
        }

        $matchedCounts = $evidence->matchedCounts();
        $excludedCounts = $evidence->excludedCounts();
        $unansweredCounts = $evidence->unansweredExcludeCounts();

        /** @var array<string, array{definition: LayerDefinition, matched: int, excluded: int, unanswered: int, instances: int}> $clauses */
        $clauses = [];

        foreach ($evidence->architecture->registry()->definitions() as $definition) {
            $declaration = $definition->declarationName();
            if (!isset($admitted[$declaration])) {
                continue;
            }

            $layerName = $definition->name();

            $clauses[$declaration] ??= ['definition' => $definition, 'matched' => 0, 'excluded' => 0, 'unanswered' => 0, 'instances' => 0];
            $clauses[$declaration]['matched'] += $matchedCounts[$layerName] ?? 0;
            $clauses[$declaration]['excluded'] += $excludedCounts[$layerName] ?? 0;
            $clauses[$declaration]['unanswered'] += $unansweredCounts[$layerName] ?? 0;
            ++$clauses[$declaration]['instances'];
        }

        return $clauses;
    }

    /**
     * An empty template still declares a clause. Only static layers can be pending.
     *
     * @return array<string, true>
     */
    private static function admittedClauses(LayerEvidence $evidence, AnalysisContext $context, ChannelDeclaration $populationDeclaration): array
    {
        $admitted = [];
        foreach ($evidence->architecture->entries() as $entry) {
            if ($entry->membership()->exclude === null) {
                continue;
            }

            $name = $entry instanceof TemplateLayerDefinition ? $entry->nameTemplate() : $entry->declarationName();
            if ($context->admit(
                ArchitectureChannels::LAYER_DECLARATION_PRODUCER_NAME,
                new FindingChannel(ArchitectureChannels::UNMATCHED_EXCLUDE_DIAGNOSTIC_NAME),
                SymbolLevel::Project,
                PopulationIdentity::clause($evidence->architecture->name() . ':' . $name),
                $populationDeclaration,
                (static function () use ($context, $entry): Generator {
                    yield GateInput::context('namespaceClaimsJudged', $context->projectScope->judgesNamespaceClaims());
                    yield GateInput::context('excludeClauseActive', $entry instanceof TemplateLayerDefinition || !$entry->lifecycle->isPending());
                })(),
            )) {
                $admitted[$name] = true;
            }
        }

        return $admitted;
    }

    /** @return list<PopulationGate> */
    public static function populationGates(): array
    {
        return [new PopulationGate('active-clause', new FindingChannel(ArchitectureChannels::UNMATCHED_EXCLUDE_DIAGNOSTIC_NAME), SymbolLevel::Project, 'declared-exclude-clause', new ContextGuard('excludeClauseActive'), 'The exclude clause belongs to a pending layer.')];
    }

    /**
     * Caught something, removed nothing, and answered every time it was
     * asked — the one shape of which "the clause makes no difference" has
     * been shown.
     *
     * @param array{definition: LayerDefinition, matched: int, excluded: int, unanswered: int, instances: int} $clause
     */
    private static function isInert(array $clause): bool
    {
        return $clause['matched'] > 0 && $clause['excluded'] === 0 && $clause['unanswered'] === 0;
    }

    /**
     * @param array{definition: LayerDefinition, matched: int, excluded: int, unanswered: int, instances: int} $clause
     */
    private static function finding(string $declaration, array $clause, string $channelName, LayerEvidence $evidence): Finding
    {
        $definition = $clause['definition'];
        $exclude = $definition->membership()->exclude;
        \assert($exclude !== null);

        return new Finding(
            location: Location::none(),
            subject: MetricSubject::aggregate(SymbolPath::forProject()),
            symbolPath: SymbolPath::forProject(),
            ruleName: $channelName,
            code: $channelName,
            message: $evidence->message(\sprintf(
                'The "exclude" clause of layer "%s" (%s) removed no class from %s, while the layer\'s own criteria (%s) matched %d symbol(s). The layer is therefore wider than the declaration asks for, and every verdict about it is drawn from that wider set.%s',
                $declaration,
                self::describe($exclude, $evidence),
                $clause['instances'] > 1
                    ? \sprintf('any of the %d layers the template expanded to', $clause['instances'])
                    : 'it',
                $definition->membership()->describe(),
                $clause['matched'],
                $evidence->architecture->layerWritersSentence(),
            )),
            severity: self::SEVERITY,
            recommendation: \sprintf(
                'Check the exclude criteria against the classes layer "%s" actually holds — "qmx snapshot:views:assignment <class>" shows what a given class matched. Correct the criteria, or drop the "exclude" clause if the classes it was written for are gone.',
                $declaration,
            ),
            occurrenceKey: OccurrenceKey::semantic(self::OCCURRENCE_KIND, ['view' => $evidence->architecture->name(), 'declaration' => $declaration]),
        );
    }

    /**
     * The exclude clause in the same shape
     * {@see \Qualimetrix\Analysis\Policy\Architecture\Layer\MembershipSpec::describe()}
     * renders the positive criteria, so the message reads the two side by
     * side. Written here rather than on {@see ExcludeSpec} because this is its
     * only caller.
     */
    private static function describe(ExcludeSpec $exclude, LayerEvidence $evidence): string
    {
        $segments = [];

        foreach ([
            'patterns' => $exclude->patterns,
            'suffix' => $exclude->suffix,
            'attributes' => $exclude->attributes,
            'member_attributes' => $exclude->memberAttributes,
            'implements' => $exclude->implements,
            'extends' => $exclude->extends,
        ] as $kind => $values) {
            if ($values === []) {
                continue;
            }

            $segments[] = $kind . ': ' . implode(', ', array_map(
                static function (string $value) use ($kind, $evidence): string {
                    $rendered = '"' . $value . '"';
                    $known = $evidence->architecture->registry()->contextFactory()->knownTypes();
                    $suggestion = match ($kind) {
                        'patterns' => $known->suggestedPattern($value),
                        'suffix' => null,
                        default => $known->suggestedSpelling($value),
                    };

                    return $suggestion === null ? $rendered : $rendered . ' (did you mean ' . $suggestion . '?)';
                },
                $values,
            ));
        }

        return implode('; ', $segments);
    }
}
