<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Format\Measurement;

use HashContext;

/** Hash owner tuples before encoding and after decoding, preserving float identity independently of serialize_precision. */
final class MeasurementDigest
{
    private readonly HashContext $hash;
    private int $count = 0;

    public function __construct()
    {
        $this->hash = hash_init('sha256');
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
