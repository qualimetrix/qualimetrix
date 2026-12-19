<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\Coupling\Rfc;

use LogicException;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyGraphInterface;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyType;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricRepositoryInterface;
use Qualimetrix\Core\Symbol\CallableKind;
use Qualimetrix\Core\Symbol\ClassNameSpelling;
use Qualimetrix\Core\Symbol\MetricSubject;
use Qualimetrix\Core\Symbol\SymbolInfo;

/** Indexes exact collected declarations without choosing duplicate logical names. */
final class RfcDeclarationIndex
{
    /** @var array<string, RfcDeclarationFacts> */
    private array $declarations = [];

    /** @var array<string, list<RfcDeclarationFacts>> */
    private array $names = [];

    /** @var array<string, list<string>> */
    private array $parents = [];

    private function __construct() {}

    public static function forResponses(DependencyGraphInterface $graph, MetricRepositoryInterface $repository): self
    {
        $index = new self();
        $members = self::members($repository);
        foreach ($repository->allClassDeclarations() as $info) {
            $index->read($info, $repository, $members);
        }
        foreach ($graph->getDeclarationDependencies() as $edge) {
            if ($edge->type === DependencyType::Extends && !$edge->describesNestedAnonymousClass) {
                $index->parents[$edge->source->toCanonical()][] = $edge->target->symbolPath->toString();
            }
        }

        return $index;
    }

    public static function forComposition(DependencyGraphInterface $graph, MetricRepositoryInterface $repository): self
    {
        $index = new self();
        foreach ($graph->getClassLikeDeclarations() as $fact) {
            $index->register(RfcCompositionRows::decode($fact, $repository));
        }
        $remaining = $index->declarations;
        foreach ($repository->allClassDeclarations() as $info) {
            $key = $info->subject?->declarationPath()?->toCanonical();
            if (!isset($remaining[$key])) {
                throw new LogicException("Unexpected RFC declaration: {$key}");
            }
            unset($remaining[$key]);
        }
        if ($remaining !== []) {
            throw new LogicException('Incomplete RFC declaration roster');
        }

        return $index;
    }

    /** @return iterable<RfcDeclarationFacts> */
    public function consumers(DependencyGraphInterface $graph): iterable
    {
        foreach ($graph->getClassLikeDeclarations() as $fact) {
            $consumer = $this->declarations[$fact->declaration->toCanonical()] ?? null;
            if ($consumer !== null && $consumer->uses !== []) {
                yield $consumer;
            }
        }
    }

    public function unique(string $name): ?RfcDeclarationFacts
    {
        $choices = $this->names[ClassNameSpelling::fold($name)] ?? [];

        return \count($choices) === 1 ? $choices[0] : null;
    }

    public function namedReceiver(string $name): RfcDeclarationFacts|string|null
    {
        $choices = $this->names[ClassNameSpelling::fold($name)] ?? [];

        return \count($choices) === 1 ? $choices[0] : ($choices === [] ? $name : null);
    }

    /** @return array<string, RfcDeclarationFacts> Exact declaration key => facts. */
    public function declarations(): array
    {
        return $this->declarations;
    }

    /** @return list<string> */
    public function parents(RfcDeclarationFacts $facts): array
    {
        return $this->parents[$facts->declaration->toCanonical()] ?? [];
    }

    /** @return array<string, array<string, true>> */
    private static function members(MetricRepositoryInterface $repository): array
    {
        $members = [];
        foreach ($repository->allCallables() as $callable) {
            if ($callable->classAggregationOwner !== null && $callable->symbolPath->member !== null) {
                $member = $callable->callableKind === CallableKind::PropertyHook ? $callable->symbolPath->member : strtolower($callable->symbolPath->member);
                $members[$callable->classAggregationOwner->toCanonical()][$member] = true;
            }
        }

        return $members;
    }

    /** @param array<string, array<string, true>> $members */
    private function read(SymbolInfo $info, MetricRepositoryInterface $repository, array $members): void
    {
        $declaration = $info->subject?->declarationPath();
        if ($declaration === null) {
            return;
        }
        $rows = $repository->getSubject(MetricSubject::declaration($declaration))->entries(RfcCollector::FACTS);
        if ($rows === []) {
            return;
        }
        $this->register(new RfcDeclarationFacts($declaration, $rows, $members[$declaration->toCanonical()] ?? []));
    }

    private function register(RfcDeclarationFacts $facts): void
    {
        $declaration = $facts->declaration;
        if (isset($this->declarations[$declaration->toCanonical()])) {
            throw new LogicException('Duplicate RFC declaration');
        }
        $this->declarations[$declaration->toCanonical()] = $facts;
        $this->names[ClassNameSpelling::fold($declaration->logical->toString())][] = $facts;
    }
}
