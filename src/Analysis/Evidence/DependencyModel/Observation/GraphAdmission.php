<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\DependencyModel\Observation;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ClassLikeDeclaration;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\GraphInputEvidence;
use Qualimetrix\Analysis\Evidence\DependencyModel\Extraction\DependencyLocation;
use Qualimetrix\Analysis\Evidence\DependencyModel\GraphGrowth;

/** Copy list elements by value so even references in the supplied arrays cannot change later reads. */
final readonly class GraphAdmission
{
    private ReplayBudget $budget;

    public function __construct(int $maxEntries, int $maxBytes, private ?GraphGrowth $growth = null)
    {
        $this->budget = new ReplayBudget($maxEntries, $maxBytes);
    }

    public function admit(GraphInputEvidence $input): ?GraphInputEvidence
    {
        if (!$this->budget->reserve(1, 1)) {
            return null;
        }
        $declarations = $this->declarations($input);
        if ($declarations === null) {
            return null;
        }
        $dependencies = [];
        foreach ($input->dependencies as $position => $edge) {
            $copy = $this->occurrence($edge);
            if ($position !== \count($dependencies) || $copy === null) {
                return null;
            }
            $this->growth?->append($position);
            $dependencies[] = $copy;
        }
        $canonical = $this->canonicalMap($input);
        if ($canonical === null) {
            return null;
        }
        $lookups = $this->lookups($input);

        return $lookups === null ? null : new GraphInputEvidence($dependencies, $declarations, $canonical, $lookups);
    }

    /** @return list<ClassLikeDeclaration>|null */
    private function declarations(GraphInputEvidence $input): ?array
    {
        $declarations = [];
        foreach ($input->declarations as $position => $fact) {
            if ($position !== \count($declarations) || !$this->budget->declaration(\strlen($fact->declaration->file->value()))
                || $fact->declaration->logical->namespace !== $fact->logical->symbolPath->namespace
                || $fact->declaration->logical->type !== $fact->logical->symbolPath->type
                || !$this->budget->endpoint($fact->logical->symbolPath)
                || $fact->declaration->logical->toCanonical() !== $fact->logical->symbolPath->toCanonical()
            ) {
                return null;
            }
            $this->growth?->append($position);
            $declarations[] = $fact;
        }

        return $declarations;
    }

    /** @return array<string, string>|null */
    private function canonicalMap(GraphInputEvidence $input): ?array
    {
        $canonical = [];
        foreach ($input->canonicalByFold as $fold => $name) {
            if (!$this->budget->reserve(3, \strlen($fold)) || !$this->budget->reserve(0, \strlen($name), 3)) {
                return null;
            }
            $this->growth?->index(\count($canonical));
            $canonical[$fold] = $name;
        }

        return $canonical;
    }

    /** @return list<array{string, ?string}>|null */
    private function lookups(GraphInputEvidence $input): ?array
    {
        $result = [];
        foreach ($input->lookups as $position => $row) {
            if ($position !== \count($result) || !array_is_list($row) || \count($row) !== 2) {
                return null;
            }
            [$name, $answer] = $row;
            if (!$this->budget->lookup($name, $answer)) {
                return null;
            }
            $this->growth?->append($position);
            $result[] = [$name, $answer];
        }

        return $result;
    }

    private function occurrence(Dependency $edge): ?Dependency
    {
        $source = $edge->sourceLogical();
        $target = $edge->targetLogical();
        if (!$this->budget->declaration(\strlen($edge->source->file->value()))
            || $edge->source->logical->namespace !== $source->namespace || $edge->source->logical->type !== $source->type
            || !$this->budget->endpoint($source, $target)
            || !$this->budget->endpoint($target, $source) || $edge->source->logical->toCanonical() !== $source->toCanonical()
        ) {
            return null;
        }

        return $this->freezeSite($edge);
    }

    private function freezeSite(Dependency $edge): ?Dependency
    {
        $file = $edge->location->file();
        $line = $edge->location->line();
        // The site and signature flag complete the minimum 100 slots charged by OccurrenceRecord.
        if ($file === null || $line === null || $line < 1 || !$this->budget->reserve(2, \strlen($file->value()))
            || !$file->equals($edge->source->file)
        ) {
            return null;
        }
        if ($edge->location instanceof DependencyLocation) {
            return $edge;
        }

        // An arbitrary location implementation can retain a reader or return a different site later.
        $site = new DependencyLocation($file, $line);
        $nested = $edge->describesNestedAnonymousClass;
        if ($edge->attributeSite !== null) {
            return Dependency::ofAttribute($edge->source, $edge->target, $site, $edge->attributeSite, $nested);
        }
        if ($edge->shape !== null) {
            return Dependency::ofType($edge->source, $edge->target, $edge->type, $site, $edge->shape, isSignature: $edge->isSignature());
        }

        return Dependency::ofClassLike($edge->source, $edge->target, $edge->type, $site, $nested, $edge->interfaceExtends);
    }
}
