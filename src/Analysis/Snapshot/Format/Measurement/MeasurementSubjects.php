<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Format\Measurement;

use Closure;
use InvalidArgumentException;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\ClassNameSpelling;
use Qualimetrix\Core\Symbol\LogicalClassPath;
use Qualimetrix\Core\Symbol\MetricSubject;
use Qualimetrix\Core\Symbol\MetricSubjectCodec;
use Qualimetrix\Core\Symbol\SymbolPath;
use TypeError;
use UnexpectedValueException;

final class MeasurementSubjects
{
    /** @var array<string,true> */
    private array $missingFiles;
    private readonly MeasurementOverlays $overlays;
    private readonly MeasurementCallables $callables;

    /**
     * @param Closure(int):void $checkpoint
     * @param array{declarationLines:array<string,int>, measuredFiles:array<string,true>} $roster
     * @param array<string,string>|null $names Verified declaration spelling during full replay.
     * @param array<string,string>|null $canonicalByFold Verified graph spelling during a join.
     */
    public function __construct(
        private readonly Closure $checkpoint,
        private readonly array $roster,
        ?array $names,
        ?array $canonicalByFold = null,
    ) {
        $this->missingFiles = $roster['measuredFiles'];
        $this->callables = new MeasurementCallables($checkpoint);
        $this->overlays = new MeasurementOverlays($checkpoint, $names, $canonicalByFold);
    }

    /** @param list<mixed> $metadata */
    public function accept(int $id, string $canonical, string $kind, ?int $logical, array $metadata, ?MeasurementAggregates $aggregates = null): void
    {
        if (\count($metadata) !== 9 || ($kind === 'class') !== ($logical !== null)) {
            throw new UnexpectedValueException('Invalid metric subject shape.');
        }
        try {
            [$namespace, $class, $member, $file, $line, $ordinal] = $metadata;
            $subject = $this->identity($kind, $namespace, $class, $member, $file, $ordinal);
            $path = $subject->toSymbolPath();
            if ([$path->namespace, $path->type, $path->member] !== [$namespace, $class, $member]) {
                throw new UnexpectedValueException('Inconsistent identity components.');
            }
            if ($subject->toCanonical() !== $canonical) {
                throw new UnexpectedValueException('Inconsistent metric identity.');
            }
            $this->site($kind, $canonical, $line);
            $this->callables->check($kind, $canonical, $metadata);
            if (\in_array($kind, ['class', 'logical'], true)) {
                $name = $path->toString();
                $this->overlays->link($id, $logical, $canonical, $name, ClassNameSpelling::fold($name));
            }
            $aggregates?->accept($kind, ClassNameSpelling::fold($path->namespace ?? ''));
        } catch (TypeError|InvalidArgumentException) {
            throw new UnexpectedValueException('Invalid metric subject.');
        }
    }

    private function identity(string $kind, ?string $namespace, ?string $class, ?string $member, ?string $file, ?int $ordinal): MetricSubject
    {
        if ($file !== null && !isset($this->roster['measuredFiles'][$file])) {
            throw new UnexpectedValueException('Unmeasured source in metric subject.');
        }
        if ($kind === 'file') {
            $this->consumeFile($file ?? throw new UnexpectedValueException('Missing measured file.'));
        }
        if ($ordinal === null) {
            return self::aggregate($kind, $namespace, $class, $file);
        }
        $components = array_filter([
            'subjectKind' => 'declaration', 'logicalKind' => $kind, 'namespace' => $namespace,
            'class' => $class, 'member' => $member, 'collisionOrdinal' => $ordinal,
        ], static fn($value): bool => $value !== null);

        return MetricSubjectCodec::decode($components, RelativePath::fromString($file ?? ''));
    }

    private static function aggregate(string $kind, ?string $namespace, ?string $class, ?string $file): MetricSubject
    {
        return match ($kind) {
            'logical' => MetricSubject::logicalClass(new LogicalClassPath(SymbolPath::forClass($namespace ?? '', $class ?? ''))),
            'project' => MetricSubject::aggregate(SymbolPath::forProject()),
            'namespace' => MetricSubject::aggregate(SymbolPath::forNamespace($namespace ?? '')),
            'file' => MetricSubject::aggregate(SymbolPath::forFile(RelativePath::fromString($file ?? ''))),
            default => throw new UnexpectedValueException('Unknown aggregate kind.'),
        };
    }

    private function site(string $kind, string $canonical, ?int $line): void
    {
        if ($line === null && \in_array($kind, ['method', 'function', 'class'], true)) {
            throw new UnexpectedValueException('Missing measured declaration line.');
        }
        if ($line !== null && $line < 1 && \in_array($kind, ['method', 'function', 'class', 'logical'], true)) {
            throw new UnexpectedValueException('Invalid measured declaration line.');
        }
        if ($kind === 'class' && ($this->roster['declarationLines'][$canonical] ?? null) !== $line) {
            throw new UnexpectedValueException('Class measurement contradicts its declaration site.');
        }
    }

    private function consumeFile(string $file): void
    {
        if (!isset($this->missingFiles[$file])) {
            throw new UnexpectedValueException('Duplicate measured file.');
        }
        // The first removal separates the table from the accepted roster.
        if (\count($this->missingFiles) === \count($this->roster['measuredFiles'])) {
            ($this->checkpoint)(96 * \count($this->missingFiles));
        }
        unset($this->missingFiles[$file]);
    }

    public function finish(): void
    {
        $this->checkDeclarations(\count($this->roster['declarationLines']));
        if ($this->missingFiles !== []) {
            throw new UnexpectedValueException('Incomplete measured file set.');
        }
        $this->overlays->finish();
    }

    public function finishClasses(int $expected): void
    {
        $this->checkDeclarations($expected);
        $this->overlays->finish();
    }

    private function checkDeclarations(int $expected): void
    {
        if ($this->callables->declarations() !== $expected) {
            throw new UnexpectedValueException('Incomplete measured declaration set.');
        }
    }
}
