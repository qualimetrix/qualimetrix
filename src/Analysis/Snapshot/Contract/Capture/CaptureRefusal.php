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

    /** The case name stays in the text so that a report can be matched to its source. */
    public function describe(): string
    {
        return $this->name . ' (' . match ($this) {
            self::Configuration => 'the configuration could not be identified',
            self::Installation => 'the Composer installation could not be recorded consistently',
            self::InstallationLimit => 'reading the Composer installation exceeded its work limit',
            self::Observation => 'the evidence of the run or its configuration is incomplete, changed or exceeded its work limit',
            self::Binding => 'the run used a different project or policy than the capture',
            self::Assignments => 'recomputing the layer assignments exceeded its work limit, failed on a pattern or disagreed with the run',
            self::Graph => 'recording the dependency graph exceeded its work limit or disagreed with the run',
            self::Replay => 'the recorded evidence did not reproduce the run',
        } . ')';
    }
}
