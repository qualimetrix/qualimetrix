<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Contract\Capture;

enum CaptureRefusal
{
    case Configuration;
    case Installation;
    case InstallationLimit;
    case Observation;
    case Binding;
    case Assignments;
    case Graph;
    case Replay;
}
