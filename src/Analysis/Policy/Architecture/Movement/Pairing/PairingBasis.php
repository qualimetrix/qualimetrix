<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Movement\Pairing;

enum PairingBasis: string
{
    case FoldedFqn = 'folded-fqn';
    case SingleDeclarationRename = 'single-declaration-rename';
    case NewDeclaration = 'new-declaration';
    case BoundaryImport = 'boundary-import';
    case AmbiguousRename = 'ambiguous-rename';
    case ChangedRenameKind = 'changed-rename-kind';
    case UnmatchedUnchanged = 'unmatched-unchanged';

    public function uncertain(): bool
    {
        return match ($this) {
            self::FoldedFqn, self::SingleDeclarationRename, self::NewDeclaration => false,
            self::BoundaryImport, self::AmbiguousRename, self::ChangedRenameKind, self::UnmatchedUnchanged => true,
        };
    }
}
