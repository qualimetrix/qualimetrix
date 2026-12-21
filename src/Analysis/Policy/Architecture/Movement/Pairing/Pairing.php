<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Movement\Pairing;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ClassLikeDeclaration;
use Qualimetrix\Core\Path\RelativePath;

final readonly class Pairing
{
    private function __construct(
        private DeclarationIndex $base,
        private DeclarationIndex $head,
    ) {}

    /**
     * @param list<ClassLikeDeclaration> $base
     * @param list<ClassLikeDeclaration> $head
     * @param array<string, RelativePath|false|null> $changed Right path to admitted rename source, boundary import or ordinary change.
     */
    public static function between(array $base, array $head, array $changed): PairingResult
    {
        $pairing = new self(new DeclarationIndex($base), new DeclarationIndex($head));
        if ($pairing->base->duplicateCount() + $pairing->head->duplicateCount() > 0) {
            return new PairingResult(
                [],
                $pairing->base->duplicateCount(),
                $pairing->head->duplicateCount(),
                $pairing->base->samples(),
                $pairing->head->samples(),
            );
        }

        $sources = [];
        foreach ($changed as $source) {
            if ($source instanceof RelativePath) {
                $sources[$source->value()] = ($sources[$source->value()] ?? 0) + 1;
            }
        }

        $entries = [];
        foreach ($head as $fact) {
            $entries[$fact->declaration->toCanonical()] = $pairing->resolve($fact, $changed, $sources);
        }

        ksort($entries, \SORT_STRING);

        return new PairingResult(array_values($entries));
    }

    /**
     * @param array<string, RelativePath|false|null> $changed
     * @param array<string, int> $sources
     */
    private function resolve(ClassLikeDeclaration $fact, array $changed, array $sources): PairingEntry
    {
        $file = $fact->declaration->file->value();
        $origin = \array_key_exists($file, $changed) ? PairingOrigin::Direct : PairingOrigin::Indirect;
        $match = $this->base->matching($fact);
        if ($match !== null) {
            return new PairingEntry($fact, PairingBasis::FoldedFqn, $origin, $match);
        }

        if ($origin === PairingOrigin::Indirect) {
            return new PairingEntry($fact, PairingBasis::UnmatchedUnchanged, $origin);
        }

        $source = $changed[$file];

        return match ($source) {
            false => new PairingEntry($fact, PairingBasis::BoundaryImport, $origin),
            null => new PairingEntry($fact, PairingBasis::NewDeclaration, $origin),
            default => $this->rename($fact, $source->value(), $sources[$source->value()]),
        };
    }

    private function rename(ClassLikeDeclaration $fact, string $source, int $uses): PairingEntry
    {
        $old = $this->base->onlyDeclaration($source);
        // The entire head reserves its FQN matches, even those visited later.
        if (
            $uses !== 1
            || $old === null
            || $this->head->onlyDeclaration($fact->declaration->file->value()) === null
            || $this->head->matching($old) !== null
        ) {
            return new PairingEntry($fact, PairingBasis::AmbiguousRename, PairingOrigin::Direct);
        }

        if ($old->type !== $fact->type) {
            return new PairingEntry($fact, PairingBasis::ChangedRenameKind, PairingOrigin::Direct);
        }

        return new PairingEntry($fact, PairingBasis::SingleDeclarationRename, PairingOrigin::Direct, $old);
    }
}
