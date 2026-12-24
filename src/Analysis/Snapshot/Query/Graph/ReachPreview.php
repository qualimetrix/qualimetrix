<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Query\Graph;

use Closure;
use InvalidArgumentException;
use LogicException;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Reach\ReachLimit;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Reach\ReachOutput;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Reach\ReachTree;

/**
 * Grouping coverage includes omitted names. Witnesses are reconstructed only for displayed rows.
 *
 * @phpstan-import-type Step from ReachTree
 */
final readonly class ReachPreview
{
    public function __construct(private int $limit, private ?Grouping $groups) {}

    /**
     * @param list<string> $names
     *
     * @return array<string,mixed>
     */
    public function consumers(array $names, ReachTree $tree): array
    {
        return $this->rows($names, static function (string $name, ReachOutput $output) use ($tree): array {
            $path = $tree->shortestPath($name, $output) ?? throw new LogicException('Missing consumer witness.');

            return ['steps' => array_map(self::step(...), $path)];
        });
    }

    /**
     * @param Step $step
     *
     * @return array{from:string,to:string,file:string,line:int,kind:string}
     */
    private static function step(array $step): array
    {
        $edge = $step['edge'];

        return [
            'from' => $step['from'],
            'to' => $step['to'],
            'file' => $edge->source->file->value(),
            'line' => $edge->location->line() ?? throw new InvalidArgumentException('Missing snapshot dependency line.'),
            'kind' => $step['kind'],
        ];
    }

    /**
     * @param list<string> $names
     *
     * @return array<string,mixed>
     */
    public function unreached(array $names, DeclarationSites $sites): array
    {
        $rows = $this->rows($names, static fn(string $name, ReachOutput $output): array => ['sites' => $sites->take($name, $output)]);

        return $rows + ['omittedSites' => $sites->omitted()];
    }

    /**
     * @param list<string> $names
     * @param Closure(string,ReachOutput):array<string,mixed> $evidence
     *
     * @return array<string,mixed>
     */
    private function rows(array $names, Closure $evidence): array
    {
        $output = ReachOutput::preview();
        $items = [];
        foreach ($names as $position => $name) {
            $this->groups?->reached($name);
            if ($position >= $this->limit) {
                continue;
            }
            try {
                $output->reserveResult([$name]);
                $items[] = ['name' => $name] + $this->annotation($name, $output) + $evidence($name, $output);
            } catch (ReachLimit $failure) {
                if ($position === 0 || $failure->dimension === 'work') {
                    throw $failure;
                }

                throw new InvalidArgumentException($failure->getMessage() . ' Lower --limit.', previous: $failure);
            }
        }

        return [
            'limitations' => 'Static analysis only. Every declared implementation of a referenced type counts as reached, wired or not. DI, reflection, events, string references and out-of-scope tests may hide uses.',
            'items' => $items,
            'omitted' => \count($names) - \count($items),
        ] + ($this->groups?->coverage() ?? []);
    }

    /** @return array<string,mixed> */
    private function annotation(string $name, ReachOutput $output): array
    {
        if ($this->groups === null) {
            return [];
        }
        $membership = $this->groups->membership($name);
        foreach ($membership['groups'] as $label) {
            $output->reserveText($label);
        }

        return ['groups' => $membership['groups'] === [] ? [null] : $membership['groups']] + $membership;
    }
}
