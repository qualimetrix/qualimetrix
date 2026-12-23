<?php

declare(strict_types=1);

namespace Qualimetrix\Reporting\GraphProjection\Contract;

/**
 * The document shape `snapshot:export --format` renders.
 *
 * The single owner of this two-word vocabulary: {@see GraphProjectionRequest::$format}
 * and {@see \Qualimetrix\Reporting\GraphProjection\DependencyGraphProjector::project()}'s
 * dispatch both read it, so a third format cannot be added to one without the
 * other noticing.
 */
enum GraphExportFormat: string
{
    case Dot = 'dot';
    case Json = 'json';
}
