<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Format\Measurement\Lookup;

/** Project each validated site once, including subjects with no values. */
interface SubjectProjectionInterface
{
    /** @param array{subject:string,kind:string,file:?string,line:?int} $site */
    public function subject(int $id, ?int $logical, array $site): void;
}
