<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Contract\Observation\Measurement;

enum MeasurementMode: string
{
    case Full = 'full';
    case None = 'none';
}
