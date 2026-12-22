<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Invocation;

use InvalidArgumentException;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationRefusal;
use Qualimetrix\Core\Pattern\NamespacePattern;
use Qualimetrix\Core\Pattern\PathPattern;
use Qualimetrix\Core\Pattern\SelectorDefinition;
use Qualimetrix\Core\Pattern\SelectorKind;

/** Decodes the explicit `kind:value` selector scalar accepted by CLI options. */
final class CliSelectorDecoder
{
    public function isLiteralNamespace(string $value, string $option): bool
    {
        return $this->decodeNamespace($value, $option)->definition->kind !== SelectorKind::Regex;
    }

    public function decodePath(string $value, string $option): PathPattern
    {
        $definition = $this->definition($value, $option);

        try {
            return new PathPattern($definition);
        } catch (InvalidArgumentException $e) {
            throw ConfigurationRefusal::aboutCommandLineInput($option, $e->getMessage(), $e);
        }
    }

    public function decodeNamespace(string $value, string $option): NamespacePattern
    {
        $definition = $this->definition($value, $option);

        try {
            return new NamespacePattern($definition);
        } catch (InvalidArgumentException $e) {
            throw ConfigurationRefusal::aboutCommandLineInput($option, $e->getMessage(), $e);
        }
    }

    /** @return list<array<string, string>> */
    public function pathPayload(string $value, string $option): array
    {
        $definition = $this->decodePath($value, $option)->definition;

        return [[$definition->kind->value => $definition->value]];
    }

    /** @return list<array<string, string>> */
    public function namespacePayload(string $value, string $option): array
    {
        $definition = $this->decodeNamespace($value, $option)->definition;

        return [[$definition->kind->value => $definition->value]];
    }

    private function definition(string $value, string $option): SelectorDefinition
    {
        $separator = strpos($value, ':');
        if ($separator === false) {
            throw ConfigurationRefusal::aboutCommandLineInput(
                $option,
                \sprintf(
                    'Selector "%s" must use KIND:VALUE (exact, subtree, or regex); bare values are not supported.',
                    $value,
                ),
            );
        }

        $kind = substr($value, 0, $separator);
        $pattern = substr($value, $separator + 1);

        try {
            return SelectorDefinition::fromKindAndValue($kind, $pattern);
        } catch (InvalidArgumentException $e) {
            throw ConfigurationRefusal::aboutCommandLineInput($option, $e->getMessage(), $e);
        }
    }
}
