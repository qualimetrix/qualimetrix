<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Discovery\Selection;

use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Core\Path\RelativePath;

/** All named file links shadow their names; selected links also shadow their targets. */
final readonly class FileAliases
{
    /** @var array<string, list<string>> */
    private array $targets;

    /**
     * @param array<string, true> $names
     * @param array<string, string> $selected published name to canonical target
     */
    public function __construct(
        private AbsolutePath $project,
        private array $names,
        array $selected,
    ) {
        $targets = [];
        foreach ($selected as $name => $target) {
            $targets[$target][] = $name;
        }
        $this->targets = $targets;
    }

    /** @param array<string, string|false> $aliases observed before target deduplication */
    public function confirmedBy(array $aliases): bool
    {
        $confirmed = 0;
        foreach ($this->targets as $target => $names) {
            foreach ($names as $name) {
                if (($aliases[$name] ?? false) !== $target) {
                    return false;
                }
                ++$confirmed;
            }
        }

        return $confirmed === \count($aliases);
    }

    public function shadows(RelativePath $file): bool
    {
        return isset($this->names[$file->value()])
            || ($this->targets !== [] && isset($this->targets[$this->project->joinRelative($file)->value()]));
    }
}
