<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\LayerDeclaration\RequiredRoot;

use Qualimetrix\Analysis\Finding\Contract\Rule\AnalysisContext;
use Qualimetrix\Analysis\Policy\Architecture\Contract\RequiredRootEvidence;

/** Placement work and gaps on other routes cannot change this file's observed state. */
final class RootExceptionStatus
{
    /** @return 'active'|'stale'|'unknown' */
    public static function forFile(AnalysisContext $context, ?RequiredRootEvidence $evidence, string $file): string
    {
        if (!$context->collectionComplete || $context->projectScope->projectSourcesChanged()
            || !isset($evidence->directories['.']) || PhysicalDeclarations::gap($evidence, $file) !== null) {
            return 'unknown';
        }

        return \in_array($evidence->files[$file] ?? null, ['generated', 'omitted'], true) ? 'active' : 'stale';
    }
}
