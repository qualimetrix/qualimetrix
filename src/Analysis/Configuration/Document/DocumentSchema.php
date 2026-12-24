<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Configuration\Document;

use LogicException;
use Qualimetrix\Analysis\Configuration\Contract\Document\Schema\DocumentSectionSchemaInterface;
use Qualimetrix\Analysis\Configuration\Contract\Document\Schema\NodeSchema;
use Qualimetrix\Analysis\Configuration\RetiredSuppressionOptions;

/**
 * The whole document's schema: every declared section under one root map, and
 * the root keys that were retired.
 */
final readonly class DocumentSchema
{
    private NodeSchema $root;

    /** @param list<DocumentSectionSchemaInterface> $sections */
    public function __construct(array $sections)
    {
        $fields = [];
        foreach ($sections as $section) {
            $declaration = $section->declaration();
            if (isset($fields[$declaration->key])) {
                throw new LogicException(\sprintf('Two sections declare the configuration root "%s".', $declaration->key));
            }

            $fields[$declaration->key] = $declaration->schema;
        }

        $this->root = NodeSchema::map($fields)->retiring(RetiredSuppressionOptions::rootKeys());
    }

    public function root(): NodeSchema
    {
        return $this->root;
    }
}
