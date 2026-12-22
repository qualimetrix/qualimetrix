<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\CheckScope;

use Closure;
use Qualimetrix\Analysis\Configuration\Contract\ConfigurationDocument;
use Qualimetrix\Analysis\Run\Contract\Configuration\RunConfiguration;
use Qualimetrix\Infrastructure\Console\CheckScope\Movement\MovementDemand;
use Qualimetrix\Infrastructure\Console\Invocation\CommandLineSpelling;
use Qualimetrix\Infrastructure\Console\RunSetup\Input\AnalysisInputPathValidator;
use Qualimetrix\Infrastructure\Console\RunSetup\Observation\ObservedConfiguration;
use Qualimetrix\Infrastructure\Console\Terminal\Diagnostics\ErrorStream;
use Qualimetrix\Infrastructure\Git\GitReportOptions;
use Qualimetrix\Infrastructure\Git\GitScopeResolver;

use Qualimetrix\Reporting\FindingProjection\Contract\ConfiguredFindingExclusions;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Accepts selected paths and finding projection against one resolved Git scope before analysis.
 *
 * @phpstan-import-type ProjectionConfirmation from ObservedConfiguration
 */
final readonly class CheckScopeResolver
{
    public function __construct(
        private GitScopeResolver $gitScopeResolver,
        private ScopeWarningChecker $scopeWarningChecker,
        private AnalysisInputPathValidator $pathValidator,
        private FindingProjectionOptionsResolver $projectionOptionsResolver,
        private ErrorStream $errorStream,
        private MovementDemand $movement,
    ) {}

    /** @param ProjectionConfirmation|null $confirmProjection */
    public function resolve(
        InputInterface $input,
        RunConfiguration $configuration,
        ConfigurationDocument $document,
        OutputInterface $output,
        ConfiguredFindingExclusions $exclusions,
        ?string $format = null,
        ?Closure $confirmProjection = null,
    ): ResolvedCheckScope {
        $report = CommandLineSpelling::option($input, 'report');
        $selection = $report === null || $report === '' ? null : $this->movement->selection();
        $scope = $this->gitScopeResolver->resolve(
            $report,
            $configuration,
            new GitReportOptions(
                includeParentNamespaces: !(bool) $input->getOption('report-strict'),
                movement: $selection !== null,
                lines: \in_array($format, ['summary', 'text', 'json'], true),
            ),
            $selection,
        );
        $measurement = $scope->request === null ? $configuration->projectScope : ($configuration->projectScope)->narrowTo($scope->paths);
        $warnings = $this->scopeWarningChecker->describe($measurement->uncoveredRoots, $measurement->universe->prunedTargets);
        $this->pathValidator->validate(
            $scope->paths,
            $document,
            $configuration->projectScope->universe->pathsAuthorship(),
        );
        foreach ($warnings as $warning) {
            $this->errorStream->write($output, \sprintf('<comment>Warning: %s</comment>', $warning));
        }
        $projection = $this->projectionOptionsResolver->resolve($exclusions, $input, $scope, $confirmProjection);
        return new ResolvedCheckScope($scope, $warnings, $measurement, $projection);
    }
}
