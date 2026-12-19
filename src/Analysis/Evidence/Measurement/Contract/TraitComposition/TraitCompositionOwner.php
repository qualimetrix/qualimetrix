<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\Measurement\Contract\TraitComposition;

/** Both checks must finish reading their inputs before either can refuse a file. */
enum TraitCompositionOwner: string
{
    case Cohesion = 'cohesion';
    case Rfc = 'rfc';

    public const string FILE_COMPLETION = 'internal.trait-composition-complete';
}
