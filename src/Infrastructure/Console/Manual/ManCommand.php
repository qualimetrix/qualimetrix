<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Manual;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * @qmx-threshold coupling.instability 0.84 -- A console command implements the protocol of the framework and has few incoming readers by design; the finite boundary keeps additional dependencies visible.
 *
 * Prints the manual. Reads nothing of the project: the manual has to answer
 * when its configuration is broken.
 */
#[AsCommand(name: ManualCommandLine::NAME, description: 'Read the built-in manual: rules, configuration keys, commands, formats and guides')]
final class ManCommand extends Command
{
    public function __construct(private readonly ManualDesk $desk)
    {
        parent::__construct();
    }

    /** The last line of the `--help` of every product command. */
    public static function pointerTo(string $command): string
    {
        return 'Manual: ' . ManualCommandLine::ofCommand($command);
    }

    public function run(InputInterface $input, OutputInterface $output): int
    {
        $this->mergeApplicationDefinition();

        return parent::run(OptionWords::in($input, $this->getDefinition()), $output);
    }

    protected function configure(): void
    {
        $this
            ->addArgument('words', InputArgument::IS_ARRAY, 'A name such as complexity.ccn or failOn, after an optional catalog (rule, metric, config, command, format, guide) and before an optional section, or an option such as --fail-on')
            ->addOption('full', null, InputOption::VALUE_NONE, 'Print a long entry whole')
            ->setHelp('Start with `qmx man`. It works offline and does not read the project.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        /** @var list<string> $words */
        $words = $input->getArgument('words');
        $answer = $this->desk->answer($words, $input->getOption('full') === true ? Extent::Whole : Extent::Excerpt);
        $output->write($answer, false, OutputInterface::OUTPUT_RAW | OutputInterface::VERBOSITY_QUIET);

        return self::SUCCESS;
    }
}
