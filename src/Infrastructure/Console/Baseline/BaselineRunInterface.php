<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Baseline;

use Closure;
use InvalidArgumentException;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationRefusal;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * The one way a baseline command obtains the set it measures.
 *
 * Every baseline command that measures resolves configuration, configures the runtime and
 * runs the analysis in exactly the same way; only what they then do with the
 * findings differs. Naming that shared half is what keeps "one
 * measured set" true across commands rather than true several times over by
 * coincidence.
 *
 * It is an interface so a command can be exercised against a known set of
 * findings without a real runtime: the commands' own behaviour — refusals,
 * scope guards, what they write — is what their tests are about, and running
 * a parser over fixtures to reach it would test the pipeline instead.
 */
interface BaselineRunInterface
{
    /** Read-only: coverage failures remain part of the measured answer. */
    public function explain(InputInterface $input, OutputInterface $output, string $subject): BaselineRunContext;

    /**
     * Resolves configuration from the command's input, prepares the runtime,
     * and analyses the configured paths.
     *
     * `$beforeAnalysis` is called once the run resolves, before anything is
     * analysed, with the question which file the run reads — a configuration
     * file, the Composer manifest or an analysed source — has an identity:
     * where a command that writes refuses a destination it must not replace.
     *
     * @param Closure(Closure(?\Qualimetrix\Core\FileTarget\FileIdentity): ?string): void $beforeAnalysis
     *
     * @throws ConfigurationRefusal when the configuration cannot be read or prepared, or when
     *                              `$beforeAnalysis` refuses the command's baseline file
     * @throws InvalidArgumentException when a requested path does not exist
     */
    public function measure(InputInterface $input, OutputInterface $output, Closure $beforeAnalysis): BaselineRunContext;
}
