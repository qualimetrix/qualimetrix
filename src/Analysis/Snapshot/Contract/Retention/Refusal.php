<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Contract\Retention;

enum Refusal
{
    case Unreconciled;
    case RecordSize;
    case ProtectedProject;
    case ProtectedRoot;
    case ProtectedDirectories;
    case ProjectPressure;
    case DirectoryPressure;
    case RootPressure;
}
