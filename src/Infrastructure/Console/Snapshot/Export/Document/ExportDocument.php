<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Snapshot\Export\Document;

use Qualimetrix\Analysis\Snapshot\Contract\Storage\SnapshotSelection;
use Qualimetrix\Core\ProductIdentity;
use Qualimetrix\Core\SourceText\SourceBytes;
use Qualimetrix\Infrastructure\Console\GraphExport\GraphExportInput;
use Qualimetrix\Infrastructure\Console\Snapshot\History\SnapshotPresenter;
use Qualimetrix\Reporting\Coverage\ReportCoverage;
use Qualimetrix\Reporting\Formatter\Text\CoverageNarrator;
use Qualimetrix\Reporting\GraphProjection\Contract\DependencyGraphProjectionInterface;

final class ExportDocument
{
    public static function coverage(SnapshotSelection $selection): string
    {
        $coverage = $selection->export()['coverage'];
        $failed = \count($selection->summary['failures']);
        $generated = \count($coverage['generatedExcludedFiles']);
        $files = $selection->summary['files'];

        return CoverageNarrator::describe(new ReportCoverage(
            $files + $failed + $generated,
            $files,
            $generated,
            $failed,
            excluded: \count($coverage['excluded']),
        ));
    }

    public static function incomplete(SnapshotSelection $selection, int $limit): string
    {
        $summary = $selection->summary;
        $message = self::coverage($selection) . ' Snapshot ' . $summary['id'] . ' is incomplete. Inspect it with snapshot:show.';
        foreach (\array_slice($summary['failures'], 0, $limit) as [$code, $path]) {
            $message .= "\n" . str_replace('%2F', '/', rawurlencode($path)) . ': ' . $code;
        }

        return \count($summary['failures']) > $limit ? $message . "\nTruncated: more failures available." : $message;
    }

    /** @return iterable<string> */
    public static function render(SnapshotSelection $selection, ExportInput $request, DependencyGraphProjectionInterface $projection, int $maxBytes): iterable
    {
        $summary = $selection->summary;
        $now = time();
        $age = max(0, $now - $summary['created']);
        $regression = $summary['created'] > $now;
        if ($request->format === 'json') {
            $header = [
                'meta' => ProductIdentity::meta(gmdate('c', $now)),
                'id' => $summary['id'],
                'ageSeconds' => $age,
                'status' => $summary['status'],
                'clockRegression' => $regression,
            ];

            return ExportJson::checked(static fn(): array => $header + $selection->export() + $summary, $maxBytes);
        }
        if ($request->dot !== null) {
            $graph = $selection->graph();
            GraphExportInput::assertGraphFiltersBind($projection, $graph, $request->dot);

            return [self::dotHeader($selection, $regression ? 'clock regression' : $age . 's ago'), $projection->project($graph, $request->dot)];
        }
        $header = SnapshotPresenter::render($summary, 'text', $request->limit);
        return [$header, self::preview($selection, $request->limit)];
    }

    private static function dotHeader(SnapshotSelection $selection, string $age): string
    {
        $summary = $selection->summary;
        $status = \sprintf('// %s  %s  %s', $summary['id'], $age, $summary['status']);
        if (isset($summary['reason'])) {
            $status .= ': ' . self::label($summary['reason']);
        }

        return $status . "\n";
    }

    private static function preview(SnapshotSelection $selection, int $limit): string
    {
        $facts = $selection->export();
        $text = '';
        $remaining = $limit;
        foreach ($facts['nodes'] as $node) {
            if ($remaining-- === 0) {
                $text .= "Truncated: more nodes available.\n";
                break;
            }
            $text .= \sprintf("Node: %s (%s)\n", self::label($node['name']), $node['status']);
        }
        foreach ($facts['edges'] as $edge) {
            if ($limit-- === 0) {
                $text .= "Truncated: more edges available.\n";
                break;
            }
            $site = $edge['sites'][0];
            $text .= self::edge($edge['source'], $edge['target'], $site);
        }

        return $text;
    }

    /** @param array{file:string,line:int,kind:string} $site */
    private static function edge(string $source, string $target, array $site): string
    {
        return \sprintf(
            "Edge: %s -> %s (%s at %s:%d)\n",
            self::label($source),
            self::label($target),
            $site['kind'],
            self::label($site['file']),
            $site['line'],
        );
    }

    private static function label(string $value): string
    {
        return json_encode(SourceBytes::escapeInvalid($value), \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES);
    }
}
