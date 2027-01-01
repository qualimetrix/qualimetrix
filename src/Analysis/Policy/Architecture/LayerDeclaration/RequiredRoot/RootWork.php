<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\LayerDeclaration\RequiredRoot;

use Qualimetrix\Analysis\Configuration\Contract\Document\ResolvedValueInterface;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Admission\AssignmentLimit;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Admission\AssignmentWork;
use Qualimetrix\Analysis\Policy\Architecture\View\RequiredRoots;
use Qualimetrix\Analysis\Policy\Architecture\View\RequiredRootsDecoder;

/** One independent allowance shared across views, including any conflict binding. */
final class RootWork
{
    public const string REFUSAL = 'Required root answers and exceptions exceed the policy report budget.';
    private const int MANDATORY_BYTES = 4_194_304;
    // At most six bytes per input byte for JSON escapes, three for percent encoding.
    private const int ESCAPED = 6;

    public readonly AssignmentWork $assignment;
    private int $reserved = 0;

    public function __construct(int $entries = 4_000_000, int $bytes = 134_217_728, private int $reportBytes = 8_388_608)
    {
        $this->assignment = AssignmentWork::forPlacement($entries, $bytes);
    }

    /** @return array{array<string, RequiredRoots>, array<string, int>, int} Views, per-view costs and remaining mandatory bytes. */
    public static function preflight(?ResolvedValueInterface $section): array
    {
        $remaining = self::MANDATORY_BYTES;
        if ($section === null) {
            return [[], [], $remaining];
        }
        $views = RequiredRootsDecoder::fromSection($section);
        $sizes = [];
        foreach ($views as $view => $policy) {
            $before = $remaining;
            foreach ($policy->roots as $root => $allowed) {
                // Key and label each name the view and root. Only the label lists layers.
                self::charge($remaining, 1024 + self::ESCAPED * (2 * \strlen($view) + 2 * \strlen($root)), $section);
                foreach ($allowed as $layer) {
                    self::charge($remaining, self::ESCAPED * (2 + \strlen($layer)), $section);
                }
            }
            foreach ($policy->exceptions as $file => $reason) {
                self::charge($remaining, self::exceptionBytes($policy, $view, $file, $reason), $section);
            }
            $sizes[$view] = $before - $remaining;
        }
        return [$views, $sizes, $remaining];
    }

    private static function charge(int &$remaining, int $cost, ResolvedValueInterface $section): void
    {
        if (($remaining -= $cost) < 0) {
            $section->refuse(self::REFUSAL);
        }
    }

    private static function exceptionBytes(RequiredRoots $policy, string $view, string $file, string $reason): int
    {
        $writer = $policy->exceptionSources[$file];
        $path = 0;
        foreach ($writer->path ?? [] as $segment) {
            $path += 2 + \strlen($segment);
        }
        // Evidence includes the authored path. A stale warning can also appear
        // in violations, grouped violations and top issues, each with a separate view.
        $fields = \strlen($view) + \strlen($policy->deepestRoot($file) ?? '') + \strlen($file) + \strlen($reason) + \strlen(RequiredRootSource::label($writer));
        return 4096 + self::ESCAPED * ($path + 4 * $fields + 3 * \strlen($view));
    }

    public function report(string ...$parts): void
    {
        // Reasons appear only in policy. A breach also appears in violations,
        // grouped violations and top issues, each publishing the view separately.
        $breach = \count($parts) > 1;
        $bytes = $breach ? 4096 : 512;
        foreach ($parts as $part) {
            $bytes += self::ESCAPED * ($breach ? 4 : 1) * \strlen($part);
        }
        if ($breach) {
            // The first fragment is the full label, an upper bound on the view.
            $bytes += self::ESCAPED * 3 * \strlen($parts[0]);
        }
        if (($this->reportBytes -= $bytes) < 0) {
            throw new AssignmentLimit();
        }
        // Allow both the retained report and its serialized copy at publication.
        $this->reserved += $bytes;
        $this->assignment->reserve(1, upcoming: 2 * $this->reserved);
    }
}
