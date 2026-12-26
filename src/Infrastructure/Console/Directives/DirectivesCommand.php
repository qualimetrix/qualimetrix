<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Directives;

use LogicException;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationRefusal;
use Qualimetrix\Analysis\Finding\Contract\RuleEnablement;
use Qualimetrix\Analysis\Policy\Inline\Contract\Directive\DirectiveEffect;
use Qualimetrix\Analysis\Policy\Inline\Contract\Directive\DirectiveSweepScope;
use Qualimetrix\Analysis\Run\Contract\DirectiveAudit\DirectiveAuditInterface;
use Qualimetrix\Analysis\Run\Contract\DirectiveAudit\DirectiveAuditReport;
use Qualimetrix\Core\ProductIdentity;
use Qualimetrix\Core\Symbol\SymbolLevel;
use Qualimetrix\Infrastructure\Console\Answer\AnswerDelivery;
use Qualimetrix\Infrastructure\Console\Invocation\CommandDefinition\AnalysisReportCommandDefinition;
use Qualimetrix\Infrastructure\Console\RunSetup\Input\AnalysisPreflight;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * What every `@qmx-ignore` and `@qmx-threshold` in the analysed tree did.
 *
 * Top-level rather than `debug:`, by the criterion in `docs/internal/CLI_CONVENTIONS.md`: it
 * takes source code and produces analysis output. It is not diagnostics of the
 * tool's internals — it is maintenance of the project's own annotations, and
 * the answer it gives is meant for CI.
 *
 * **A verdict is relative to the run that produced it**, and the report says
 * which run that was. A threshold retuning a metric computed over the analysed
 * subgraph — coupling is the standing case — is live over the whole tree and
 * dead over a subdirectory of it, and neither answer is wrong. So the scope
 * belongs to the caller: point the command at what the project actually
 * analyses, not at a slice of it.
 *
 * The universe judged against is everything the rules **produced**, not what a
 * report would have published. `suppress_paths`, `suppress_namespaces` and
 * `suppress_namespace_channels` filter publication; a directive that moves a
 * finding inside an excluded namespace still did something, and calling it dead
 * because a report would not have printed it is the mistake this command exists
 * to avoid making.
 */
#[AsCommand(
    name: 'directives',
    description: 'Report what each inline @qmx directive in the analysed tree actually does',
)]
/** @qmx-threshold coupling.instability 0.913045 -- This subject implements an owner-declared outward protocol with intentionally few incoming readers; the finite boundary preserves visibility of additional dependencies. */
final class DirectivesCommand extends Command
{
    /** A run that failed to parse part of the tree is not entitled to call anything dead. */
    private const int EXIT_INCOMPLETE_RUN = 4;

    /** `1` means "warnings" in this product, and a verdict has no second degree of severity. */
    private const int EXIT_INERT_FOUND = 2;

    public function __construct(
        private readonly DirectiveAuditInterface $directiveAudit,
        private readonly AnalysisPreflight $preflight,
        private readonly AnswerDelivery $delivery,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument(
            'paths',
            InputArgument::IS_ARRAY,
            'Paths to analyse (defaults to the paths configured in qmx.yaml)',
        );

        AnalysisReportCommandDefinition::addOptions($this);

        $this->addOption(
            'sweep',
            null,
            InputOption::VALUE_REQUIRED,
            'How much of the rule layer each counterfactual runs: narrow (default) or full',
            DirectiveSweepScope::Narrow->value,
        );

        AnalysisReportCommandDefinition::addExcludeOption(
            $this,
            'Directories to exclude with exact:, subtree:, or regex: (repeatable). Only check reports an unused selector',
        );
        AnalysisReportCommandDefinition::addCacheOptions($this);
        AnalysisReportCommandDefinition::addWorkersOption($this);
        AnalysisReportCommandDefinition::addMemoryLimitOption($this);

        AnalysisReportCommandDefinition::addSelectionOptions($this)
            ->setHelp(implode("\n", [
                'Answers, for every inline directive in the analysed tree, whether it still',
                'does anything. A `@qmx-ignore` is judged by what it silenced; a',
                '<info>@qmx-threshold</info> is judged by removing it and executing the rules again over',
                "the run's own measurements, which costs one execution per directive.",
                '',
                'Where removing a <info>@qmx-threshold</info> changes no finding, it is a <info>guard</info>',
                'if it only tightens the limit in force without it, and does not fail the',
                'command. If it loosens a boundary or repeats that limit, it is <info>inert</info>.',
                'Directives that hide one another are <info>unmeasured</info>: neither changes a finding',
                'alone, and removing them together does.',
                '',
                'A verdict is relative to the analysed scope, which the report prints. A',
                'threshold on a metric computed over the analysed subgraph — coupling above',
                'all — can be alive over the whole project and dead over one directory of',
                'it. Analyse what the project analyses.',
                '',
                'The question is asked against every finding the rules produced, including',
                'those a report would have dropped through <info>suppress_paths</info>,',
                '<info>suppress_namespaces</info> or <info>suppress_namespace_channels</info>: those suppress',
                'publication, not measurement, and a directive that moved such a finding',
                'did something.',
                '',
                'A <info>@qmx-threshold</info> names one rule, so by default only that rule is',
                "re-executed — <info>--sweep=narrow</info>. <info>--sweep=full</info> re-executes every enabled rule",
                'for the same answer at many times the cost; it exists so the two can be',
                'compared on a real tree: that removing a directive of one rule cannot move',
                "another rule's findings is a claim this project measures rather than assumes,",
                'and a difference between the two scopes is a defect, not a preference.',
                '',
                'Exit codes: <info>0</info> no publishable refusal or observable inert directive,',
                '<info>2</info> at least one publishable refusal or observable inert directive,',
                '<info>3</info> input, configuration, or environment refusal, <info>4</info> incomplete run takes precedence',
                'over those findings, and <info>5</info> if the command itself failed unexpectedly.',
                '',
                'Examples:',
                '  <info>bin/qmx directives src/</info>',
                '  <info>bin/qmx directives src/ --format=json</info>',
            ]));
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        return $this->delivery->deliver($input, $output, fn(string $format): int => $this->answer($input, $output, $format));
    }

    private function answer(InputInterface $input, OutputInterface $output, string $format): int
    {
        $requestedSweep = AnswerDelivery::option($input, 'sweep') ?? '';
        $sweep = DirectiveSweepScope::tryFrom($requestedSweep);

        if ($sweep === null) {
            // Refused before the run rather than defaulted through: an
            // unrecognised value is a caller who asked for a measurement this
            // command cannot make, and answering with the other one would put
            // a scope in the report's header that nobody requested.
            throw ConfigurationRefusal::aboutCommandLineInput(
                '--sweep',
                \sprintf(
                    'Unknown sweep "%s". Supported scopes: %s.',
                    $requestedSweep,
                    implode(', ', array_map(
                        static fn(DirectiveSweepScope $scope): string => $scope->value,
                        DirectiveSweepScope::cases(),
                    )),
                ),
            );
        }

        $prepared = $this->preflight->resolve($input, $output, protectInputs: $this->delivery->inputProtection($output, $format));

        $report = $this->directiveAudit->auditDirectives(
            $prepared->runConfiguration,
            $sweep,
        );

        if ($report->coverage->analyzedFilesCount() === 0 && $report->coverage->isComplete() && !$report->coverage->isIntentionallyEmpty()) {
            // A complete but truly empty selection has no standing to call a
            // tree clean. Named exclusions and generated-only runs are measured
            // intentional empties; failed files take the incomplete exit below.
            throw ConfigurationRefusal::aboutResolvedInput(
                'the configured scope analysed no PHP files, so no directive could be judged',
            );
        }

        $selection = $prepared->findingConfiguration->enablement
            ?? throw new LogicException('Directive auditing requires final rule enablement.');
        $exitCode = self::exitCodeFor($report, $selection);
        $presenter = new DirectiveAuditPresenter($report, $selection);

        if ($format === 'json') {
            $this->delivery->publish($output, $format, $presenter->json($exitCode));
        } else {
            $buffer = new BufferedOutput(OutputInterface::VERBOSITY_NORMAL, $output->isDecorated(), $output->getFormatter());
            $buffer->write($presenter->text(), false, OutputInterface::OUTPUT_RAW);
            $buffer->writeln(\sprintf('<comment>%s</comment>', ProductIdentity::pointerText()));
            $this->delivery->publish($output, $format, $buffer->fetch());
        }

        return $exitCode;
    }

    /**
     * `Overrun`, `Guard` and `Unmeasured` are printed and move nothing: the
     * first is a promise a human has to judge, the second is a stricter
     * limit the author keeps, the third is the absence of an answer.
     *
     * **An `Inert` verdict moves it only where the answer was observable.**
     * Where the addressed rule published no boundary with its finding, an inert
     * directive and one whose raised boundary the value had already passed
     * produce the identical difference — the report says so, and a code that
     * demands the author delete it would be reporting an unasked question as
     * proven debt. That is what `Unmeasured` exists to prevent, and the reason
     * does not change because the shape of the ignorance does.
     */
    private static function exitCodeFor(DirectiveAuditReport $report, RuleEnablement $enablement): int
    {
        if (!$report->coverage->isComplete()) {
            return self::EXIT_INCOMPLETE_RUN;
        }

        foreach ($report->verdicts as $verdict) {
            foreach ($verdict->refusals as $refusal) {
                if ($enablement->publishes($refusal->channel, SymbolLevel::File, $refusal->addressedProducer)) {
                    return self::EXIT_INERT_FOUND;
                }
            }
            if ($verdict->effect === DirectiveEffect::Inert && $verdict->boundaryObservable) {
                return self::EXIT_INERT_FOUND;
            }
        }

        return self::SUCCESS;
    }
}
