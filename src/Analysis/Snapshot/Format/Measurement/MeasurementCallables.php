<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Format\Measurement;

use Closure;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\CallableKind;
use Qualimetrix\Core\Symbol\MetricSubjectCodec;
use UnexpectedValueException;

final class MeasurementCallables
{
    /** @var array<string,int> Class declarations precede callables in the measured stream. */
    private array $ordinals = [];

    /** @param Closure(int):void $checkpoint */
    public function __construct(private readonly Closure $checkpoint) {}

    public function declarations(): int
    {
        return \count($this->ordinals);
    }

    /** @param list<mixed> $metadata */
    public function check(string $kind, string $canonical, array $metadata): void
    {
        [, , $member, , , $ordinal, $callable, $owner, $anonymous] = $metadata;
        if ($kind === 'class') {
            $this->declare($canonical, $ordinal);
        }
        if (!\in_array($kind, ['method', 'function'], true)) {
            if ([$callable, $owner, $anonymous] !== [null, null, false]) {
                throw new UnexpectedValueException('Unexpected callable context.');
            }

            return;
        }
        if (!\is_bool($anonymous) || self::expected($kind, $member) !== CallableKind::tryFrom($callable)) {
            throw new UnexpectedValueException('Invalid callable context.');
        }
        // A named class nested in an anonymous class inherits its anonymous context.
        $owned = $kind === 'method' && !$anonymous;
        if ($owned ? !$this->matches($owner, $metadata) : $owner !== null) {
            throw new UnexpectedValueException('Invalid aggregation owner.');
        }
    }

    private function declare(string $canonical, int $ordinal): void
    {
        $size = \count($this->ordinals);
        if (($size & ($size - 1)) === 0) {
            ($this->checkpoint)(160 * $size);
        }
        if (isset($this->ordinals[$canonical])) {
            throw new UnexpectedValueException('Duplicate measured declaration.');
        }
        $this->ordinals[$canonical] = $ordinal;
    }

    private static function expected(string $kind, string $member): CallableKind
    {
        if ($kind === 'method') {
            return str_contains($member, '::') ? CallableKind::PropertyHook : CallableKind::Method;
        }

        return str_contains($member, '{closure#') ? CallableKind::AnonymousCallable : CallableKind::Function;
    }

    /** @param list<mixed> $metadata */
    private function matches(mixed $owner, array $metadata): bool
    {
        if (!\is_string($owner) || !isset($this->ordinals[$owner])) {
            return false;
        }
        [$namespace, $class, , $file] = $metadata;
        $components = MetricSubjectCodec::encodeClass($namespace, $class);
        $components['collisionOrdinal'] = $this->ordinals[$owner];

        return MetricSubjectCodec::decode($components, RelativePath::fromString($file))->toCanonical() === $owner;
    }
}
