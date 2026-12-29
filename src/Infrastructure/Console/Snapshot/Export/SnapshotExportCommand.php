<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Snapshot\Export;

use Qualimetrix\Analysis\Snapshot\Contract\Storage\SnapshotSelection;
use Qualimetrix\Infrastructure\Cache\Contract\SnapshotLocation;
use Qualimetrix\Infrastructure\Console\Refusal\RefusalPresenter;
use Qualimetrix\Infrastructure\Console\RunTarget\RunTargetSession;
use Qualimetrix\Infrastructure\Console\Snapshot\Automatic\SnapshotInputs;
use Qualimetrix\Infrastructure\Console\Snapshot\Export\Document\ExportDocument;
use Qualimetrix\Infrastructure\Console\Snapshot\Export\Document\ExportInput;
use Qualimetrix\Infrastructure\Console\Snapshot\SnapshotFailure;
use Qualimetrix\Infrastructure\Console\Snapshot\SnapshotRuntime;
use Qualimetrix\Infrastructure\Console\Snapshot\SnapshotSession;
use Qualimetrix\Infrastructure\Console\Terminal\Diagnostics\ErrorStream;
use Qualimetrix\Reporting\GraphProjection\Contract\DependencyGraphProjectionInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * @qmx-threshold coupling.cbo 21 -- One delivery adapter joins preflight, guarded output and complete DOT or JSON publication.
 * @qmx-threshold coupling.instability 0.900001 -- One delivery adapter joins preflight, guarded output and complete DOT or JSON publication.
 */
#[AsCommand(name: 'snapshot:export', description: 'Preview a snapshot or export complete JSON evidence or a DOT graph')]
final class SnapshotExportCommand extends Command
{
    public function __construct(
        private readonly SnapshotSession $session,
        private readonly RunTargetSession $publication,
        private readonly DependencyGraphProjectionInterface $projection,
        private readonly RefusalPresenter $refusals,
        private readonly ErrorStream $diagnostics,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        ExportInput::configure($this);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $format = $input->getOption('format');

        return $this->publication->run(
            $output,
            \is_string($format) ? $format : null,
            fn(): int => SnapshotRuntime::read(fn(): int => $this->export($input, $output)),
            $input,
        );
    }

    private function export(InputInterface $input, OutputInterface $output): int
    {
        $history = new SnapshotInputs($input, $this->refusals->channels(), $this->session->exhaustionHandler());
        $request = ExportInput::read($input, $this);
        $targets = $this->publication->targets();
        $target = new ExportTarget($targets, $request, $history);
        try {
            $selection = $this->select($input, $output, $target, $history, $request);
        } catch (SnapshotFailure $failure) {
            if ($failure->getCode() < 128) {
                throw $failure;
            }
            if ($failure->getMessage() !== '') {
                $this->refusals->secondaryFailure($output, $failure);
            }

            return $failure->getCode();
        }
        try {
            $this->diagnostics->stopProgress();
            if (!$selection->summary['complete']) {
                return $this->refusals->resourceExhausted($output, $request->format, ExportDocument::incomplete($selection, $request->limit));
            }
            if ($request->dot !== null) {
                $this->dotDiagnostics($output, $selection);
            }
            $chunks = ExportDocument::render($selection, $request, $this->projection, SnapshotSession::limits()->maxBytes);
            $target->publish($output, $chunks);

            return self::SUCCESS;
        } finally {
            $targets->beginCleanup();
            unset($chunks, $selection);
        }
    }

    private function dotDiagnostics(OutputInterface $output, SnapshotSelection $selection): void
    {
        if ($selection->summary['files'] === 0) {
            $this->diagnostics->write($output, ExportDocument::coverage($selection));
        }
        if (isset($selection->summary['warning'])) {
            $this->diagnostics->write($output, '<comment>Warning: ' . OutputFormatter::escape($selection->summary['warning']) . '</comment>');
        }
    }

    private function select(InputInterface $input, OutputInterface $output, ExportTarget $target, SnapshotInputs $history, ExportInput $request): SnapshotSelection
    {
        $files = $history->files ?? throw new SnapshotFailure('Cannot inspect snapshot storage. Check --cache-dir.');
        // DOT belongs to graph projection and is not an analysis report format.
        if ($request->dot !== null && $request->id === null) {
            $input = clone $input;
            $input->setOption('format', 'text');
        }
        $claim = function () use ($output, $target): void {
            foreach ($this->publication->targets()->exposureWarnings() as $warning) {
                $this->diagnostics->write($output, '<comment>Warning: ' . OutputFormatter::escape($warning) . '</comment>');
            }
            $target->claim();
        };

        $targets = $this->publication->targets();
        $runtime = new SnapshotRuntime(
            $files,
            $target->protect(...),
            SnapshotLocation::requireSQLite(...),
            $targets->interruptedSignal(...),
            $targets->beginCleanup(...),
        );

        return $this->session->resolve($runtime, $input, $output, $request->id, $claim);
    }
}
