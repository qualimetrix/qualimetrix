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
    /** @var array<string,string> */
    private array $logical = [];
    /** @var array<string,bool> */
    private array $linked = [];
    /** @var array<string,true> */
    private array $folds = [];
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
        private readonly ?array $names,
        private readonly ?array $canonicalByFold = null,
    ) {
        $this->missingFiles = $roster['measuredFiles'];
        $this->callables = new MeasurementCallables($checkpoint);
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
            $this->link($kind, $id, $logical, $canonical, $path);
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
        if (\in_array($kind, ['method', 'function', 'class'], true) && ($line === null || $line < 1)) {
            throw new UnexpectedValueException('Missing measured declaration line.');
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

    private function link(string $kind, int $id, ?int $logical, string $canonical, SymbolPath $path): void
    {
        if ($kind === 'logical') {
            $size = \count($this->logical);
            if (($size & ($size - 1)) === 0) {
                ($this->checkpoint)(480 * $size);
            }
            // Sparse IDs must not trigger an unbudgeted packed-to-hash conversion.
            $key = 'logical:' . $id;
            $this->logical[$key] = $path->toString();
            if ($this->names === null) {
                $this->checkSpelling($this->logical[$key]);
            }
            $this->linked[$key] = false;
        } elseif ($logical !== null) {
            $key = 'logical:' . $logical;
            $name = $this->logical[$key] ?? throw new UnexpectedValueException('Missing logical class overlay.');
            $matches = $this->names === null
                ? ClassNameSpelling::fold($path->toString()) === ClassNameSpelling::fold($name)
                : ($this->names[$canonical] ?? null) === $name;
            if (!$matches) {
                throw new UnexpectedValueException('Wrong logical class overlay.');
            }
            $this->linked[$key] = true;
        }
    }

    private function checkSpelling(string $name): void
    {
        ($this->checkpoint)(1024 + \strlen($name));
        $fold = ClassNameSpelling::fold($name);
        if (isset($this->folds[$fold]) || ($this->canonicalByFold !== null && ($this->canonicalByFold[$fold] ?? null) !== $name)) {
            throw new UnexpectedValueException('Invalid logical class spelling.');
        }
        $this->folds[$fold] = true;
    }

    public function finish(): void
    {
        if ($this->callables->declarations() !== \count($this->roster['declarationLines'])) {
            throw new UnexpectedValueException('Incomplete measured declaration set.');
        }
        if ($this->missingFiles !== []) {
            throw new UnexpectedValueException('Incomplete measured file set.');
        }
        if (\in_array(false, $this->linked, true)) {
            throw new UnexpectedValueException('Unlinked logical class overlay.');
        }
    }
}
