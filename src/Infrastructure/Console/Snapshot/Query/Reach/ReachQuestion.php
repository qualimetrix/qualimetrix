<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Snapshot\Query\Reach;

use Closure;
use InvalidArgumentException;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Reach\ReachLimit;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ViewName;

/** Rules shared by static reach questions, which name views and search under a work limit of their own. */
final class ReachQuestion
{
    /** @param array<string,mixed> $arguments */
    public static function validate(array $arguments): void
    {
        $by = $arguments['by'];
        $grouped = str_starts_with($by, 'view:') && ViewName::valid(substr($by, 5));
        if (!$grouped && !\in_array($by, ['entry-point', 'class'], true)) {
            throw new InvalidArgumentException('Expected --by=entry-point, class or view:<name>.');
        }
        if (!ViewName::valid($arguments['view'] ?? 'default')) {
            throw new InvalidArgumentException('Expected a valid --view name.');
        }
    }

    /**
     * @param Closure():array<string,mixed> $question
     * @param array<string,mixed> $summary
     *
     * @return array<string,mixed>
     */
    public static function ask(Closure $question, array $summary): array
    {
        try {
            return $question();
        } catch (ReachLimit $failure) {
            $advice = match (true) {
                $failure->dimension === 'work' => 'Increase --max-reach-work.',
                $summary['complete'] => 'The first result exceeds the preview. Inspect the graph with snapshot:export ' . $summary['id'] . ' --format=json.',
                default => 'The first result exceeds the preview. Full graph export requires complete collection.',
            };

            throw new InvalidArgumentException($failure->getMessage() . ' ' . $advice, previous: $failure);
        }
    }
}
