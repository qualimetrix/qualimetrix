<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Query\Graph;

use InvalidArgumentException;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyFactsInterface;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Reach\ReachLimit;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Reach\ReachOutput;
use Qualimetrix\Core\Symbol\DeclarationPath;

/** Count all physical sites, retaining references only for names in the preview. */
final class DeclarationSites
{
    /** @var array<string,array<string,DeclarationPath>> */
    private array $paths = [];
    private int $total = 0;
    private int $shown = 0;

    /**
     * @param list<string> $names
     * @param array<string,int> $lines
     */
    public function __construct(
        DependencyFactsInterface $graph,
        array $names,
        private readonly array $lines,
        private readonly int $limit,
    ) {
        $positions = array_flip($names);
        foreach ($graph->getClassLikeDeclarations() as $fact) {
            $name = $fact->logical->symbolPath->toString();
            if (!isset($positions[$name])) {
                continue;
            }
            $key = $fact->declaration->toCanonical();
            if (!isset($lines[$key])) {
                throw new InvalidArgumentException('Missing snapshot declaration line.');
            }
            ++$this->total;
            if ($positions[$name] < $limit) {
                $this->paths[$name][$key] = $fact->declaration;
            }
        }
    }

    /** @return list<array{declaration:string,file:string,line:int}> */
    public function take(string $name, ReachOutput $output): array
    {
        $paths = $this->paths[$name];
        ksort($paths, \SORT_STRING);
        $sites = [];
        foreach ($paths as $key => $path) {
            if ($this->shown === $this->limit) {
                break;
            }
            $file = $path->file->value();
            try {
                $output->reserveResult([$key, $file]);
            } catch (ReachLimit $failure) {
                if ($this->shown === 0) {
                    throw $failure;
                }

                throw new InvalidArgumentException($failure->getMessage() . ' Lower --limit.', previous: $failure);
            }
            $sites[] = ['declaration' => $key, 'file' => $file, 'line' => $this->lines[$key]];
            ++$this->shown;
        }

        return $sites;
    }

    public function omitted(): int
    {
        return $this->total - $this->shown;
    }
}
