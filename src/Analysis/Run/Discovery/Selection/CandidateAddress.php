<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Discovery\Selection;

use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Core\Path\PathFactory;
use Qualimetrix\Core\Path\RelativePath;

/** Publish the lexical leaf through its physical parent on both selection and recheck. */
final class CandidateAddress
{
    public static function published(string $input, AbsolutePath $root): RelativePath
    {
        return PathFactory::published(AbsolutePath::fromString($input), $root);
    }
}
