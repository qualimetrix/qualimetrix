<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Configuration\Document;

use Qualimetrix\Analysis\Configuration\Contract\Document\ResolvedDocument;
use Qualimetrix\Analysis\Configuration\Contract\Document\ResolvedMapInterface;

use Qualimetrix\Analysis\Configuration\Contract\Document\ResolvedValueInterface;
use Qualimetrix\Analysis\Configuration\Contract\Document\Schema\NodeSchema;

use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationRefusal;
use Qualimetrix\Analysis\Configuration\Document\Merge\SectionMerge;

/**
 * Composes the ordered layers into one resolved document, in a fixed order of
 * phases: (1) each layer is recognised and shaped on its own; (2) the layers
 * merge by each node's declared policy; (3) names drawn from the merged
 * document are judged; (4) the result keeps each leaf's winning layer and
 * each merged node's contributors.
 *
 * Every layer passes phase 1 before any merge, so a malformed value is
 * refused even when a higher layer overrides it. A phase refuses everything it
 * finds wrong together; the next one starts only when nothing was refused.
 */
final class DocumentComposer
{
    /**
     * @param list<AuthoredLayer> $layers lowest precedence first
     *
     * @throws ConfigurationRefusal
     */
    public static function compose(DocumentSchema $schema, array $layers): ResolvedDocument
    {
        [$read, $pending] = LayerReading::readEach($schema->root(), $layers);
        $document = self::merge($schema->root(), $read, $layers);
        NameRecognition::judge($document, $pending);

        return $document;
    }

    /**
     * @param list<?ResolvedValueInterface> $read one value per layer, lowest precedence first
     * @param list<AuthoredLayer> $layers
     */
    private static function merge(NodeSchema $root, array $read, array $layers): ResolvedDocument
    {
        $merge = new SectionMerge($root);
        $project = null;
        $hasOtherSections = false;
        foreach ($read as $index => $value) {
            $entries = self::sections($value);
            $policy = DocumentSchema::policyEntries($entries);
            if ($policy !== $entries) {
                $hasOtherSections = true;
            }
            if ($layers[$index]->isInvocationOverride()) {
                // A preset can precede imports. Preserve the shared immutable prefix,
                // then fold later project contributions with independent history.
                $project ??= self::prefix($root, $merge, $read, $index);
            } else {
                $project?->append($policy);
            }
            $merge->append($entries);
        }

        if ($hasOtherSections) {
            $project ??= self::prefix($root, $merge, $read, \count($read));
        }
        return $merge->document($project?->document());
    }

    /** @return array<string, ResolvedValueInterface> */
    private static function sections(?ResolvedValueInterface $value): array
    {
        return $value instanceof ResolvedMapInterface ? $value->entries() : [];
    }

    /** @param list<?ResolvedValueInterface> $read */
    private static function prefix(NodeSchema $root, SectionMerge $merge, array $read, int $index): SectionMerge
    {
        $prefix = new SectionMerge($root);
        $sections = $merge->reusableSections();
        if ($sections !== null) {
            $prefix->append(DocumentSchema::policyEntries($sections));
            return $prefix;
        }
        foreach (\array_slice($read, 0, $index) as $value) {
            $prefix->append(DocumentSchema::policyEntries(self::sections($value)));
        }
        return $prefix;
    }
}
