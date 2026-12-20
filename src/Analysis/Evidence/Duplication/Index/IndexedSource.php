<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\Duplication\Index;

use Qualimetrix\Analysis\Run\Contract\FileSetInspectionFailure;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Core\Path\PathFactory;

/** Candidate hashes, token offsets and line coordinates must describe the same bytes. */
final readonly class IndexedSource
{
    private string $digest;

    public function __construct(private string $path, string $source)
    {
        $this->digest = hash('sha256', $source, true);
    }

    /** @param 'candidate indexing'|'retokenization' $phase */
    public function reread(AbsolutePath $projectRoot, string $phase): string
    {
        $source = @file_get_contents($this->path);
        if ($source !== false && hash('sha256', $source, true) === $this->digest) {
            return $source;
        }

        throw new FileSetInspectionFailure([[
            'input' => PathFactory::fromCliArgument($this->path, $projectRoot),
            'message' => $source === false
                ? "Cannot read selected file during duplication {$phase}."
                : "Selected file changed during duplication {$phase}.",
        ]]);
    }
}
