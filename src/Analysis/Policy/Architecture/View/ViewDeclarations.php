<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\View;

use Qualimetrix\Analysis\Configuration\Contract\Document\ConfiguredValueWriters;
use Qualimetrix\Analysis\Configuration\Contract\Document\ResolvedMapInterface;
use Qualimetrix\Analysis\Configuration\Contract\Document\ResolvedValueInterface;

/** Authored layer and directory evidence retained across template expansion. */
final readonly class ViewDeclarations
{
    /** @param list<DirectionUse> $directionUses */
    public function __construct(
        public RequiredRoots $requiredRoots = new RequiredRoots(),
        public ?ConfiguredValueWriters $layerWriters = null,
        public array $directionUses = [],
    ) {}

    /** @return array<string, self> */
    public static function fromSection(?ResolvedValueInterface $section): array
    {
        $roots = RequiredRootsDecoder::fromSection($section);
        if (!$section instanceof ResolvedMapInterface) {
            return [];
        }
        $views = $section->get('views');
        $declarations = [];
        foreach ($views instanceof ResolvedMapInterface ? $views->entries() : ['default' => $section] as $name => $view) {
            if ($view instanceof ResolvedMapInterface) {
                $layers = $view->get('layers');
                $declarations[$name] = new self(
                    $roots[$name] ?? new RequiredRoots(),
                    $layers === null ? null : ConfiguredValueWriters::fromProvenance($layers->contributors()),
                );
            }
        }

        return $declarations;
    }
}
