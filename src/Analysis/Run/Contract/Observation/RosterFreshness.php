<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Contract\Observation;

use Qualimetrix\Analysis\Run\Contract\Configuration\RunConfiguration;
use Qualimetrix\Analysis\Run\Contract\Discovery\ProjectFilesInterface;
use Qualimetrix\Analysis\Run\Observation\CurrentSelection;

/**
 * Compare one validated roster with the invocation's own project walk.
 *
 * @phpstan-import-type Projection from RosterRecords
 *
 * @phpstan-type Comparison array{status:'fresh'|'stale'|'indeterminate',reason:?string,path:?string}
 */
enum RosterFreshness
{
    case Fast;
    case Verify;

    /**
     * The optional example is a live published name, in source bytes.
     * A fresh roster still needs independent configuration and installation checks.
     *
     * @param Projection $roster
     *
     * @phpstan-impure
     *
     * @return Comparison
     */
    public function compare(RunConfiguration $run, ProjectFilesInterface $files, array $roster, int $maxEntries, int $maxBytes): array
    {
        if (!$roster['reusable'] || $roster['retries'] !== 0 || $roster['removedPaths'] !== [] || $roster['inspectionFailures'] !== []) {
            return ['status' => 'stale', 'reason' => 'proof', 'path' => null];
        }
        $check = new CurrentSelection($run, $this === self::Verify, $maxEntries, $maxBytes);
        [$reason, $path] = $check->compare($files, $roster);

        return self::result($reason, $path);
    }

    /** @return Comparison */
    private static function result(?string $reason, ?string $path): array
    {
        $status = match ($reason) {
            null => 'fresh',
            'discovery', 'unstable', 'unreadable', 'limits' => 'indeterminate',
            default => 'stale',
        };

        return ['status' => $status, 'reason' => $reason, 'path' => $path !== null && \strlen($path) <= 256 ? $path : null];
    }
}
