<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Finding\Contract\Control;

use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationOrigin;

/**
 * Numeric axes and their individual writers travel together through selection.
 *
 * @phpstan-type Selection array{mode: string, source: ConfigurationOrigin|string, removed: array<string, ConfigurationOrigin>, selector: ?string}
 */
final readonly class DecisionBand
{
    public ?string $selector;
    public bool $outside;

    /**
     * @param array{warning: ConfigurationOrigin|string, error: ConfigurationOrigin|string} $sources
     * @param list<string> $includeNamespaces
     * @param Selection|null $selection
     */
    public function __construct(
        public int|float $warning,
        public int|float $error,
        public array $sources,
        public ?array $selection = null,
        public ?int $minClassCount = null,
        public ?int $minTypeCount = null,
        public array $includeNamespaces = [],
    ) {
        $this->selector = $selection['selector'] ?? null;
        $this->outside = ($selection['mode'] ?? null) === 'named' && $this->selector === null;
    }

    /** @return array{axis: string, value: int|float, source: ConfigurationOrigin|string}|null */
    public function next(?string $evaluation): ?array
    {
        if ($evaluation === 'below' && $this->warning < $this->error) {
            return ['axis' => 'warning', 'value' => $this->warning, 'source' => $this->sources['warning']];
        }

        return $evaluation === 'below' || $evaluation === 'warning'
            ? ['axis' => 'error', 'value' => $this->error, 'source' => $this->sources['error']]
            : null;
    }
}
