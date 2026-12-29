<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Contract\Storage;

/** Repeated traversals use independent cursors over one held image. */
interface ImageSessionInterface
{
    public function terminal(): string;

    /** @return iterable<string> */
    public function records(string $section): iterable;

    public function verify(): void;

    /** Check retained heap and the next allocation against the original read allowance. */
    public function checkpoint(int $bytes): void;

    /** A failed consumer invalidates its cursors. Best effort, including repeated calls. */
    public function release(): void;
}
