<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Baseline\ChannelRename;

use Qualimetrix\Analysis\Policy\Baseline\ChannelRename\ChannelRenameReport;
use Qualimetrix\Core\ProductIdentity;

use Qualimetrix\Infrastructure\Console\Baseline\BaselineCommand;
use Qualimetrix\Infrastructure\Console\Baseline\Generation\BaselineCaptureReporter;
use Qualimetrix\Infrastructure\Console\Publication\InvocationChannels;
use Qualimetrix\Infrastructure\Console\RunTarget\TargetAccess;
use Qualimetrix\Infrastructure\Console\Terminal\ReportPublication\OutputHelper;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Renders a `baseline:rename-channels` success outcome — a
 * {@see ChannelRenameReport} — in the caller's chosen format.
 *
 * Mirrors {@see BaselineCaptureReporter}: the command resolves and validates
 * `--format` itself, this class only renders what the command already
 * decided to report. A refusal is no longer this class's concern: it is the
 * shared {@see BaselineCommand} ladder's, via
 * {@see \Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationRefusal}
 * and {@see \Qualimetrix\Infrastructure\Console\Refusal\RefusalPresenter} — the
 * same `{error, exit_code, position}` envelope every other machine-readable refusal in
 * this tool uses, rather than this class's own ad hoc `{"error": ...}` shape.
 */
final class ChannelRenameReporter
{
    public static function protectInputs(InputInterface $input, InvocationChannels $channels): void
    {
        foreach (TargetAccess::boundInputs($input) as $file) {
            $channels->protectFile($file->physical());
        }
    }

    public static function prepare(InputInterface $input, OutputInterface $output, InvocationChannels $channels): void
    {
        self::protectInputs($input, $channels);
        OutputHelper::requireAnswer($output, $channels);
    }

    public static function reportAsJson(ChannelRenameReport $report, OutputInterface $output, InvocationChannels $channels): void
    {
        OutputHelper::writeJson($output, self::json($report), $channels);
    }

    public static function reportAsText(ChannelRenameReport $report, OutputInterface $output): void
    {
        $output->writeln(match (true) {
            $report->written => \sprintf(
                '<info>Carried %d of %d entries onto a new channel name.</info>',
                $report->renamedEntries,
                $report->totalEntries,
            ),
            // Accepted rather than refused — a map is written for a vocabulary,
            // and one that declares nothing yet is still a map — but it is not
            // "nothing matched", and a commented-out or truncated map is the
            // likelier cause.
            $report->rowHits === [] => '<info>The map declares no rename (no row after its header); the file is unchanged.</info>',
            default => \sprintf(
                '<info>No entry of the %d in this baseline matched the map; the file is unchanged.</info>',
                $report->totalEntries,
            ),
        });

        foreach ($report->idleRows() as $old) {
            $output->writeln(\sprintf('<comment>Declared rename of "%s" matched no entry.</comment>', $old));
        }

        // "Carried, not dropped" rather than "carried unchanged": only entries
        // with a readable channel (a malformed occurrence/edge, or an
        // already-duplicate identity) are renamed here; an entry that is not
        // an object, has no readable channel, or sits in a non-array block
        // has no channel for the map to act on and passes through unchanged.
        foreach ($report->unreadable as $reason => $count) {
            $output->writeln(\sprintf(
                '<comment>%d entr%s carried rather than dropped, unread by this build, because %s.</comment>',
                $count,
                $count === 1 ? 'y was' : 'ies were',
                $reason,
            ));
        }
    }

    public static function json(ChannelRenameReport $report): string
    {
        return json_encode([
            'meta' => ProductIdentity::meta(gmdate('c')),
            'written' => $report->written,
            'entries' => $report->totalEntries,
            'renamed' => $report->renamedEntries,
            'declared_rows' => \count($report->rowHits),
            // Both are maps; cast so an empty one is `{}` like a full one, not `[]`.
            'rows' => (object) $report->rowHits,
            'idle_rows' => $report->idleRows(),
            'unreadable' => (object) $report->unreadable,
        ], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_PRETTY_PRINT) . "\n";
    }
}
