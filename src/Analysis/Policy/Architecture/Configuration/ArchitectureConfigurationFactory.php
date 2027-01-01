<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Configuration;

use InvalidArgumentException;

use LogicException;
use Qualimetrix\Analysis\Configuration\Contract\Document\ResolvedDocument;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationRefusal;

use Qualimetrix\Analysis\Policy\Architecture\Configuration\Document\SectionSpot;

use Qualimetrix\Analysis\Policy\Architecture\Contract\ArchitectureConfigurationWarning;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ResolvedArchitecturePolicyInterface;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerPolicy;
use Qualimetrix\Analysis\Policy\Architecture\View\NamedView;
use Qualimetrix\Analysis\Policy\Architecture\View\ViewDeclarations;
use Qualimetrix\Analysis\Policy\Architecture\View\ViewDefinition;
use Qualimetrix\Analysis\Policy\Architecture\View\ViewSet;

/**
 * Converts the resolved {@code architecture:} section into a typed
 * {@see ArchitectureFactoryResult} carrying the {@see ViewSet}
 * and any non-fatal warnings.
 *
 * Schema (declaration-order matching, first match wins):
 *
 * ```yaml
 * architecture:
 *   layers:
 *     - name: controller
 *       patterns: ['App\Controller\**']
 *     - name: repository
 *       patterns: ['App\Repository\**']
 *   allow:
 *     controller: [repository]
 *   coverage: ignore
 * ```
 *
 * `layers` is an **ordered list**; the first layer whose patterns match a class
 * FQN owns that class. There is no specificity scoring and no collision
 * detection — order is the user's tool to express intent. See
 * {@see \Qualimetrix\Analysis\Policy\Architecture\Layer\LayerRegistry}.
 *
 * Responsibilities are delegated to focused validators living in
 * {@see \Qualimetrix\Analysis\Policy\Architecture\Configuration}; this class is a
 * thin orchestrator that:
 *
 * 1. Reads the section the configuration engine resolved — keys recognised,
 *    forms judged and layers merged as {@see ArchitectureSection} declares.
 * 2. Runs the validators in a deterministic order
 *    ({@see LayersValidator} → {@see AllowValidator} →
 *    {@see ExactAllowCycleValidator} → {@see CoverageValidator}).
 * 3. Assembles the typed {@see ViewDefinition} and returns it
 *    together with the warning values.
 *
 * Every refusal names the configuration layer that wrote the refused value,
 * through the {@see SectionSpot} it was read from.
 *
 * **Warning delivery.** The factory does not depend on a PSR-3 logger. Architecture
 * reads its section from the resolved Configuration document when
 * RuntimeConfigurator invokes the policy after configuring the user logger. Warning values returned in {@see ArchitectureFactoryResult::$warnings}
 * are then logged immediately by RuntimeConfigurator.
 */
final class ArchitectureConfigurationFactory
{
    private readonly LayersValidator $layersValidator;

    private readonly AllowValidator $allowValidator;

    private readonly CoverageValidator $coverageValidator;

    private readonly ExactAllowCycleValidator $exactAllowCycleValidator;

    public function __construct(
        ?LayersValidator $layersValidator = null,
        ?AllowValidator $allowValidator = null,
        ?CoverageValidator $coverageValidator = null,
        ?ExactAllowCycleValidator $exactAllowCycleValidator = null,
    ) {
        $this->layersValidator = $layersValidator ?? new LayersValidator();
        $this->allowValidator = $allowValidator ?? new AllowValidator();
        $this->coverageValidator = $coverageValidator ?? new CoverageValidator();
        $this->exactAllowCycleValidator = $exactAllowCycleValidator ?? new ExactAllowCycleValidator();
    }

    public function viewsOf(ResolvedArchitecturePolicyInterface $policy): ViewSet
    {
        if (!$policy instanceof ArchitectureFactoryResult) {
            throw new LogicException('ArchitecturePolicy accepts only a policy resolved by its Architecture factory.');
        }

        return $policy->views;
    }

    /**
     * @throws ConfigurationRefusal
     */
    public function fromResolved(ResolvedDocument $document): ArchitectureFactoryResult
    {
        $node = $document->get(ArchitectureSection::KEY);
        $section = ArchitectureSection::resolved($node);
        $limit = CarriedValueForm::maxExpandedLayers($section->child('max_expanded_layers'));
        $warnings = [];
        $views = $this->definitions($section, ViewDeclarations::fromSection($node), $warnings);

        return new ArchitectureFactoryResult(new ViewSet(
            $views,
            $limit,
            $this->layersValidator->entryPoints($section->child('entry_points')),
            $section->child('max_reach_work')->value() ?? ViewSet::DEFAULT_MAX_REACH_WORK,
            $section->child('max_reach_output_bytes')->value() ?? ViewSet::DEFAULT_MAX_REACH_OUTPUT_BYTES,
        ), $warnings);
    }

    /**
     * @param array<string, ViewDeclarations> $declarations
     * @param list<ArchitectureConfigurationWarning> $warnings
     *
     * @return list<ViewDefinition>
     */
    private function definitions(SectionSpot $section, array $declarations, array &$warnings): array
    {
        $named = $section->child('views');
        if (!$named->isWritten()) {
            $default = $this->view('default', $section, $declarations['default'] ?? new ViewDeclarations(), $warnings);
            return $default->isEmpty() ? [] : [$default];
        }

        $definitions = [];
        foreach ($named->keys() as $name) {
            $definitions[$name] = $this->view($name, $named->child($name), $declarations[$name] ?? new ViewDeclarations(), $warnings);
        }
        self::validateRefinements($named, $definitions);

        return array_values($definitions);
    }

    /** @param array<string,ViewDefinition> $definitions */
    private static function validateRefinements(SectionSpot $named, array $definitions): void
    {
        $done = [];
        foreach ($definitions as $name => $definition) {
            $path = [];
            $current = $name;
            while (!isset($done[$current]) && ($parent = $definitions[$current]->refines()) !== null) {
                $path[$current] = \count($path);
                $link = $named->child($current)->child('refines');
                if (!isset($definitions[$parent])) {
                    throw $link->refusal(\sprintf('%s: unknown view "%s".', $link->display(), $parent));
                }
                if (isset($path[$parent])) {
                    $cycle = \array_slice(array_keys($path), $path[$parent]);
                    $links = array_map(static fn(string $view): SectionSpot => $named->child($view)->child('refines'), $cycle);
                    throw SectionSpot::refusalAcross($links, \sprintf(
                        '%s: refinement cycle: %s.',
                        $link->display(),
                        implode(' -> ', [...$cycle, $parent]),
                    ));
                }
                $current = $parent;
            }
            $done += $path;
        }
    }

    /** @param list<ArchitectureConfigurationWarning> $warnings */
    private function view(string $name, SectionSpot $section, ViewDeclarations $declarations, array &$warnings): ViewDefinition
    {
        $layers = $section->child('layers');
        $entries = $this->layersValidator->validate($layers);
        try {
            [$registry, $names] = ViewDefinition::beforeExpansion($entries);
        } catch (InvalidArgumentException $e) {
            throw $layers->refusal(\sprintf('%s: %s', $layers->display(), $e->getMessage()));
        }

        $localWarnings = [];
        $allow = $section->child('allow');
        [$allowEntries, $declarations] = DirectionUsesDecoder::permissions(
            $this->allowValidator,
            $section,
            $names,
            $localWarnings,
            $declarations,
        );
        foreach ($localWarnings as $warning) {
            $warnings[] = new ArchitectureConfigurationWarning($warning->message, ['view' => $name, ...$warning->context]);
        }
        $acyclic = $section->child('acyclic')->value() !== false;
        $provenAcyclic = $acyclic && $this->exactAllowCycleValidator->validate($allowEntries, $allow);

        $coverageSpot = $section->child('coverage');
        $coverage = $this->coverageValidator->validate($coverageSpot);
        $this->coverageValidator->rejectModeWithNothingToJudge($coverage, $entries, $coverageSpot, $layers);
        if ($entries === [] && ($layers->isWritten() || $section->path !== [ArchitectureSection::KEY])) {
            throw $layers->refusal($layers->display() . ' requires at least one layer.');
        }

        $view = new ViewDefinition(
            registry: $registry,
            policy: new LayerPolicy($allowEntries, $provenAcyclic, ReachValidator::bans($section->child('forbid_reach'), $names)),
            coverage: $coverage,
            entries: $entries,
            declarations: $declarations,
            named: $section->path === [ArchitectureSection::KEY] ? null : new NamedView(
                $name,
                $acyclic,
                $section->child('refines')->value(),
            ),
        );
        $this->exactAllowCycleValidator->refuseIdleMark($view->policy(), $view->hasTemplates() ? null : $names, $allow, $section->child('acyclic'));

        return $view;
    }
}
