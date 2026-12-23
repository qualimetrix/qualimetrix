<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\DependencyModel\Query;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;

/**
 * @phpstan-type Edge array{from: string, to: string, file: string, line: int, kind: string, uncertain: bool, provisional: bool}
 */
final readonly class EdgeSelection
{
    public function __construct(private Membership $membership) {}

    /**
     * @param array<Dependency> $edges
     *
     * @return array{items: list<Edge>, omitted: int, uncertain: bool, provisional: bool}
     */
    public function preview(array $edges, string $from, string $to, int $limit): array
    {
        $matches = [];
        foreach ($edges as $edge) {
            $source = $this->membership->forClass($edge->sourceLogical()->toString());
            $target = $this->membership->forClass($edge->targetLogical()->toString());
            if (isset($source['groups'][$from], $target['groups'][$to])) {
                $matches[] = $edge;
            }
        }
        usort($matches, OccurrenceSite::compare(...));
        $items = [];
        foreach (\array_slice($matches, 0, $limit) as $edge) {
            $site = OccurrenceSite::project($edge);
            $source = $this->membership->forClass($site['from']);
            $target = $this->membership->forClass($site['to']);
            $items[] = $site + [
                'uncertain' => $source['uncertain'] || $target['uncertain'],
                'provisional' => $source['provisional'] || $target['provisional'],
            ];
        }

        return ['items' => $items, 'omitted' => \count($matches) - \count($items)] + $this->membership->coverage();
    }
}
