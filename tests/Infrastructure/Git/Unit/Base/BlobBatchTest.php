<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Git\Unit\Base;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Run\Contract\Collection\SourceVersionInterface;
use Qualimetrix\Infrastructure\Git\Base\BlobBatch;
use Qualimetrix\Infrastructure\Git\Comparison\BlobVersion;
use RuntimeException;

#[CoversClass(BlobBatch::class)]
final class BlobBatchTest extends TestCase
{
    #[Test]
    public function itDeliversBinaryAndEmptyBlobsInOrderAcrossEverySplit(): void
    {
        $bytes = "a\n\0b";
        $id = hash('sha256', "blob 4\0" . $bytes);
        $empty = hash('sha256', "blob 0\0");
        $frame = "{$id} blob 4\n{$bytes}\n";
        $stream = $frame . "{$empty} blob 0\n\n" . $frame;
        $paths = ["src/\n-A.php" => new BlobVersion($id), 'b.php' => new BlobVersion($empty), 'a.php' => new BlobVersion($id)];
        for ($split = 0; $split <= \strlen($stream); ++$split) {
            $batch = new BlobBatch($paths);
            self::assertSame("{$id}\n{$empty}\n{$id}\n", $batch->input());
            $seen = [];
            $accept = static function (string $path, string $payload) use (&$seen): void {
                $seen[] = [$path, $payload];
            };
            $batch->push(substr($stream, 0, $split), $accept);
            $batch->push(substr($stream, $split), $accept);
            $batch->finish();
            self::assertSame([["src/\n-A.php", $bytes], ['b.php', ''], ['a.php', $bytes]], $seen);
        }
    }

    #[Test]
    public function itValidatesEvenAnExternalVersionKeyBeforeSubmittingTheBatch(): void
    {
        $version = self::createStub(SourceVersionInterface::class);
        $version->method('key')->willReturn(sha1('a') . "\n" . sha1('b'));
        $this->expectException(InvalidArgumentException::class);
        new BlobBatch(['a.php' => new BlobVersion(sha1('a')), 'b.php' => $version]);
    }

    #[Test]
    public function itRequiresBothTheGitDigestAndTheSuppliedExpectation(): void
    {
        $id = sha1("blob 0\0");
        $version = self::createStub(SourceVersionInterface::class);
        $version->method('key')->willReturn($id);
        $version->method('matches')->willReturn(false);
        $batch = new BlobBatch(['a.php' => $version]);
        $this->expectException(RuntimeException::class);
        $batch->push("{$id} blob 0\n\n", static function (): void {
            self::fail('Delivered a rejected version.');
        });
    }

    /** @return iterable<string, array{string}> */
    public static function invalidFrames(): iterable
    {
        $id = sha1("blob 1\0x");
        yield 'missing response' => [''];
        yield 'partial header' => [$id];
        yield 'missing object' => ["{$id} missing\n"];
        yield 'wrong type' => ["{$id} tree 1\nx\n"];
        yield 'wrong object' => [sha1('other') . " blob 1\nx\n"];
        yield 'extra field' => ["{$id} blob 1 x\nx\n"];
        yield 'short payload' => ["{$id} blob 2\nx"];
        yield 'missing terminator' => ["{$id} blob 1\nx"];
        yield 'bad terminator' => ["{$id} blob 1\nx\r\n"];
        yield 'digest mismatch' => ["{$id} blob 1\ny\n"];
        foreach (['', '-1', '+1', '01', ' 1', '1 ', '1.0', '1e0', "1\r", '16777217', str_repeat('9', 60)] as $size) {
            yield 'size ' . $size => ["{$id} blob {$size}\nx\n"];
        }
    }

    #[Test]
    #[DataProvider('invalidFrames')]
    public function itRefusesDamagedFramesBeforeDelivery(string $frame): void
    {
        $batch = new BlobBatch(['a.php' => new BlobVersion(sha1("blob 1\0x"))]);
        $this->expectException(RuntimeException::class);
        foreach (str_split($frame) as $byte) {
            $batch->push($byte, static function (): void {
                self::fail('Delivered a damaged frame.');
            });
        }
        $batch->finish();
    }

    #[Test]
    public function itBoundsAnUnterminatedHeaderIncludingSpaceForLf(): void
    {
        $batch = new BlobBatch(['a.php' => new BlobVersion(sha1('x'))]);
        $batch->push(str_repeat('x', 127), static function (): void {});
        $this->expectException(RuntimeException::class);
        $batch->push('x', static function (): void {});
    }

    #[Test]
    public function itRefusesAnOversizeDeclarationBeforeTheFirstPayloadByte(): void
    {
        $id = sha1('x');
        $batch = new BlobBatch(['a.php' => new BlobVersion($id)]);
        $this->expectException(RuntimeException::class);
        $batch->push("{$id} blob 16777217\n", static function (): void {});
    }

    #[Test]
    public function itRejectsEvenOneExtraByteAfterACompleteBatch(): void
    {
        $id = sha1("blob 0\0");
        $batch = new BlobBatch(['a.php' => new BlobVersion($id)]);
        $batch->push("{$id} blob 0\n\n", static function (): void {});
        $this->expectException(RuntimeException::class);
        $batch->push("\n", static function (): void {});
    }
}
