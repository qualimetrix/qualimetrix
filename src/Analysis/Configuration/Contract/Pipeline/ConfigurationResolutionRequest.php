<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Configuration\Contract\Pipeline;

use Closure;
use Qualimetrix\Core\FileTarget\FileIdentity;
use Qualimetrix\Core\Path\AbsolutePath;

/** Immutable ingress values required to resolve one configuration document. */
final readonly class ConfigurationResolutionRequest
{
    /**
     * @param list<string> $presetNames
     * @param array<string, mixed> $cliValues flat configuration key => the value an option wrote
     * @param array<string, string> $cliOptionNames flat configuration key => the option or argument that wrote it
     * @param list<CommandLinePathWrite> $cliPathWrites ordered authored CLI rule option occurrences
     * @param (Closure(FileIdentity): void)|null $protect observes identified inputs during this resolution only
     */
    public function __construct(
        public AbsolutePath $workingDirectory,
        public ?string $configFilePath = null,
        public array $presetNames = [],
        public array $cliValues = [],
        public array $cliOptionNames = [],
        public array $cliPathWrites = [],
        public ?Closure $protect = null,
    ) {}
}
