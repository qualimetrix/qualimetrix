<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Snapshot\Unit\Format;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\ImageEnvelope;
use Qualimetrix\Analysis\Snapshot\Format\ImageFrame;
use Qualimetrix\Analysis\Snapshot\Format\Publication;
use Qualimetrix\Analysis\Snapshot\Retention\HistoryCategory;
use UnexpectedValueException;

#[CoversClass(ImageFrame::class)]
#[CoversClass(ImageEnvelope::class)]
final class ImageFrameTest extends TestCase
{
    private const string IMAGE = "\xff\0\n[\"end\",1]\n\0";

    private Publication $pin;
    private ImageEnvelope $sealed;

    protected function setUp(): void
    {
        $scope = hash('sha256', 'scope');
        $this->pin = new Publication(
            hash('sha256', 'project'),
            $scope,
            hash('sha256', 'build'),
            Publication::newId(0, $scope, 'roster'),
            0,
            HistoryCategory::Pin,
            'pin',
        );
        $this->sealed = ImageEnvelope::seal($this->pin->suffix(), \strlen(self::IMAGE), [self::IMAGE], $this->pin->terminal(...));
    }

    /** @param positive-int $size */
    #[Test]
    #[TestWith([1])]
    #[TestWith([11])]
    #[TestWith([65536])]
    public function itHoldsExactBytesAcrossArbitraryBoundaries(int $size): void
    {
        $bytes = implode('', iterator_to_array($this->sealed->publish(str_split(self::IMAGE, 2))));
        $payload = ImageFrame::extract(str_split($bytes, $size));
        self::assertSame(self::IMAGE, implode('', iterator_to_array($payload)));
        self::assertEquals($this->pin, Publication::read($payload->getReturn(), null));
        self::assertStringEndsWith("\n" . $this->sealed->terminal, $bytes);
        self::assertSame(self::IMAGE . "QMX-SQLITE\x04" . pack('N', \strlen(self::IMAGE)) . "\n" . $this->sealed->terminal, $bytes);
        self::assertSame([$this->sealed->terminal, \strlen(self::IMAGE)], $this->inspect($bytes));
    }

    /** @return array{string, int} */
    private function inspect(string $bytes): array
    {
        return ImageEnvelope::inspect($this->pin->suffix(), $this->pin->project, $this->pin->id, $this->pin->build, \strlen($bytes), substr($bytes, -ImageEnvelope::TAIL_BYTES));
    }

    #[Test]
    public function itStreamsThePayloadBeforeReadingTheLastChunks(): void
    {
        $image = str_repeat(self::IMAGE, 30_000);
        $sealed = ImageEnvelope::seal($this->pin->suffix(), \strlen($image), [$image], $this->pin->terminal(...));
        $bytes = implode('', iterator_to_array($sealed->publish([$image])));
        self::assertSame([$sealed->terminal, \strlen($image)], $this->inspect($bytes));
        $payload = ImageFrame::extract(str_split($bytes, 32_767));
        self::assertSame($image, implode('', iterator_to_array($payload)));
        self::assertSame($this->pin->terminal(hash('sha256', substr($bytes, 0, -\strlen($sealed->terminal)))), $payload->getReturn());
    }

    #[Test]
    #[TestWith(['short'])]
    #[TestWith(['long'])]
    #[TestWith(['modified'])]
    public function itRefusesReplacedBytesBeforeWritingTheTerminal(string $change): void
    {
        $other = match ($change) {
            'short' => substr(self::IMAGE, 1),
            'long' => self::IMAGE . 'x',
            default => strrev(self::IMAGE),
        };
        $this->expectException(UnexpectedValueException::class);
        iterator_to_array($this->sealed->publish([$other]));
    }

    /** @param 'strict'|'query' $mode */
    #[Test]
    #[TestWith(['footer'])]
    #[TestWith(['length'])]
    #[TestWith(['payload'])]
    #[TestWith(['separator'])]
    #[TestWith(['tail'])]
    #[TestWith(['extra'])]
    #[TestWith(['project'])]
    #[TestWith(['id'])]
    #[TestWith(['build'])]
    #[TestWith(['footer', 'query'])]
    #[TestWith(['length', 'query'])]
    #[TestWith(['separator', 'query'])]
    #[TestWith(['checksum', 'query'])]
    #[TestWith(['tail', 'query'])]
    #[TestWith(['extra', 'query'])]
    #[TestWith(['project', 'query'])]
    #[TestWith(['id', 'query'])]
    #[TestWith(['build', 'query'])]
    public function itRefusesDamagedOrMisplacedImages(string $part, string $mode = 'strict'): void
    {
        $chunks = iterator_to_array($this->sealed->publish([self::IMAGE]));
        $bytes = implode('', $chunks);
        $bytes = match ($part) {
            'footer' => self::IMAGE . '!' . substr($chunks[1], 1),
            'length' => self::IMAGE . ImageFrame::footer(1) . $this->sealed->terminal,
            'payload' => strrev(self::IMAGE) . $chunks[1],
            'separator' => self::IMAGE . substr(ImageFrame::footer(\strlen(self::IMAGE)), 0, -1) . '!' . $this->sealed->terminal,
            'checksum' => str_replace('"pin"', '"new"', $bytes),
            'tail' => substr($bytes, 0, -1),
            'extra' => $bytes . "\n",
            default => $bytes,
        };
        $this->expectException(UnexpectedValueException::class);
        ImageEnvelope::extract(
            $this->pin->suffix(),
            $part === 'project' ? 'other' : $this->pin->project,
            $part === 'id' ? 'other' : $this->pin->id,
            $part === 'build' ? 'other' : $this->pin->build,
            [$bytes],
            static function (iterable $image): void {
                iterator_to_array($image);
            },
            $mode,
        );
    }

    #[Test]
    public function itChargesTheEntirePublicationIncludingTheTerminal(): void
    {
        $length = ImageFrame::MAX_BYTES - \strlen(ImageFrame::footer(1)) - \strlen($this->sealed->terminal);
        ImageFrame::checkSize($length, $this->sealed->terminal);
        $this->expectException(UnexpectedValueException::class);
        ImageFrame::checkSize($length + 1, $this->sealed->terminal);
    }
}
