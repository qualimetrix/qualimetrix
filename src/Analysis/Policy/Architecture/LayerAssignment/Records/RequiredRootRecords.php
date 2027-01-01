<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\Records;

use Qualimetrix\Analysis\Policy\Architecture\View\RequiredRootPath;
use Qualimetrix\Analysis\Policy\Architecture\View\RequiredRoots;

/** Check canonical order before RequiredRoots can sort a damaged stream. */
final class RequiredRootRecords
{
    /** @param array<string,mixed> $entries */
    public static function decode(AssignmentInput $input, array $entries, int $count, int $exceptions): RequiredRoots
    {
        $roots = [];
        $values = 0;
        for ($i = 0; $i < $count; ++$i) {
            [, $path, $width] = $input->read('requiredRoot', 2);
            $path = self::path($input, $path, array_key_last($roots));
            AssignmentInput::same(RequiredRootPath::validDirectory($path), true);
            $layers = self::layers($input, $entries, $input->positive($width));
            $values += \count($layers);
            $input->work->growing($i);
            $roots[$path] = $layers;
        }
        $files = self::exceptions($input, $exceptions);
        // Sorting can hold both maps, packed copies and temporary buckets.
        // Just past a doubling boundary the layer lists peak above 112 bytes per value.
        $input->work->checkMemory(512 * $count + 80 * $exceptions + 128 * $values);

        return new RequiredRoots($roots, $files);
    }

    /**
     * @param array<string,mixed> $entries
     *
     * @return non-empty-list<string>
     */
    private static function layers(AssignmentInput $input, array $entries, int $width): array
    {
        $last = '';
        $layers = [];
        do {
            $layer = $input->text($input->read('value', 1)[1]);
            AssignmentInput::same(strcmp($last, $layer) < 0, true);
            // Only static declarations qualify, never expansions or templates.
            AssignmentInput::same(isset($entries[$layer]), true);
            AssignmentInput::same(strpbrk($layer, "{}\n"), false);
            $input->work->appending(\count($layers));
            $layers[] = $last = $layer;
        } while (--$width > 0);

        return $layers;
    }

    /** @return array<string,string> */
    private static function exceptions(AssignmentInput $input, int $exceptions): array
    {
        $files = [];
        for ($i = 0; $i < $exceptions; ++$i) {
            [, $file, $reason] = $input->read('requiredRootException', 2);
            $file = self::path($input, $file, array_key_last($files));
            AssignmentInput::same(RequiredRootPath::validException($file), true);
            $reason = $input->text($reason);
            AssignmentInput::same(str_contains($reason, "\0"), false);
            AssignmentInput::same(preg_match('/\S/u', $reason), 1);
            $input->work->growing($i);
            $files[$file] = $reason;
        }

        return $files;
    }

    private static function path(AssignmentInput $input, mixed $raw, string|int|null $previous): string
    {
        $path = $input->text($raw);
        AssignmentInput::same(strcmp((string) $previous, $path) < 0, true);
        $input->work->checkMemory(64 * (1 + substr_count($path, '/')) + \strlen($path));

        return $path;
    }
}
