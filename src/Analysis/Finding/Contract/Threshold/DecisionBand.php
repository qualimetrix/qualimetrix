<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Finding\Contract\Threshold;

/** Numeric axes and their individual writers travel together through selection. */
final readonly class DecisionBand
{
    public int|float $warning;
    public int|float $error;
    public string $warningSource;
    public string $errorSource;

    /**
     * @param array{warning: string, error: string} $sources
     * @param list<string> $includeNamespaces
     */
    public function __construct(
        int|float $warning,
        int|float $error,
        array $sources,
        public ?string $selector = null,
        public ?int $minClassCount = null,
        public ?int $minTypeCount = null,
        public array $includeNamespaces = [],
    ) {
        $this->warning = $warning;
        $this->error = $error;
        $this->warningSource = $sources['warning'];
        $this->errorSource = $sources['error'];
    }

    /** @return array{axis: string, value: int|float, source: string}|null */
    public function next(?string $evaluation): ?array
    {
        if ($evaluation === 'below' && $this->warning < $this->error) {
            return ['axis' => 'warning', 'value' => $this->warning, 'source' => $this->warningSource];
        }

        return $evaluation === 'below' || $evaluation === 'warning'
            ? ['axis' => 'error', 'value' => $this->error, 'source' => $this->errorSource]
            : null;
    }
}
