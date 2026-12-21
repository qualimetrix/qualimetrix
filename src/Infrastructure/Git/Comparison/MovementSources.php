<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Git\Comparison;

use Qualimetrix\Analysis\Policy\Architecture\Contract\Movement\MovementSelection;
use Qualimetrix\Analysis\Run\Contract\Movement\MovementRequest;
use Qualimetrix\Analysis\Run\Contract\Movement\SourceChange;
use Qualimetrix\Analysis\Run\Contract\Movement\SourceSide;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Core\Path\PathFactory;
use Qualimetrix\Infrastructure\Git\Base\GitBaseSource;
use Qualimetrix\Infrastructure\Git\ChangeListing\ChangeStatus;
use Qualimetrix\Infrastructure\Git\Diff\Record\DiffSide;

/** Project each side independently: an outbound rename still removes a local source. */
final readonly class MovementSources
{
    private function __construct(private AbsolutePath $root, private AbsolutePath $projectRoot) {}

    public static function request(GitComparison $comparison, AbsolutePath $projectRoot, MovementSelection $selection): MovementRequest
    {
        $sources = new self($comparison->root, $projectRoot);

        return new MovementRequest($selection, new GitBaseSource($comparison->root), $sources->changes($comparison));
    }

    /** @return list<SourceChange>|null */
    private function changes(GitComparison $comparison): ?array
    {
        if ($comparison->movement === null) {
            return null;
        }

        $changes = [];
        foreach ($comparison->movement as $pair) {
            $status = ChangeStatus::tryFrom($pair->status);
            if ($status === null) {
                return null;
            }
            $previous = $status === ChangeStatus::Copied ? null : $this->side($pair->left);
            $current = $this->side($pair->right);
            if ($previous !== null || $current !== null) {
                $changes[] = new SourceChange($previous, $current, $status === ChangeStatus::Renamed);
            }
        }

        return $changes;
    }

    private function side(?DiffSide $side): ?SourceSide
    {
        if ($side === null || !str_ends_with($side->path, '.php')) {
            return null;
        }
        $path = PathFactory::gitRelative($side->path, $this->root, $this->projectRoot);
        if ($path === null) {
            return null;
        }

        return new SourceSide(
            $path,
            $side->id === null ? null : new BlobVersion($side->id),
            \in_array($side->mode, ['100644', '100755'], true),
        );
    }
}
