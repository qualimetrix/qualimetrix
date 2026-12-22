<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Composer;

use Qualimetrix\Analysis\ProjectManifest\Contract\ComposerAutoloadSection;
use Qualimetrix\Analysis\ProjectManifest\Contract\ComposerManifestFacts;
use Qualimetrix\Infrastructure\Composer\Observation\InstallBudget;

/** Bounds the decoder's projections and the separate PSR-4 merge, including cached sections. */
final class ManifestAdmission
{
    /**
     * One root plus every opening container, colon and comma bounds the number
     * of JSON values, even counting delimiters inside strings. Invalid JSON
     * produces just one issue. Unescaping never lengthens the input; even an
     * empty normalized path (".") fits its quoted source.
     *
     * Per value, 32 slots cover field maps, issue records, four-part locations,
     * normalized lists and deduplication buffers. An issue may repeat both the
     * source path and a prefix as long as the input. Allow 512 further bytes for
     * fixed keys, index, type and diagnostic text, plus 16 input-sized passes
     * for the non-repeated strings, normalization and array copies.
     */
    public static function beforeDecode(InstallBudget $budget, string $root, string $json): void
    {
        $length = \strlen($json);
        $budget->requireCopies(16, 0, $length);
        $budget->require(0, \strlen($root));
        self::values($budget, 1, $length, \strlen($root));
        foreach (['{', '[', ':', ','] as $delimiter) {
            self::values($budget, substr_count($json, $delimiter), $length, \strlen($root));
        }
    }

    private static function values(InstallBudget $budget, int $count, int $length, int $rootLength): void
    {
        $budget->requireCopies($count, 32, 512);
        $budget->requireCopies($count, 0, $length);
        $budget->requireCopies($count, 0, $rootLength);
    }

    public static function beforeMerge(InstallBudget $budget, ComposerManifestFacts $facts): void
    {
        $budget->require(2, 0);
        self::section($budget, $facts->production);
        self::section($budget, $facts->development);
    }

    private static function section(InstallBudget $budget, ComposerAutoloadSection $section): void
    {
        // A production path may participate twice: spread, unique (including
        // its temporary index), and values, once more for a matching dev prefix.
        foreach ($section->psr4Roots() as $prefix => $paths) {
            $budget->requireCopies(8, 1, \strlen((string) $prefix));
            $budget->requireCopies(8, \count($paths), 0);
            foreach ($paths as $path) {
                $budget->requireCopies(8, 0, \strlen($path));
            }
        }
    }
}
