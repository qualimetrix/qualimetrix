<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Query\Metrics;

/** Counts before any architectural filter or preview limit. */
final class RankPopulation
{
    private const array QUALITY = ['exact' => 0, 'unknown' => 0, 'lower-bound' => 0, 'saturated' => 0];

    private int $population = 0;
    private int $missing = 0;
    private int $nonfinite = 0;
    /** @var array<string,int> */
    private array $finite = self::QUALITY;
    /** @var array<string,int> */
    private array $eligible = self::QUALITY;

    public function __construct(private readonly int|float|null $minimum) {}

    public function accepts(string $status, string $quality, int|float|null $value): bool
    {
        ++$this->population;
        if ($status === 'missing') {
            ++$this->missing;

            return false;
        }
        if ($value === null) {
            ++$this->nonfinite;

            return false;
        }
        ++$this->finite[$quality];
        if ($this->minimum !== null && RecordedNumber::compare($value, $this->minimum) < 0) {
            return false;
        }
        ++$this->eligible[$quality];

        return true;
    }

    /** @return array<string,mixed> */
    public function totals(): array
    {
        $inconclusive = [];
        foreach (['unknown', 'lower-bound', 'saturated'] as $quality) {
            $inconclusive[$quality] = $this->finite[$quality] - $this->eligible[$quality];
        }

        return [
            'population' => $this->population,
            'missing' => $this->missing,
            'nonfinite' => $this->nonfinite,
            'finite' => array_sum($this->finite),
            'quality' => $this->finite,
            'eligible' => array_sum($this->eligible),
            'eligibleQuality' => $this->eligible,
            'inconclusive' => array_sum($inconclusive),
            'inconclusiveQuality' => $inconclusive,
        ];
    }
}
