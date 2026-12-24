<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Expectation;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyLocationInterface;
use Qualimetrix\Core\Path\RelativePath;

/** A link's number stands where a line would, so a finding names the exact link it is about. */
final readonly class LinkSite implements DependencyLocationInterface
{
    public function __construct(private RelativePath $file, private int $number) {}

    public function file(): RelativePath
    {
        return $this->file;
    }

    public function line(): int
    {
        return $this->number;
    }

    public function toString(): string
    {
        return 'link ' . $this->number;
    }
}
