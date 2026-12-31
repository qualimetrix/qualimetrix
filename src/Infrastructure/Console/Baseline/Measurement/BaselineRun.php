<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Baseline\Measurement;

use Closure;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationRefusal;

use Qualimetrix\Analysis\Finding\Contract\Channel\FindingChannel;
use Qualimetrix\Analysis\Finding\Contract\Configuration\FindingConfiguration;
use Qualimetrix\Analysis\Policy\Baseline\Contract\BaselineAuditChannels;
use Qualimetrix\Analysis\Run\Contract\Coverage\AnalysisCoverage;
use Qualimetrix\Analysis\Run\Contract\Coverage\IncompleteAnalysisException;
use Qualimetrix\Infrastructure\Console\Baseline\BaselineRunContext;
use Qualimetrix\Infrastructure\Console\Baseline\BaselineRunInterface;
use Qualimetrix\Infrastructure\Console\Baseline\Coverage\BaselineProjectionCoverage;
use Qualimetrix\Infrastructure\Console\Invocation\CommandLineSpelling;
use Qualimetrix\Infrastructure\Console\Invocation\Configuration\ConfigurationInputAdapter;
use Qualimetrix\Infrastructure\Console\RunSetup\Execution\RunConfigurationPreparation;
use Qualimetrix\Infrastructure\Console\RunSetup\Finding\FindingConfigurationPreparation;
use Qualimetrix\Infrastructure\Console\RunSetup\Input\AnalysisInputPathValidator;
use Qualimetrix\Infrastructure\Console\RunSetup\RuntimeConfigurator;
use Qualimetrix\Infrastructure\Console\Terminal\Diagnostics\ErrorStream;
use Qualimetrix\Infrastructure\Console\Terminal\ReportPublication\OutputHelper;
use Qualimetrix\Reporting\Coverage\ReportCoverage;
use Qualimetrix\Reporting\FindingProjection\Contract\ConfiguredFindingExclusionsResolverInterface;
use Qualimetrix\Reporting\FindingProjection\Contract\FindingProjectionOptions;
use Qualimetrix\Reporting\Formatter\Text\CoverageNarrator;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Runs the analysis a baseline command measures against.
 *
 * **The set comes from configuration, never from this command's flags.**
 * None of the five commands declares
 * `--suppress-path`, `--suppress-namespace` or `--no-suppression-annotations`,
 * so there is nothing here to read them from: exclusions arrive through
 * `qmx.yaml` and suppression through the source's own annotations, which is
 * precisely what makes a baseline command and `check` measure one set instead
 * of two that agree only when the same flags were typed twice.
 *
 * The steps are `check`'s own, in `check`'s order — resolve the
 * configuration, configure the runtime from it, discover under
 * `paths.excludes` — because any divergence here would move the set for one
 * side only. {@see MeasuredFindingSet} then applies the stages that define
 * the set itself.
 */
final readonly class BaselineRun implements BaselineRunInterface
{
    public function __construct(
        private RuntimeConfigurator $runtimeConfigurator,
        private MeasuredFindingSet $measuredFindingSet,
        private FindingConfigurationPreparation $ruleInputValidator,
        private ConfigurationInputAdapter $configurationInputAdapter,
        private RunConfigurationPreparation $runConfigurationPreparation,
        private ConfiguredFindingExclusionsResolverInterface $findingExclusionsResolver,
        private ErrorStream $errorStream,
        private BaselineProjectionCoverage $baselineCoverage,
    ) {}

    public function measure(InputInterface $input, OutputInterface $output, Closure $beforeAnalysis): BaselineRunContext
    {
        return $this->collect($input, $output, $beforeAnalysis, null);
    }

    public function explain(InputInterface $input, OutputInterface $output, string $subject): BaselineRunContext
    {
        $protect = OutputHelper::inputProtection($output, $this->errorStream->channels(), CommandLineSpelling::option($input, 'format') ?? 'text');

        return $this->collect($input, $output, $protect, $subject);
    }

    /** @param Closure(Closure(?\Qualimetrix\Core\FileTarget\FileIdentity): ?string): void $beforeAnalysis */
    private function collect(InputInterface $input, OutputInterface $output, Closure $beforeAnalysis, ?string $subject): BaselineRunContext
    {
        $this->runtimeConfigurator->resetRunState();
        $document = $this->configurationInputAdapter->resolve($input);
        if ($subject !== null) {
            $beforeAnalysis($document->fileReadAs(...));
        }
        $runConfiguration = $this->runConfigurationPreparation->resolve($document);
        $beforeAnalysis($runConfiguration->fileReadAs(...));
        $configuration = $runConfiguration->runConfiguration;
        $findingConfiguration = $this->ruleInputValidator->resolve($document);
        $exclusions = $this->findingExclusionsResolver->resolve($document);

        // The same per-run setup `check` performs: memory limit, logger,
        // progress reporter, rule options, feature lifecycle hooks. Without
        // it the analysis below runs under defaults that `check` never uses,
        // and the two would measure different sets on the same project.
        $this->runtimeConfigurator->configure(
            $document,
            $runConfiguration,
            $findingConfiguration,
            $input,
            $output,
            captureExclusions: $subject !== null,
        );
        $this->configurationInputAdapter->writeDiagnostics($document, $output, $findingConfiguration->diagnostics);
        (new AnalysisInputPathValidator())->validate(
            $configuration->paths,
            $document,
            $configuration->projectScope->universe->pathsAuthorship(),
        );

        self::validateAcceptNew($input, $findingConfiguration);

        $run = $this->measuredFindingSet->run(
            $configuration,
            new FindingProjectionOptions(exclusions: $exclusions),
            $subject,
        );

        $coverage = $run->result->measured->coverage;
        if ($subject === null) {
            self::complete($coverage);
        }
        $this->narrateIntentionallyEmpty($coverage, $output);

        $runCoverage = $this->baselineCoverage->forRun($run->result->measured, $configuration);

        return new BaselineRunContext($run, $runCoverage->scope, $configuration->projectRoot, $configuration, $runCoverage);
    }

    /**
     * A partial measured set is not evidence about what disappeared or
     * improved. Stop before deriving a claimed scope or letting any
     * lifecycle command interpret, report candidates from, or mutate a
     * baseline. --force only overrides the recorded-scope guard; it must
     * never turn analysis failure into accepted state.
     */
    private static function complete(AnalysisCoverage $coverage): AnalysisCoverage
    {
        return $coverage->isComplete() ? $coverage : throw new IncompleteAnalysisException($coverage);
    }

    private static function validateAcceptNew(InputInterface $input, FindingConfiguration $findingConfiguration): void
    {
        if (!$input->hasOption('accept-new')) {
            return;
        }
        foreach (CommandLineSpelling::options($input, 'accept-new') as $code) {
            $channel = new FindingChannel($code);
            $declaration = $findingConfiguration->channels?->declarationFor($channel);
            if ($declaration === null || $declaration->isConfigurationError() || $declaration->isChangeEvent() || $code === BaselineAuditChannels::UNUSED_ENTRY) {
                throw ConfigurationRefusal::aboutCommandLineInput(
                    '--accept-new',
                    \sprintf('Channel "%s" cannot be accepted: name an exact declared debt channel.', $code),
                );
            }
        }
    }

    private function narrateIntentionallyEmpty(AnalysisCoverage $coverage, OutputInterface $output): void
    {
        if (!$coverage->isIntentionallyEmpty()) {
            return;
        }
        $this->errorStream->write($output, CoverageNarrator::describe(new ReportCoverage(
            $coverage->discoveredFiles(),
            $coverage->analyzedFilesCount(),
            $coverage->generatedExcludedFilesCount(),
            $coverage->failedFilesCount(),
            excluded: $coverage->excludedCount(),
        )));
    }
}
