<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Format\Measurement;

use HashContext;
use UnexpectedValueException;

/** Hash owner tuples before encoding and after decoding, preserving float identity independently of serialize_precision. */
final class MeasurementDigest
{
    private readonly HashContext $hash;
    private int $count = 0;

    public function __construct()
    {
        $this->hash = hash_init('sha256');
    }

    public static function checkValues(mixed $digest, bool $canHaveValues): void
    {
        if (!self::valid($digest)) {
            throw new UnexpectedValueException('Invalid measurement value digest.');
        }
        if ((!$canHaveValues || $digest[0] === 0) && $digest !== (new self())->finish()) {
            throw new UnexpectedValueException('Expected an empty measurement value stream.');
        }
    }

    /** @phpstan-assert-if-true array{int,string} $digest */
    private static function valid(mixed $digest): bool
    {
        return \is_array($digest) && array_is_list($digest) && \count($digest) === 2
            && \is_int($digest[0]) && $digest[0] >= 0 && \is_string($digest[1]) && \strlen($digest[1]) === 32;
    }

    public static function subjectBound(mixed $digest): int
    {
        if (!self::valid($digest)) {
            throw new UnexpectedValueException('Invalid measurement subject digest.');
        }

        return $digest[0];
    }

    /** @param list<mixed> $row */
    public function add(array $row): void
    {
        ++$this->count;
        hash_update($this->hash, serialize($row));
    }

    /** @param array{int,int,int|float,int} $row */
    public function number(array $row): void
    {
        [$subject, $definition, $value, $quality] = $row;
        ++$this->count;
        hash_update($this->hash, pack('JJC', $subject, $definition, $quality));
        hash_update($this->hash, \is_int($value) ? 'i' . pack('J', $value) : (is_nan($value) ? 'n' : 'f' . pack('E', $value)));
    }

    /** @return array{int,string} */
    public function finish(): array
    {
        return [$this->count, hash_final($this->hash, true)];
    }
}
