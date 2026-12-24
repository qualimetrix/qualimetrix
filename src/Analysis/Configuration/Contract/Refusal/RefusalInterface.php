<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Configuration\Contract\Refusal;

use Throwable;

interface RefusalInterface extends Throwable
{
    public function summary(): string;

    public function position(): ?RefusedPosition;

    /** @return non-empty-list<ConfigurationOrigin>|null */
    public function sources(): ?array;

    /**
     * The other refusals the same check raised, in the order they were found.
     * Empty does not mean the rest of the input is sound: a later check has
     * not run.
     *
     * @return list<self>
     */
    public function further(): array;
}
