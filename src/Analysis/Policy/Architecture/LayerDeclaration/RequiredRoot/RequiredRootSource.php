<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\LayerDeclaration\RequiredRoot;

use Qualimetrix\Analysis\Configuration\Contract\Document\Provenance;

final class RequiredRootSource
{
    public static function label(Provenance $writer): string
    {
        $origin = $writer->origin;
        $path = str_replace('\\', '/', $origin->locator() ?? 'configuration');
        while (($parent = $origin->importer()) !== null) {
            $origin = $parent;
        }
        $base = \dirname(str_replace('\\', '/', $origin->locator() ?? 'configuration')) . '/';
        if (str_starts_with($path, $base)) {
            $path = substr($path, \strlen($base));
        }
        if (\strlen($path) > 256 || preg_match('~^(?:/|[A-Za-z]:)|(?:^|/)\.\.(?:/|$)~', $path) !== 0) {
            return 'configuration layer ' . $writer->layerIndex;
        }

        return $path;
    }
}
