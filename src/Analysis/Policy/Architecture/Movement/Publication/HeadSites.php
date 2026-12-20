<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Movement\Publication;

use LogicException;
use Qualimetrix\Analysis\Finding\Contract\Location;
use Qualimetrix\Analysis\Finding\Contract\Rule\AnalysisContext;
use Qualimetrix\Analysis\Policy\Architecture\Movement\Comparison\MoveObservation;
use Qualimetrix\Analysis\Policy\Architecture\Movement\Comparison\NewObservation;
use WeakMap;

/** Both producers use the same completed head roster. No base position is eligible. */
final readonly class HeadSites
{
    /** @var array<string, int> */
    private array $lines;

    private function __construct(AnalysisContext $context)
    {
        $lines = [];
        foreach ($context->metrics->allClassDeclarations() as $info) {
            $subject = $info->subject ?? throw new LogicException('A class declaration requires an exact subject.');
            if ($info->line !== null) {
                $lines[$subject->toCanonical()] = $info->line;
            }
        }
        $this->lines = $lines;
    }

    public static function forContext(AnalysisContext $context): self
    {
        /** @var WeakMap<AnalysisContext, self> $sites */
        static $sites = new WeakMap();
        return $sites[$context] ??= new self($context);
    }

    public function location(MoveObservation|NewObservation $observation): Location
    {
        $head = $observation->entry->head->declaration;
        $line = $this->lines[$head->toCanonical()] ?? null;
        return new Location($head->file, $line, $observation instanceof NewObservation && $line !== null);
    }
}
