<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Profile;

use InvalidArgumentException;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationRefusal;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\RefusalInterface;
use Qualimetrix\Analysis\Run\Contract\Coverage\IncompleteAnalysisException;
use Qualimetrix\Core\Environment\EnvironmentFailureInterface;
use Qualimetrix\Infrastructure\Console\Exhaustion\ReachFailure;
use Qualimetrix\Infrastructure\Console\Invocation\CommandLineSpelling;
use Qualimetrix\Infrastructure\Console\Refusal\EnvironmentRefusal;

use Qualimetrix\Infrastructure\Console\RunTarget\RunTargets;
use Qualimetrix\Infrastructure\Console\Terminal\Diagnostics\ErrorStream;
use Qualimetrix\Infrastructure\Profiler\Contract\ProfileFormat;
use Qualimetrix\Infrastructure\Profiler\Contract\ProfileReportInterface;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Handles profiling output: summary to stderr or export to file.
 *
 * An export that cannot happen is refused, never reported beside a finished
 * run: {@see self::refuseImpossibleExport()} before analysis, and a typed
 * refusal from {@see self::present()} when the write itself fails. Check
 * publishes this profile before its rendered report, so a failed export
 * replaces the report with the run's refusal envelope.
 */
final class ProfilePresenter
{
    public static function failureOutcome(Throwable $failure): string
    {
        if ($failure instanceof IncompleteAnalysisException || ReachFailure::analysis($failure) !== null) {
            return 'incomplete';
        }
        return $failure instanceof RefusalInterface || $failure instanceof EnvironmentFailureInterface || $failure instanceof InvalidArgumentException ? 'refused' : 'internal';
    }

    public function __construct(
        private readonly ProfileReportInterface $profileReport,
        private readonly ErrorStream $errorStream,
        private readonly \Qualimetrix\Core\Profiler\Contract\ProfilerInterface $profiler,
        private readonly ProfileSummaryRenderer $profileRenderer = new ProfileSummaryRenderer(),
    ) {}

    /**
     * Refuses, before any analysis runs, a `--profile-format` outside the
     * closed set and a `--profile` target that cannot be written.
     *
     * The format is judged whenever the option is written, even without
     * `--profile`: a value outside the set is wrong wherever it stands. The
     * target is judged before the run claims it.
     */
    public static function refuseImpossibleExport(InputInterface $input): void
    {
        self::format($input);

        $target = self::exportTarget($input);
        if ($target === null) {
            return;
        }

        if (trim($target) === '') {
            throw self::refusal(
                '--profile',
                'Option --profile was written with an empty value ("--profile="). '
                . 'Name a file to export to, or write --profile alone for a summary on stderr.',
            );
        }

        RunTargets::judgement('--profile', $target);
    }

    /**
     * Outputs profiling results if profiling was enabled.
     *
     * @throws EnvironmentRefusal when the claimed export target cannot be written
     */
    public function outcome(InputInterface $input, OutputInterface $output, RunTargets $runTargets, string $outcome): void
    {
        $this->profiler->start('run.outcome', 'outcome', ['outcome' => $outcome]);
        $this->profiler->stop('run.outcome');
        $this->present($input, $output, $runTargets);
    }

    public function present(InputInterface $input, OutputInterface $output, RunTargets $runTargets): void
    {
        $output = $this->errorStream->writer($output);
        if (!$this->profileReport->isEnabled()) {
            return;
        }

        $target = self::exportTarget($input);

        // If --profile without value, output summary to stderr
        if ($target === null) {
            $summary = $this->profileRenderer->render($this->profileReport->summary());
            $output->writeln('', OutputInterface::OUTPUT_NORMAL | OutputInterface::VERBOSITY_NORMAL);
            $output->writeln($summary, OutputInterface::OUTPUT_NORMAL | OutputInterface::VERBOSITY_NORMAL);

            return;
        }

        $runTargets->write('--profile', $this->profileReport->export(self::format($input) ?? ProfileFormat::Json));

        $output->writeln(
            \sprintf('<info>Profile exported to %s</info>', $target),
            OutputInterface::OUTPUT_NORMAL | OutputInterface::VERBOSITY_NORMAL,
        );
    }

    /**
     * The file `--profile` names; null when the option was not written, or
     * written alone — which an array input spells `true` rather than null.
     */
    private static function exportTarget(InputInterface $input): ?string
    {
        $value = $input->hasOption('profile') ? $input->getOption('profile') : false;

        return $value === false || $value === null || $value === true
            ? null
            : CommandLineSpelling::of($value, '--profile');
    }

    private static function format(InputInterface $input): ?ProfileFormat
    {
        $value = CommandLineSpelling::option($input, 'profile-format');
        if ($value === null) {
            return null;
        }

        return ProfileFormat::tryFrom($value) ?? throw self::refusal('--profile-format', \sprintf(
            'Invalid value "%s" for --profile-format. Expected one of: %s.',
            $value,
            implode(', ', array_map(static fn(ProfileFormat $case): string => $case->value, ProfileFormat::cases())),
        ));
    }

    private static function refusal(string $option, string $summary): ConfigurationRefusal
    {
        return ConfigurationRefusal::aboutCommandLineInput($option, $summary);
    }
}
