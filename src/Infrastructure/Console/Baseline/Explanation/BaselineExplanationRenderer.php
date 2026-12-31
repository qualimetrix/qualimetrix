<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Baseline\Explanation;

use LogicException;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * @phpstan-import-type Answer from ExplanationAnswer
 * @phpstan-import-type BoundaryRow from ExplanationAnswer
 * @phpstan-import-type CeilingRow from ExplanationAnswer
 * @phpstan-import-type AnnotationRow from ExplanationAnswer
 */
final class BaselineExplanationRenderer
{
    private const array VERDICTS = [
        'accepted' => ' (within accepted level)',
        'worsened' => ' (worsened)',
        'stale' => ' (stale)',
        'not-compared' => ' (not compared)',
        'outside-coverage' => ' (outside coverage)',
        'unmeasured' => ' (unmeasured)',
    ];

    private function __construct() {}

    /** @param Answer $document */
    public static function render(array $document, OutputInterface $output, string $missing): string
    {
        $buffer = new BufferedOutput(OutputInterface::VERBOSITY_NORMAL, $output->isDecorated(), $output->getFormatter());
        if ($document['incompleteReason'] !== null) {
            $buffer->writeln($document['incompleteReason']);
            foreach ($document['reasons'] as $failure) {
                $buffer->writeln($failure['path'] . ': ' . $failure['message'], OutputInterface::OUTPUT_RAW);
            }
        }
        if ($document['status'] === 'empty') {
            $buffer->writeln('Empty selection.');
            self::unidentified($document, $buffer);
        } else {
            self::subject($document, $buffer);
            $decisions = array_column($document['decisions'], null, 'channel');
            foreach ($document['boundaries'] as $row) {
                $decision = $row['configuredThreshold']['state'] === 'decision' ? $decisions[$row['channel']] : null;
                self::boundary($row, $buffer, $decision, $missing, $document['status']);
            }
        }
        $buffer->writeln(\sprintf('<comment>%s</comment>', \Qualimetrix\Core\ProductIdentity::pointerText()));

        return $buffer->fetch();
    }

    /** @param Answer $document */
    private static function subject(array $document, OutputInterface $output): void
    {
        $output->writeln(\sprintf('Subject: <info>%s</info>', $document['subject']));
        if ($document['decisions'] !== [] || $document['complete'] === false) {
            $output->writeln('Scope: ' . implode(', ', $document['scope']) . ' (' . ($document['projectScope'] ?? 'unknown') . ')', OutputInterface::OUTPUT_RAW);
        }
        if ($document['status'] === 'baseline-only') {
            $output->writeln('  <comment>Baseline only: this subject is absent from the current analysis scope or result.</comment>');
        }
        self::unidentified($document, $output);
        if ($document['complete'] === true && $document['boundaries'] === []) {
            $output->writeln('');
            $output->writeln($document['status'] === 'baseline-only'
                ? '  <comment>The baseline names this subject, but no entry forms an applicable boundary.</comment>'
                : '  <comment>Nothing currently reports on this measured subject.</comment>');
        }
    }

    /** @param Answer $document */
    private static function unidentified(array $document, OutputInterface $output): void
    {
        foreach ($document['unidentifiedEntries'] as $entry) {
            $output->writeln('');
            $output->writeln(\sprintf(
                '  <comment>Unreadable baseline entry [%s] (channel %s): %s — %s</comment>',
                $entry['selector'],
                $entry['channel'] ?? '(none)',
                $entry['reason']->description(),
                $entry['detail'],
            ));
        }
    }

    /** @param BoundaryRow $row */
    private static function boundary(array $row, OutputInterface $output, ?ControlExplanation $decision, string $missing, string $status): void
    {
        $output->writeln('');
        $output->writeln(\sprintf('  Channel: <info>%s</info>', $row['channel']));
        if ($row['edge'] !== null) {
            $output->writeln(\sprintf('    Edge: %s', $row['edge']['target']));
        }
        self::renderOccurrence($row, $output);
        if ($decision !== null) {
            foreach ($decision->lines() as $line) {
                $output->writeln('    ' . $line, OutputInterface::OUTPUT_RAW);
            }
        }
        $output->writeln(\sprintf('    baseline:      %s', self::describeBaseline($row['baseline'], $missing, $status, $decision)));
        $now = $row['current'];
        if ($decision !== null) {
            $output->writeln('    coverage:      ' . $now->state . ($now->reason === null ? '' : ' — ' . CurrentReading::describeReason($now->reason)));
            return;
        }
        $configured = $row['configuredThreshold']['value'] ?? null;
        $output->writeln(\sprintf('    now:           %s', CurrentReading::describeCurrent($now, $row['channel'])));
        $output->writeln(\sprintf('    qmx.yaml:      %s', $configured === null ? '(not resolvable from configuration)' : CurrentReading::formatNumber($configured)));
        $output->writeln(\sprintf('    annotation:    %s', self::describeAnnotation($row['annotation'])));
    }

    /** @param BoundaryRow $row */
    private static function renderOccurrence(array $row, OutputInterface $output): void
    {
        if ($row['occurrence'] === null) {
            return;
        }
        $output->writeln(\sprintf('    Occurrence: %s', $row['occurrence']));
        if ($row['view'] !== null) {
            $output->writeln(\sprintf('    View: %s', $row['view']));
        }
        if ($row['locations'] !== []) {
            $output->writeln(\sprintf('    Reported at: %s', implode(', ', $row['locations'])));
        }
    }

    /** @param ?CeilingRow $source */
    private static function describeBaseline(?array $source, string $missing, string $status, ?ControlExplanation $decision): string
    {
        if ($source === null) {
            return $missing;
        }
        $inert = $source['inert'];
        if ($inert !== null) {
            return \sprintf(
                'inert: not compared: %s (%s — %s) [%s]',
                $inert['reason']->value,
                $inert['reason']->description(),
                $inert['detail'],
                $inert['selector'],
            );
        }
        $accepted = $source['ceiling'] ?? throw new LogicException('Applicable baseline requires a ceiling.');
        $level = $decision !== null && $accepted->magnitudes !== null
            ? implode(', ', array_map(ControlExplanation::number(...), $accepted->magnitudes))
            : $accepted->describe();
        return self::verdict($source, $level, $status);
    }

    /** @param CeilingRow $source */
    private static function verdict(array $source, string $level, string $status): string
    {
        $mode = $source['mode'] === 'suppress' ? ' (mode: suppress)' : '';
        if ($source['reason'] === 'outside-selection') {
            return 'recorded ' . $level . $mode . ' (not compared: outside-selection)';
        }
        if ($status === 'incomplete') {
            return 'recorded ' . $level . $mode . ' (not compared: analysis incomplete)';
        }
        if ($source['verdict'] !== 'accepted' && ($mode !== '' || !\in_array($source['verdict'], ['stale', 'worsened'], true))) {
            return 'recorded ' . $level . $mode . (self::VERDICTS[(string) $source['verdict']] ?? ' (not compared)');
        }

        return \sprintf(
            'accepted %s%s%s',
            $level,
            $source['mode'] === 'suppress' ? ' (mode: suppress, accepted whatever is reported)' : '',
            self::VERDICTS[$source['verdict']],
        );
    }

    /** @param ?AnnotationRow $annotation */
    private static function describeAnnotation(?array $annotation): string
    {
        if ($annotation === null) {
            return '(none)';
        }

        return \sprintf(
            '@qmx-threshold %s warning=%s error=%s',
            $annotation['rule'],
            $annotation['warning'] === null ? '(unchanged)' : CurrentReading::formatNumber($annotation['warning']),
            $annotation['error'] === null ? '(unchanged)' : CurrentReading::formatNumber($annotation['error']),
        );
    }

}
