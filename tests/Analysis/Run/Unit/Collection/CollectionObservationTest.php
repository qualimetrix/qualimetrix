<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Run\Unit\Collection;

use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Run\Collection\CollectionObservation;
use Qualimetrix\Analysis\Run\Collection\SourceReader;
use Qualimetrix\Analysis\Run\Contract\Collection\FileProcessingFailureKind;
use Qualimetrix\Analysis\Run\Contract\Collection\FileProcessingResult;
use Qualimetrix\Analysis\Run\Contract\Collection\SourceRequest;
use Qualimetrix\Analysis\Run\Contract\Collection\SourceSlot;
use Qualimetrix\Core\Path\AbsolutePath;
use SplFileInfo;

#[CoversClass(CollectionObservation::class)]
#[CoversClass(SourceSlot::class)]
final class CollectionObservationTest extends TestCase
{
    #[Test]
    public function itRejectsLateRepliesAfterReindexingAndKeepsIndependentVerifiedReplies(): void
    {
        $root = AbsolutePath::fromString(__DIR__);
        $files = [new SplFileInfo('removed.php'), new SplFileInfo('other.php'), new SplFileInfo(__FILE__)];
        $requested = ['removed.php' => true, __FILE__ => true];
        $first = (new CollectionObservation(false, $requested))->begin($files, $root);
        self::assertNotNull($first);
        self::assertSame(array_keys($requested), array_keys($first));
        $old = $first[__FILE__];
        self::assertSame(2, $old->ordinal);
        array_shift($files);
        foreach (['late', 'foreign', 'valid'] as $case) {
            $capture = new CollectionObservation(true, $requested);
            $slots = $capture->begin($files, $root);
            self::assertNotNull($slots);
            $current = $slots[__FILE__];
            self::assertSame(1, $current->ordinal);
            self::assertNotSame($old->correlation, $current->correlation);
            $reply = match ($case) {
                'late' => $old,
                'foreign' => new SourceSlot($old->correlation, 1, $current->lexicalPath, $current->publishedPath, $current->binding),
                default => $current,
            };
            (new SourceReader())->read($files[1], $reply, $proof);
            self::assertNotNull($proof);
            $capture->finish([
                FileProcessingResult::failure($slots['other.php']->publishedPath, 'missing observation'),
                FileProcessingResult::failure($reply->publishedPath, 'parse', FileProcessingFailureKind::Parse, new SourceRequest(slot: $reply), $proof),
            ]);
            self::assertNull($capture->outcomes);
            self::assertSame($case === 'valid' ? [__FILE__] : [], array_keys($capture->requestedOutcomes));
        }
    }

    #[Test]
    public function itRechecksWorkerProofAfterDeserialization(): void
    {
        $file = new SplFileInfo(__FILE__);
        $capture = new CollectionObservation();
        $slots = $capture->begin([$file], AbsolutePath::fromString(__DIR__));
        self::assertNotNull($slots);
        $slot = $slots[__FILE__];
        (new SourceReader())->read($file, $slot, $proof);
        self::assertNotNull($proof);
        $request = new SourceRequest(slot: $slot);
        $result = FileProcessingResult::failure($slot->publishedPath, 'parse', FileProcessingFailureKind::Parse, $request, $proof);
        $wire = str_replace($proof->sha256, str_repeat('z', 64), serialize($result), $replacements);
        self::assertSame(1, $replacements);
        $received = unserialize($wire);
        self::assertInstanceOf(FileProcessingResult::class, $received);
        $capture->finish([$received]);
        self::assertNull($capture->outcomes);

        $this->expectException(LogicException::class);
        FileProcessingResult::failure($slot->publishedPath, 'processing', request: $request, proof: $proof);
    }

    #[Test]
    public function itSeparatesEmptyRostersFromAmbiguousInputsAndRefusesReuse(): void
    {
        $root = AbsolutePath::fromString(__DIR__);
        $file = new SplFileInfo(__FILE__);
        $duplicate = new CollectionObservation();
        self::assertNull($duplicate->begin([$file, $file], $root));
        $duplicate->finish([]);
        self::assertNull($duplicate->outcomes);

        $empty = new CollectionObservation();
        self::assertSame([], $empty->begin([], $root));
        $empty->finish([]);
        self::assertSame([], $empty->outcomes);
        $this->expectException(LogicException::class);
        $empty->begin([], $root);
    }

    #[Test]
    public function itRejectsAnEntireRosterOnAnyMissingOrForeignResult(): void
    {
        $root = AbsolutePath::fromString(__DIR__);
        $files = [new SplFileInfo(__FILE__), new SplFileInfo(__DIR__ . '/missing.php')];
        $previous = (new CollectionObservation())->begin($files, $root);
        self::assertNotNull($previous);
        $stale = $previous[__FILE__];
        foreach (['short', 'duplicate', 'reordered', 'preserved', 'sparse', 'foreign', 'absent', 'wrong-path', 'extra', 'valid'] as $case) {
            $capture = new CollectionObservation();
            $slots = $capture->begin($files, $root);
            self::assertNotNull($slots);
            [$a, $b] = array_values($slots);
            $first = FileProcessingResult::failure($a->publishedPath, 'first', request: new SourceRequest(slot: clone $a));
            $last = FileProcessingResult::failure($b->publishedPath, 'last', request: new SourceRequest(slot: $b));
            $capture->finish(match ($case) {
                'short' => [$first],
                'duplicate' => [$first, $first],
                'reordered' => [$last, $first],
                'preserved' => [1 => $last, 0 => $first],
                'sparse' => [0 => $first, 2 => $last],
                'foreign' => [FileProcessingResult::failure($a->publishedPath, 'stale', request: new SourceRequest(slot: $stale)), $last],
                'absent' => [$first, FileProcessingResult::failure($b->publishedPath, 'missing')],
                'wrong-path' => [$first, FileProcessingResult::failure($a->publishedPath, 'wrong', request: new SourceRequest(slot: $b))],
                'extra' => [$first, $last, $last],
                'valid' => [$first, $last],
            });
            if ($case === 'valid') {
                self::assertNotNull($capture->outcomes);
                self::assertCount(2, $capture->outcomes);
            } else {
                self::assertNull($capture->outcomes, $case);
            }
        }
    }
}
