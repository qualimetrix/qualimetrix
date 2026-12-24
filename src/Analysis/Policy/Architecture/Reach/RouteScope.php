<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Reach;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Reach\ReachWork;
use Qualimetrix\Analysis\Policy\Architecture\Allow\CaptureBinding;
use Qualimetrix\Analysis\Policy\Architecture\Allow\LayerSelector;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerPolicy;

/**
 * One admissible interior. Unassigned interiors can share searches across bindings.
 *
 * @phpstan-import-type ReachBan from LayerPolicy
 */
final readonly class RouteScope
{
    /**
     * @param array<string,CaptureBinding> $sources
     * @param array<string,true> $targets
     */
    private function __construct(
        private array $sources,
        private array $targets,
        private ?LayerSelector $sharedTarget = null,
    ) {}

    /**
     * @param list<string> $names
     * @param ReachBan $ban
     *
     * @return iterable<self>
     */
    public static function expand(array $names, array $ban, ReachWork $work): iterable
    {
        sort($names, \SORT_STRING);
        $sources = $targets = [];
        foreach ($names as $source) {
            $binding = $ban['from']->matchSource($source);
            if ($binding === null) {
                continue;
            }
            foreach ($names as $target) {
                $work->charge();
                if (!$ban['to']->matchesTarget($target, $binding)) {
                    continue;
                }
                if ($ban['via'] === 'any') {
                    yield new self([$source => $binding], [$target => true]);
                } else {
                    $sources[$source] = $binding;
                    $targets[$target] = true;
                }
            }
        }
        if ($sources !== []) {
            yield new self($sources, $targets, $ban['to']);
        }
    }

    public function connects(string $source, string $target): bool
    {
        return $this->sharedTarget === null || $this->sharedTarget->matchesTarget($target, $this->sources[$source]);
    }

    /** @param non-empty-list<string|null> $owners */
    public function position(array $owners, ReachWork $work): RoutePosition
    {
        // The occurrence scan already covers the first owner at each endpoint.
        $count = \count($owners);
        if ($count > 1) {
            $work->charge($count - 1);
        }
        $source = $target = null;
        $inside = 0;
        foreach ($owners as $owner) {
            if ($owner !== null && isset($this->sources[$owner])) {
                $source = $owner;
            }
            if ($owner !== null && isset($this->targets[$owner])) {
                $target = $owner;
            }
            if ($this->admits($owner)) {
                ++$inside;
            }
        }

        return new RoutePosition($source, $target, $count, $inside);
    }

    private function admits(?string $owner): bool
    {
        return $owner === null || ($this->sharedTarget === null && !isset($this->sources[$owner]) && !isset($this->targets[$owner]));
    }
}
