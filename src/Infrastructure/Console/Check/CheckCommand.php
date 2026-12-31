<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Check;

use Closure;
use LogicException;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationRefusal;
use Qualimetrix\Analysis\Configuration\RetiredSuppressionOptions;
use Qualimetrix\Analysis\Run\Contract\Configuration\RunConfiguration;
use Qualimetrix\Analysis\Run\Contract\Pipeline\AnalysisPipelineInterface;
use Qualimetrix\Analysis\Run\Contract\Pipeline\MetricRequirement;
use Qualimetrix\Infrastructure\Console\CheckScope\CheckScopeResolver;
use Qualimetrix\Infrastructure\Console\Invocation\CommandLineSpelling;
use Qualimetrix\Infrastructure\Console\Invocation\Configuration\ConfigurationInputAdapter;
use Qualimetrix\Infrastructure\Console\RunSetup\Finding\CheckConfigurationResolvers;
use Qualimetrix\Infrastructure\Console\RunSetup\RuntimeConfigurator;
use Qualimetrix\Infrastructure\Console\RunTarget\RunTargetSession;
use Qualimetrix\Infrastructure\Console\Snapshot\Automatic\AutomaticCheck;
use Qualimetrix\Infrastructure\Console\Snapshot\Automatic\AutomaticSnapshot;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Exception\ExceptionInterface as ConsoleExceptionInterface;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'check',
    description: 'Check PHP code for complexity and structural issues',
)]
/**
 * @qmx-threshold coupling.instability 0.923078 -- This subject implements an owner-declared outward protocol with intentionally few incoming readers; the finite boundary preserves visibility of additional dependencies.
 * @qmx-threshold health.cohesion 40.0 -- Independent immutable observations or stateless declaration operations intentionally have no shared instance-field graph; this finite class boundary keeps a further cohesion loss visible.
 */
final class CheckCommand extends Command
{
    /** @var list<string> Rule-specific option names hidden from --help */
    private array $hiddenOptionNames = [];

    public function __construct(
        private readonly AnalysisPipelineInterface $analyzer,
        private readonly RuntimeConfigurator $runtimeConfigurator,
        private readonly \Qualimetrix\Infrastructure\Console\CheckReport\CheckReportDelivery $reportDelivery,
        private readonly \Qualimetrix\Infrastructure\Console\Terminal\Diagnostics\ErrorStream $errorStream,
        private readonly \Qualimetrix\Infrastructure\Console\Invocation\CommandDefinition\CheckCommandDefinition $commandDefinition,
        private readonly CheckScopeResolver $checkScopeResolver,
        private readonly ConfigurationInputAdapter $configurationInputAdapter,
        private readonly CheckConfigurationResolvers $configurationResolvers,
        private readonly RunTargetSession $runTargetSession,
        private readonly AutomaticSnapshot $snapshots,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->hiddenOptionNames = $this->commandDefinition->configure($this);
        $this->setHelp(
            'Run <info>bin/qmx rules</info> to see all available rules and their options.' . "\n"
            . 'Inspect a report subject with <info>bin/qmx baseline:explain \'ns:App\Billing\' --channel=coupling.ce</info>.' . "\n"
            . 'Use <info>--rule-opt=rule-name:option=value</info> to set rule-specific thresholds.' . "\n\n"
            . 'Use <info>--snapshot</info> to save this check without positional paths, Git reports or a baseline.' . "\n"
            . 'The published ID appears on separate stderr at normal verbosity or higher.' . "\n"
            . 'Snapshots use <info>--cache-dir</info> or the user cache directory. YAML cache.dir and --no-cache apply only to AST caching.',
        );
    }

    /**
     * Returns a FilteredInputDefinition that hides rule-specific options
     * from --help output while keeping them functional for input parsing.
     *
     * The Symfony TextDescriptor iterates getDefinition()->getOptions() to render help.
     * FilteredInputDefinition overrides getOptions() to exclude hidden options,
     * while hasOption()/getOption()/getOptionForShortcut() still resolve them normally.
     */
    public function getDefinition(): InputDefinition
    {
        $definition = parent::getDefinition();

        if ($this->hiddenOptionNames === []) {
            return $definition;
        }

        return $this->commandDefinition->filtered($definition, $this->hiddenOptionNames);
    }

    /** @var array<string, string> retired flag => the flag that suppresses findings now */
    private const array RETIRED_SUPPRESSION_FLAGS = [
        '--exclude-path' => '--suppress-path',
        '--exclude-namespace' => '--suppress-namespace',
    ];

    /**
     * Refuses a retired suppression flag by name, with the text and the exit
     * code its config-file twins already use.
     *
     * The flag is not declared in
     * {@see \Qualimetrix\Infrastructure\Console\Invocation\CommandDefinition\CheckCommandDefinition}, which would put it
     * back in `--help` as if it still worked; it is recognized here instead,
     * from the binding failure Symfony already raises for it. Reading the token
     * list ourselves would mean not knowing which token is an option name and
     * which is another option's value: a path literally called
     * `--exclude-path` was refused as a flag, and whether it was refused
     * depended on which of the two equivalent spellings the user wrote it in.
     * The parser knows the difference and names the offending option in its
     * message; anything it did bind is not a retired flag.
     *
     * Refusing on this command and not globally is what keeps
     * `snapshot:export --format=dot --exclude-namespace` available for
     * filtering the graph projection.
     *
     * Symfony's own "option does not exist" names neither the replacement nor
     * the fork, and leaves exit 1, which a CI wrapper reads as "the run fell
     * over" rather than "there is a migration to make".
     */
    public function run(InputInterface $input, OutputInterface $output): int
    {
        $this->errorStream->beginInvocation();
        try {
            return parent::run($input, $output);
        } catch (ConsoleExceptionInterface $e) {
            $this->snapshots->afterBindingFailure($input);
            foreach (self::RETIRED_SUPPRESSION_FLAGS as $retired => $current) {
                if (!str_contains($e->getMessage(), \sprintf('"%s"', $retired))) {
                    continue;
                }

                return $this->runTargetSession->refuseBeforeExecution(
                    $input,
                    $output,
                    self::formatOption($input),
                    ConfigurationRefusal::aboutCommandLineInput(
                        $retired,
                        RetiredSuppressionOptions::refusalText($retired, $current),
                    ),
                );
            }

            throw $e;
        } finally {
            $this->errorStream->endInvocation();
        }
    }

    /**
     * `--format`, read off the raw argv rather than the bound
     * {@see InputInterface}. Symfony's own option-binding failure is exactly
     * what this method exists to survive: {@see self::run()} catches it
     * before `execute()` ever runs, so `getOption()` may not have a value
     * yet. `getParameterOption()` reads the tokens directly and needs no
     * binding. After binding, the last parsed occurrence wins.
     */
    private static function formatOption(InputInterface $input): ?string
    {
        $value = $input->getParameterOption(['--format', '-f'], null);

        return \is_string($value) ? $value : null;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $format = $input->getOption('format');

        return $this->runTargetSession->run($output, \is_string($format) ? $format : null, fn(): int => $this->doExecute($input, $output), $input);
    }

    /**
     * Executes the analysis.
     *
     * Every return after analysis publishes the profile before the rendered answer.
     * Coordinator OOM exits from shutdown and releases unpublished targets.
     * A profile already published before report publication is not rolled back.
     */
    private function doExecute(InputInterface $input, OutputInterface $output): int
    {
        $automatic = $this->snapshots->open($input, $this->analyzer);
        try {
            $conflict = $automatic->inputs->conflict;
            if ($conflict !== null) {
                throw ConfigurationRefusal::aboutCommandLineInput('--snapshot', "Cannot combine --snapshot with {$conflict}.");
            }

            return $this->check($input, $output, $automatic);
        } finally {
            $automatic->close();
        }
    }

    private function check(InputInterface $input, OutputInterface $output, AutomaticCheck $automatic): int
    {
        $this->runtimeConfigurator->resetRunState();

        // The pipeline still judges empty options before delivery checks.
        $document = $this->configurationInputAdapter->resolve($input);

        $this->protectRunInputs($input, $automatic->inputs->including($document->fileReadAs(...)));
        $resolved = $this->configurationResolvers->resolve($document, $this->runTargetSession->targets()->protectInputs(...), $this->runTargetSession->bindReportFormat(...));
        $response = $this->reportDelivery->prepare($input, $output, $this->runTargetSession);
        $runConfiguration = $resolved->run->runConfiguration;
        $findingConfiguration = $resolved->findingConfiguration;
        $findingExclusions = $resolved->findingExclusions;
        $outputFormat = $resolved->outputFormat;
        $requirement = $response->bindFormat($outputFormat) ? MetricRequirement::Required : MetricRequirement::Optional;
        $exitPolicy = $this->configurationInputAdapter->exitPolicy(
            $document,
            $findingConfiguration->channels ?? throw new LogicException('A resolved finding configuration carries its channels.'),
        );

        if ($input->getOption('strict-policy') === true) {
            $refusal = $resolved->strictPolicyRefusal($input, parent::getDefinition(), $this->configurationInputAdapter->ruleAliases(), $document->projectPolicySources());
            if ($refusal !== null) {
                throw ConfigurationRefusal::aboutCommandLineInput('--strict-policy', $refusal);
            }
        }

        // Configure runtime using resolved config
        $this->runtimeConfigurator->configure(
            $document,
            $resolved->run,
            $findingConfiguration,
            $input,
            $output,
        );

        $this->configurationInputAdapter->writeDiagnostics($document, $output, $findingConfiguration->diagnostics);
        if ($output->isVerbose() && $document->appliedSources() !== []) {
            $this->errorStream->write($output, \sprintf(
                '<info>Configuration loaded from: %s</info>',
                implode(', ', $document->appliedSources()),
            ));
        }

        $resolvedScope = $this->checkScopeResolver->resolve(
            $input,
            $runConfiguration,
            $document,
            $output,
            $findingExclusions,
            $outputFormat->value,
            $this->runtimeConfigurator->observation()?->requestProjectionConfirmation($runConfiguration),
        );
        $projectionOptions = $resolvedScope->projectionOptions;
        $this->claimRunTargets($output, $automatic->inputs->beforeClaim(
            $this->runTargetSession->targets()->assertOutsideSnapshotStorage(...),
            $resolved->run->fileReadAs(...),
        ));

        $this->clearCacheIfRequested($input, $output, $resolved->run->cacheConfiguration->directory?->value());

        // Named, and carrying the coverage answer with the paths it is about:
        // rebuilding this positionally lost every field added to the run
        // configuration after the call site was written, silently and once per
        // field.
        $scopedRunConfiguration = $runConfiguration->withProjectScope($resolvedScope->measurement)
            ->withSourceVersions($resolvedScope->scope->sourceVersions())
            ->withNamespaceSuppressionValues(array_map(static fn($pattern) => $pattern->definition, $projectionOptions->exclusions->suppressNamespaces));
        return $response->run(
            fn(RunConfiguration $configuration) => $automatic->analyze(
                $configuration,
                $requirement,
                $this->runTargetSession->targets()->interruptedSignal(...),
                $this->runTargetSession->targets()->beginCleanup(...),
                $output,
                fn() => $this->analyzer->analyze($configuration, $requirement, $resolvedScope->scope->movement),
            ),
            $resolvedScope,
            $projectionOptions,
            $scopedRunConfiguration,
            $outputFormat,
            $exitPolicy,
            $this->configurationInputAdapter->publishedDiagnostics($document, $findingConfiguration->diagnostics),
        );
    }

    private function clearCacheIfRequested(InputInterface $input, OutputInterface $output, ?string $cacheDirectory): void
    {
        if ($this->runTargetSession->clearForCheck($input, $cacheDirectory)) {
            $this->errorStream->write($output, '<info>Cache cleared.</info>');
        }

    }

    private function protectRunInputs(InputInterface $input, Closure $inputFileReadAs): void
    {
        $targets = $this->runTargetSession->targets();
        if (CommandLineSpelling::option($input, 'output') === null) {
            $targets->reportOnStandardOutput();
        }
        $baseline = CommandLineSpelling::option($input, 'baseline');
        if ($baseline !== null && !str_contains($baseline, '://') && is_dir($baseline)) {
            $targets->protectInputs($inputFileReadAs);
            throw ConfigurationRefusal::aboutBaselineFileDocument($baseline, "Baseline path is not a regular file: {$baseline}");
        }
        $targets->protectInputs($inputFileReadAs, $baseline === null ? [] : ['--baseline' => $baseline]);
        $profile = $input->hasOption('profile') ? $input->getOption('profile') : false;
        if ($profile !== null && !\is_bool($profile)) {
            $targets->judge('--profile', CommandLineSpelling::of($profile, '--profile'));
        }
    }

    private function claimRunTargets(OutputInterface $output, Closure $inputFileReadAs): void
    {
        foreach ($this->runTargetSession->targets()->exposureWarnings() as $warning) {
            $this->writeWarning($output, 'Warning: ' . \Symfony\Component\Console\Formatter\OutputFormatter::escape($warning));
        }

        $this->runTargetSession->targets()->claim($inputFileReadAs);
    }

    /**
     * Writes a warning through the run's single error-stream owner, so it
     * cannot land inside a progress frame that is about to erase itself.
     */
    private function writeWarning(OutputInterface $output, string $message): void
    {
        $this->errorStream->write($output, \sprintf('<comment>%s</comment>', $message));
    }

}
