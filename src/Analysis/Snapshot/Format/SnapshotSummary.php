<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Format;

use Generator;
use InvalidArgumentException;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ViewName;
use Qualimetrix\Analysis\Run\Contract\Coverage\AnalysisFailureKind;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\AnalysisObservation;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\InstallLimits;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\ImageSessionInterface;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\SnapshotSelection;
use Qualimetrix\Core\Path\RelativePath;
use UnexpectedValueException;

/**
 * @phpstan-import-type Summary from SnapshotSelection
 */
final class SnapshotSummary
{
    /** @param iterable<list<mixed>> $rows */
    public static function verify(LoadedSnapshot $snapshot, iterable $rows): void
    {
        $expected = self::rows($snapshot->publication, $snapshot);
        foreach ($rows as $row) {
            if ($expected->current() !== $row) {
                throw new UnexpectedValueException('Snapshot summary contradicts the observation.');
            }
            $expected->next();
        }
        if ($expected->valid()) {
            throw new UnexpectedValueException('Incomplete snapshot summary.');
        }
    }

    /** @return Generator<int,list<mixed>> */
    public static function rows(Publication $publication, AnalysisObservation|LoadedSnapshot $snapshot): Generator
    {
        $coverage = $snapshot instanceof AnalysisObservation ? $snapshot->roster->coverage : $snapshot->roster;
        yield [
            'summary', $publication->id, $publication->project, $publication->scope, $publication->build,
            $publication->created, $publication->category->name, $publication->pin,
            \count($coverage['analyzedFiles']), \count($snapshot->graph->input->declarations),
            \count($snapshot->graph->input->dependencies), \count($coverage['failures']),
        ];
        foreach ($snapshot->assignments->viewNames() as $view) {
            yield ['view', $view];
        }
        foreach ($coverage['failures'] as [$path, $code]) {
            yield ['failure', $code, $path];
        }
    }

    /** @return Summary */
    public static function describe(Publication $publication, AnalysisObservation|LoadedSnapshot $snapshot): array
    {
        $coverage = $snapshot instanceof AnalysisObservation ? $snapshot->roster->coverage : $snapshot->roster;
        $failures = [];
        foreach ($coverage['failures'] as [$path, $code]) {
            $failures[] = [$code, $path];
        }

        return [
            'id' => $publication->id,
            'created' => $publication->created,
            'status' => $snapshot instanceof AnalysisObservation ? 'created' : 'fixed snapshot',
            'scope' => $publication->scope,
            'complete' => $failures === [],
            'files' => \count($coverage['analyzedFiles']),
            'declarations' => \count($snapshot->graph->input->declarations),
            'dependencies' => \count($snapshot->graph->input->dependencies),
            'views' => $snapshot->assignments->viewNames(),
            'failures' => $failures,
            'pin' => $publication->pin,
        ];
    }

    /** @return Summary */
    public static function read(ImageSessionInterface $session, Publication $publication, InstallLimits $limits): array
    {
        $header = null;
        $views = $failures = [];
        $previous = null;
        $bytes = 0;
        foreach ($session->records('summary') as $line) {
            $row = RecordLine::decode($line);
            if ($header === null) {
                self::header($row, $publication, $limits->maxEntries);
                $header = $row;
                continue;
            }
            $size = \count($views) + \count($failures);
            if ($size >= $limits->maxEntries) {
                throw new UnexpectedValueException('Too many summary rows.');
            }
            $session->checkpoint(128 * $size);
            if (($row[0] ?? null) === 'view') {
                self::checkView($row, $views, $previous);
                $views[$row[1]] = $row[1];
                $bytes += \strlen($row[1]);
            } else {
                [$code, $path] = self::failure($row, $previous);
                $failures[] = [$code, $path];
                $previous = $path;
                $bytes += \strlen($path);
            }
            if ($bytes > $limits->maxBytes) {
                throw new UnexpectedValueException('Snapshot summary exceeds its byte limit.');
            }
        }
        if ($header === null || \count($failures) !== $header[11]) {
            throw new UnexpectedValueException('Incomplete snapshot summary.');
        }
        $session->checkpoint(32 * \count($views));

        return [
            'id' => $publication->id, 'created' => $publication->created, 'status' => 'fixed snapshot',
            'scope' => $publication->scope, 'complete' => $failures === [], 'files' => $header[8],
            'declarations' => $header[9], 'dependencies' => $header[10], 'views' => array_values($views),
            'failures' => $failures, 'pin' => $publication->pin,
        ];
    }

    /**
     * @param list<mixed> $row
     * @param array<array-key,string> $views
     */
    private static function checkView(array $row, array $views, ?string $previous): void
    {
        if (\count($row) !== 2 || $previous !== null || !\is_string($row[1]) || !ViewName::valid($row[1]) || isset($views[$row[1]])) {
            throw new UnexpectedValueException('Invalid snapshot view.');
        }
    }

    /** @param list<mixed> $row */
    private static function header(array $row, Publication $publication, int $max): void
    {
        if (\count($row) !== 12 || \array_slice($row, 0, 8) !== [
            'summary', $publication->id, $publication->project, $publication->scope, $publication->build,
            $publication->created, $publication->category->name, $publication->pin,
        ]) {
            throw new UnexpectedValueException('Snapshot summary contradicts its terminal.');
        }
        foreach (\array_slice($row, 8) as $count) {
            if (!\is_int($count) || $count < 0 || $count > $max) {
                throw new UnexpectedValueException('Invalid snapshot summary count.');
            }
        }
    }

    /**
     * @param list<mixed> $row
     *
     * @return array{string,string}
     */
    private static function failure(array $row, ?string $previous): array
    {
        if (\count($row) !== 3 || $row[0] !== 'failure' || !\is_string($row[1]) || AnalysisFailureKind::tryFrom($row[1]) === null
            || !\is_string($row[2]) || ($previous !== null && strcmp($previous, $row[2]) >= 0)) {
            throw new UnexpectedValueException('Invalid snapshot failure.');
        }
        self::checkPath($row[2]);

        return [$row[1], $row[2]];
    }

    private static function checkPath(string $path): void
    {
        try {
            if (str_contains($path, "\0") || RelativePath::fromString($path)->value() !== $path) {
                throw new UnexpectedValueException('Invalid snapshot failure path.');
            }
        } catch (InvalidArgumentException $error) {
            throw new UnexpectedValueException('Invalid snapshot failure path.', previous: $error);
        }
    }
}
