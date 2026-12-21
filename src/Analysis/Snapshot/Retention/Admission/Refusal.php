<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Retention\Admission;

enum Refusal
{
    case RecordSize;
    case ProtectedProject;
    case ProtectedRoot;
    case ProtectedDirectories;
    case ProjectPressure;
    case DirectoryPressure;
    case RootPressure;
}
