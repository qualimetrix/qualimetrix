<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\PolicyTest;

use Qualimetrix\Core\ProductIdentity;
use Qualimetrix\Infrastructure\Console\Answer\AnswerDelivery;
use Qualimetrix\Infrastructure\Console\Invocation\CommandDefinition\AnalysisReportCommandDefinition;
use Qualimetrix\Infrastructure\Console\RunSetup\Input\AnalysisPreflight;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Judges links between hypothetical classes by the configured layer policy.
 *
 * @qmx-threshold coupling.instability 0.87 -- A command has the loader and its registration as readers; the finite boundary keeps another dependency visible.
 */
#[AsCommand(
    name: 'architecture:test',
    description: 'Check what the architecture configuration allows and refuses, without source files',
)]
final class PolicyTestCommand extends Command
{
    /** `1` means "warnings" in this product, and an expectation is either met or not. */
    private const int EXIT_NOT_MET = 2;

    public function __construct(
        private readonly AnalysisPreflight $preflight,
        private readonly PolicyTestRun $run,
        private readonly AnswerDelivery $delivery,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('files', InputArgument::IS_ARRAY | InputArgument::REQUIRED, 'YAML files with expectations');
        AnalysisReportCommandDefinition::addOptions($this);
        $this->addOption('fail-on', null, InputOption::VALUE_REQUIRED, 'Minimum severity that counts as a refusal, as in "check": none, warning or error');
        $this->setHelp(implode("\n", [
            'Each entry names classes that need not exist and the answer the policy has to give:',
            '',
            "  - {edge: 'App\\Billing\\Tariff -> App\\Orders\\Order', expect: architecture.layer-violation}",
            "  - {class: 'App\\Billing\\NewRole\\Probe', expect: unassigned}",
            '',
            'An answer that names a rule holds only when the finding would fail <info>check</info>.',
            '',
            'Exit codes: <info>0</info> every expectation is met, <info>2</info> some are not, <info>3</info> input or',
            'configuration refusal, <info>4</info> a reach limit was exhausted, <info>5</info> unexpected failure.',
            '',
            \sprintf('Docs: %s', ProductIdentity::llmsTxtUrl()),
        ]));
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        return $this->delivery->deliver($input, $output, fn(string $format): int => $this->answer($input, $output, $format));
    }

    private function answer(InputInterface $input, OutputInterface $output, string $format): int
    {
        $prepared = $this->preflight->resolve(
            $input,
            $output,
            $this->delivery->inputProtection($output, $format),
        );
        /** @var list<string> $files */
        $files = $input->getArgument('files');
        $report = $this->run->over($files, $prepared->document, $this->preflight->failing($prepared));

        $exitCode = $report->failedExpectations() === 0 ? self::SUCCESS : self::EXIT_NOT_MET;
        $presenter = new PolicyTestPresenter($report);
        $this->delivery->publish($output, $format, $format === 'json' ? $presenter->json($exitCode) : $presenter->text());

        return $exitCode;
    }
}
