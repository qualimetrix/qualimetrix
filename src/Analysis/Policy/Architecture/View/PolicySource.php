<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\View;

use Qualimetrix\Analysis\Configuration\Contract\Document\Provenance;

final class PolicySource
{
    public static function position(Provenance $writer): string
    {
        return self::label($writer) . ($writer->line === null ? '' : ':' . $writer->line) . ' ' . $writer->displayPath();
    }

    /** Keep malformed path bytes visible to the publication repair counter. */
    public static function printable(string $value): string
    {
        return preg_replace_callback(
            '/[\x00-\x1F\x7F]|[\xC2-\xDF][\x80-\xBF]|[\xE0-\xEF][\x80-\xBF]{2}|[\xF0-\xF4][\x80-\xBF]{3}/',
            static fn(array $match): string => preg_match('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]/u', $match[0]) === 1 ? rawurlencode($match[0]) : $match[0],
            $value,
        ) ?? rawurlencode($value);
    }

    public static function label(Provenance $writer): string
    {
        $origin = $writer->origin;
        $path = str_replace('\\', '/', $origin->locator() ?? 'configuration');
        while (($parent = $origin->importer()) !== null) {
            $origin = $parent;
        }
        $base = \dirname(str_replace('\\', '/', $origin->locator() ?? 'configuration')) . '/';
        if (str_starts_with($path, $base)) {
            $path = substr($path, \strlen($base));
        }
        if (\strlen($path) > 256 || preg_match('~^(?:/|[A-Za-z]:)|(?:^|/)\.\.(?:/|$)~', $path) !== 0) {
            return 'configuration layer ' . $writer->layerIndex;
        }

        return $path;
    }
}
