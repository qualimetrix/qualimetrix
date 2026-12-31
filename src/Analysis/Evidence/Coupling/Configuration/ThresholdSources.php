<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\Coupling\Configuration;

use Qualimetrix\Analysis\Configuration\Contract\Document\ConfiguredValueWriters;
use Qualimetrix\Analysis\Configuration\Contract\Document\ResolvedValueInterface;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationOrigin;

/** Each scalar has its own winning writer, including after a one-axis override. */
final readonly class ThresholdSources
{
    public function __construct(
        public ConfigurationOrigin|string $warning = 'default',
        public ConfigurationOrigin|string $error = 'default',
    ) {}

    public static function resolved(?ResolvedValueInterface $warning, ?ResolvedValueInterface $error): self
    {
        return new self(self::writer($warning), self::writer($error));
    }

    private static function writer(?ResolvedValueInterface $value): ConfigurationOrigin|string
    {
        if ($value === null) {
            return 'default';
        }
        $writers = ConfiguredValueWriters::fromProvenance($value->contributors())->origins;
        return \count($writers) === 1 ? $writers[0] : 'unknown';
    }

    /** @return array{warning: ConfigurationOrigin|string, error: ConfigurationOrigin|string} */
    public function axes(): array
    {
        return ['warning' => $this->warning, 'error' => $this->error];
    }

    public function overridden(int|float|null $warning, int|float|null $error): self
    {
        if ($warning === null && $error === null) {
            return $this;
        }
        return new self($warning === null ? $this->warning : 'override', $error === null ? $this->error : 'override');
    }
}
