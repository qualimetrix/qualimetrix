<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Configuration\Pipeline\Stage;

use Qualimetrix\Analysis\Configuration\ConfigurationRoot;
use Qualimetrix\Analysis\Configuration\Contract\Pipeline\ConfigurationResolutionRequest;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationOrigin;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationRefusal;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationSource;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\RefusedPosition;
use Qualimetrix\Analysis\Configuration\Document\AuthoredLayer;
use Qualimetrix\Analysis\Configuration\Document\AuthoredNode;
use Qualimetrix\Analysis\Configuration\Document\AuthoredShape;
use Qualimetrix\Analysis\Configuration\Loader\ConfigLoaderInterface;
use Qualimetrix\Analysis\Configuration\Pipeline\ConfigurationLayer;
use Qualimetrix\Analysis\Configuration\Pipeline\ConfigurationStageInterface;
use Qualimetrix\Analysis\Configuration\Preset\PresetResolver;

/**
 * Applies named presets (priority: 15).
 *
 * Sits between ComposerDiscovery (10) and ConfigFile (20), so presets
 * provide sensible defaults that the user's qmx.yaml can still override.
 *
 * Multiple presets can be specified and are merged in order.
 */
final class PresetStage implements ConfigurationStageInterface
{
    private const int PRIORITY = 15;

    public function __construct(
        private readonly ConfigLoaderInterface $loader,
        private readonly PresetResolver $resolver,
    ) {}

    public function priority(): int
    {
        return self::PRIORITY;
    }

    public function name(): string
    {
        return 'preset';
    }

    public function apply(ConfigurationResolutionRequest $request): ?ConfigurationLayer
    {
        $presetNames = PresetResolver::names($request->presetNames);

        if ($presetNames === []) {
            return null;
        }

        return new ConfigurationLayer(
            'preset:' . implode(',', $presetNames),
            authored: $this->loadPresets($presetNames, $request),
        );
    }

    /**
     * @param list<string> $presetNames
     *
     * @return list<AuthoredLayer>
     */
    private function loadPresets(array $presetNames, ConfigurationResolutionRequest $request): array
    {
        $authored = [];
        foreach ($presetNames as $name) {
            $path = $this->resolver->resolve($name, $request->workingDirectory->value());
            $origin = ConfigurationOrigin::of(ConfigurationSource::Preset, $name);
            $loaded = $this->loader->read($path, $origin, $request->protect);
            self::refusePerFileRoots($loaded->authored, $origin);
            $authored[] = new AuthoredLayer($origin, $loaded->authored, file: $loaded->file);
        }
        return $authored;
    }

    /**
     * A root read per file belongs to configuration files and their imports: a
     * preset writing one is refused here rather than reaching the pipeline's
     * guard as a programmer error.
     *
     * @throws ConfigurationRefusal
     */
    private static function refusePerFileRoots(AuthoredNode $document, ConfigurationOrigin $origin): void
    {
        foreach (ConfigurationRoot::perFile() as $root) {
            if ($document->shape === AuthoredShape::Mapping && \array_key_exists($root->value, $document->children)) {
                throw ConfigurationRefusal::at(
                    $origin,
                    RefusedPosition::open([$root->value], $root->value),
                    \sprintf(
                        '"%s" in %s is refused: a file given to --preset does not read it. To build on another file, name that file as its own --preset or import it from the configuration file.',
                        $root->value,
                        $origin->describe(),
                    ),
                );
            }
        }
    }
}
