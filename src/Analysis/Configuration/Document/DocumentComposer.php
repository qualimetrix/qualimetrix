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
        foreach ($read as $index => $value) {
            $entries = $value instanceof ResolvedMapInterface ? $value->entries() : [];
            $policy = DocumentSchema::policyEntries($entries);
            if ($policy !== [] && $layers[$index]->isInvocationOverride()) {
                // A preset can precede imports. Preserve the shared immutable prefix,
                // then fold later project contributions with independent history.
                $project ??= $merge->projectPrefix(DocumentSchema::policyEntries(...));
            } elseif ($project !== null) {
                $project->append($policy);
            }
            $merge->append($entries);
        }

        return $merge->document($project?->document());
    }
}
