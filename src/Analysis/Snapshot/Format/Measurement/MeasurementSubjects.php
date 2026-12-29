<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Format\Measurement;

use Closure;
use InvalidArgumentException;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\CallableKind;
use Qualimetrix\Core\Symbol\LogicalClassPath;
use Qualimetrix\Core\Symbol\MetricSubject;
use Qualimetrix\Core\Symbol\MetricSubjectCodec;
use Qualimetrix\Core\Symbol\SymbolPath;
use TypeError;
use UnexpectedValueException;

final class MeasurementSubjects
{
    /** @var array<string,true> */
    private array $files;
    /** @var array<int,string> */
    private array $logical = [];
    private int $classes = 0;

    /**
     * @param Closure(int):void $checkpoint
     * @param array{declarationLines:array<string,int>, analyzedFiles:list<string>, inspectionFailures:list<string>} $roster
     * @param array<string,string> $names
     */
    public function __construct(private readonly Closure $checkpoint, private readonly array $roster, private readonly array $names)
    {
        $count = \count($roster['analyzedFiles']) + \count($roster['inspectionFailures']);
        $checkpoint(160 * $count);
        $this->files = array_fill_keys([...$roster['analyzedFiles'], ...$roster['inspectionFailures']], true);
    }

    /** @param list<mixed> $metadata */
    public function accept(int $id, string $canonical, string $kind, ?int $logical, array $metadata): void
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
            $this->context($kind, $metadata);
            $this->link($kind, $id, $logical, $canonical, $path);
        } catch (TypeError|InvalidArgumentException) {
            throw new UnexpectedValueException('Invalid metric subject.');
        }
    }

    private function identity(string $kind, ?string $namespace, ?string $class, ?string $member, ?string $file, ?int $ordinal): MetricSubject
    {
        if ($file !== null && !isset($this->files[$file])) {
            throw new UnexpectedValueException('Unmeasured source in metric subject.');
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

    /** @param list<mixed> $metadata */
    private function context(string $kind, array $metadata): void
    {
        [$callable, $owner, $anonymous] = \array_slice($metadata, 6);
        if (!\in_array($kind, ['method', 'function'], true)) {
            if ([$callable, $owner, $anonymous] !== [null, null, false]) {
                throw new UnexpectedValueException('Missing callable context.');
            }

            return;
        }
        $context = CallableKind::tryFrom($callable);
        if ($context === null || !\is_bool($anonymous)) {
            throw new UnexpectedValueException('Invalid callable context.');
        }
        $member = !$anonymous && \in_array($context, [CallableKind::Method, CallableKind::PropertyHook], true);
        if (($owner !== null) !== $member || ($owner !== null && !isset($this->roster['declarationLines'][$owner]))) {
            throw new UnexpectedValueException('Invalid aggregation owner.');
        }
    }

    private function link(string $kind, int $id, ?int $logical, string $canonical, SymbolPath $path): void
    {
        if ($kind === 'logical') {
            $size = \count($this->logical);
            if (($size & ($size - 1)) === 0) {
                ($this->checkpoint)(96 * $size);
            }
            $this->logical[$id] = $path->toString();
        } elseif ($kind === 'class') {
            ++$this->classes;
            $name = $this->logical[$logical] ?? throw new UnexpectedValueException('Missing logical class overlay.');
            if (($this->names[$canonical] ?? null) !== $name) {
                throw new UnexpectedValueException('Wrong logical class overlay.');
            }
        }
    }

    public function finish(): void
    {
        if ($this->classes !== \count($this->roster['declarationLines'])) {
            throw new UnexpectedValueException('Incomplete measured declaration set.');
        }
    }
}
