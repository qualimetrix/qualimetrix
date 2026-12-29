<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Snapshot\Unit\Format;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\ImageEnvelope;
use Qualimetrix\Analysis\Snapshot\Format\Document;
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

    #[Test]
    #[TestWith(['header'])]
    #[TestWith(['length'])]
    #[TestWith(['payload'])]
    #[TestWith(['separator'])]
    #[TestWith(['tail'])]
    #[TestWith(['extra'])]
    #[TestWith(['project'])]
    #[TestWith(['id'])]
    #[TestWith(['build'])]
    public function itRefusesDamagedOrMisplacedImages(string $part): void
    {
        $chunks = iterator_to_array($this->sealed->publish([self::IMAGE]));
        $bytes = implode('', $chunks);
        $bytes = match ($part) {
            'header' => '!' . substr($bytes, 1),
            'length' => ImageFrame::header(1) . $chunks[1] . $chunks[2],
            'payload' => $chunks[0] . strrev(self::IMAGE) . $chunks[2],
            'separator' => $chunks[0] . self::IMAGE . '!' . $this->sealed->terminal,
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
        );
    }

    #[Test]
    public function itChargesTheEntirePublicationIncludingTheTerminal(): void
    {
        $length = Document::MAX_BYTES - \strlen(ImageFrame::header(1)) - \strlen($this->sealed->terminal) - 1;
        ImageFrame::checkSize($length, $this->sealed->terminal);
        $this->expectException(UnexpectedValueException::class);
        ImageFrame::checkSize($length + 1, $this->sealed->terminal);
    }
}
