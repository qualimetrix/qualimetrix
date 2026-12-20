<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Movement\Comparison;

use Qualimetrix\Analysis\Policy\Architecture\Movement\Pairing\PairingEntry;

final readonly class MoveObservation
{
    public ?string $before;

    public ?string $after;

    public bool $uncertain;

    public function __construct(
        public PairingEntry $entry,
        public string $view,
        string|false|null $before,
        string|false|null $after,
    ) {
        $this->uncertain = $before === false || $after === false;
        $this->before = $before === false ? null : $before;
        $this->after = $after === false ? null : $after;
    }
}
