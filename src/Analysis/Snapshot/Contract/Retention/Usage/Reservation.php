<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Contract\Retention\Usage;

use Qualimetrix\Analysis\Snapshot\Retention\Charge;

/** One other writer's uncommitted publication, charged at its maximum length. */
final readonly class Reservation extends Charge {}
