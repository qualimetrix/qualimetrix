<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Allow;

use Qualimetrix\Analysis\Configuration\Contract\Document\Provenance;

/** Match the authored targets before identical bare permissions are coalesced. */
final class DirectionGrants
{
    /** @var array<string, array<string, array{?Provenance, AllowTarget}|false>> */
    private array $exact = [];

    /** @var list<array{LayerSelector, AllowTarget}> */
    private array $patterns = [];

    public function add(LayerSelector $source, AllowTarget $target, ?Provenance $writer = null): void
    {
        if (!$source->isExact() || !$target->target->isExact()) {
            $this->patterns[] = [$source, $target];
            return;
        }

        $from = $source->originalString();
        $to = $target->target->originalString();
        $this->exact[$from][$to] = isset($this->exact[$from][$to]) ? false : [$writer, $target];
    }

    /** @return array{?Provenance, AllowTarget}|null Original target writer and sole grant, if unambiguous. */
    public function unique(string $from, string $to): ?array
    {
        $grant = $this->exact[$from][$to] ?? false;
        if ($grant === false) {
            return null;
        }
        foreach ($this->patterns as [$source, $target]) {
            $binding = $source->matchSource($from);
            if ($binding !== null && $target->target->matchesTarget($to, $target->allowCrossInstance ? CaptureBinding::empty() : $binding)) {
                return null;
            }
        }

        return $grant;
    }
}
