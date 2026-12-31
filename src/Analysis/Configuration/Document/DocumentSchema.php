<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Configuration\Document;

use LogicException;
use Qualimetrix\Analysis\Configuration\ConfigSchema;
use Qualimetrix\Analysis\Configuration\Contract\Document\ResolvedValueInterface;
use Qualimetrix\Analysis\Configuration\Contract\Document\Schema\DocumentSectionSchemaInterface;
use Qualimetrix\Analysis\Configuration\Contract\Document\Schema\NodeSchema;
use Qualimetrix\Analysis\Configuration\RetiredSuppressionOptions;

/**
 * The whole document's schema: every declared section under one root map, and
 * the root keys that were retired.
 */
final readonly class DocumentSchema
{
    private const array POLICY_ROOTS = [
        ConfigSchema::RULES, ConfigSchema::PATHS, ConfigSchema::EXCLUDE, ConfigSchema::COUPLING,
        ConfigSchema::INCLUDE_GENERATED, ConfigSchema::INCLUDE_AUTOLOAD_DEV, ConfigSchema::ARCHITECTURE,
    ];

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

    /**
     * @param array<string, ResolvedValueInterface> $entries
     *
     * @return array<string, ResolvedValueInterface>
     */
    public static function policyEntries(array $entries): array
    {
        return array_intersect_key($entries, array_flip(self::POLICY_ROOTS));
    }
}
