<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Cache\Unit\Snapshot;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\RootFailure;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\RootRefusal;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\RootState;

#[CoversClass(RootState::class)]
final class RootStateTest extends TestCase
{
    private const GENERATION = '0123456789abcdef0123456789abcdef';

    #[Test]
    public function itCreatesFreshActiveGenerationsAndPreservesSignedExtremes(): void
    {
        $state = RootState::active(\PHP_INT_MIN, -1, \PHP_INT_MAX);
        self::assertFalse($state->frozen);
        self::assertMatchesRegularExpression('/\A[0-9a-f]{32}\z/', $state->generation);
        self::assertNotSame($state->generation, RootState::active(\PHP_INT_MIN, -1, \PHP_INT_MAX)->generation);
        $body = "qmx-history-v1+ledger2+slots8\nactive\n{$state->generation}\n" . \PHP_INT_MIN . "\n-1\n" . \PHP_INT_MAX . "\n";
        self::assertSame(self::record($body), $state->encode());
        self::assertEquals($state, RootState::decode($state->encode()));
    }

    #[Test]
    public function itPreservesFrozenStateAndPositionalBindings(): void
    {
        $bytes = self::record("qmx-history-v1+ledger2+slots8\nfrozen\n" . self::GENERATION . "\n3\n-2\n1\n");
        $state = RootState::decode($bytes);
        self::assertTrue($state->frozen);
        self::assertSame(self::GENERATION, $state->generation);
        self::assertSame([3, -2, 1], [$state->directory, $state->writers, $state->catalog]);
        self::assertSame($bytes, $state->encode());
    }

    #[Test]
    #[DataProvider('invalidInodes')]
    public function itRefusesInvalidBindingsOnCreationAndDecode(int $directory, int $writers, int $catalog): void
    {
        try {
            RootState::active($directory, $writers, $catalog);
            self::fail('Created a state with invalid bindings.');
        } catch (RootFailure $failure) {
            self::assertSame(RootRefusal::Invalid, $failure->reason);
        }

        $body = "qmx-history-v1+ledger2+slots8\nactive\n" . self::GENERATION . "\n{$directory}\n{$writers}\n{$catalog}\n";
        self::assertInvalid(self::record($body));
    }

    /** @return iterable<string, array{int, int, int}> */
    public static function invalidInodes(): iterable
    {
        yield 'zero directory' => [0, 2, 3];
        yield 'zero writers' => [1, 0, 3];
        yield 'zero catalog' => [1, 2, 0];
        yield 'same directory and writers' => [-1, -1, 3];
        yield 'same directory and catalog' => [1, 2, 1];
        yield 'same writers and catalog' => [1, 2, 2];
    }

    #[Test]
    #[DataProvider('invalidRecords')]
    public function itRefusesInvalidBytes(string $bytes): void
    {
        self::assertInvalid($bytes);
    }

    private static function assertInvalid(string $bytes): void
    {
        try {
            RootState::decode($bytes);
            self::fail('Decoded an invalid record.');
        } catch (RootFailure $failure) {
            self::assertSame(RootRefusal::Invalid, $failure->reason);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function invalidRecords(): iterable
    {
        $header = "qmx-history-v1+ledger2+slots8\nactive\n";
        $prefix = $header . self::GENERATION . "\n";
        $body = $prefix . "1\n2\n3\n";
        $bytes = self::record($body);
        yield 'empty' => [''];
        yield 'missing digest' => [$body];
        yield 'truncated digest' => [substr($bytes, 0, -2) . "\n"];
        yield 'uppercase digest' => [$body . strtoupper(hash('sha256', $body)) . "\n"];
        yield 'missing terminal LF' => [substr($bytes, 0, -1)];
        yield 'extra LF' => [$bytes . "\n"];
        yield 'trailing NUL' => [$bytes . "\0"];
        yield 'oversized' => [$bytes . str_repeat('x', 513)];
        yield 'variant changed' => [str_replace('active', 'frozen', $bytes)];
        yield 'roles swapped' => [str_replace("\n2\n3\n", "\n3\n2\n", $bytes)];
        yield 'generation changed' => [str_replace(self::GENERATION, str_repeat('a', 32), $bytes)];
        yield 'unknown version' => [self::record(str_replace('v1', 'v2', $body))];
        yield 'unknown variant' => [self::record(str_replace('active', 'open', $body))];
        yield 'v1 marker' => [self::record(str_replace('+ledger2+slots8', '+ledger1', $body))];
        yield 'legacy marker' => [self::record(str_replace('+ledger2+slots8', '', $body))];
        yield 'v2 marker without slots' => [self::record(str_replace('+slots8', '', $body))];
        yield 'wrong slot count' => [self::record(str_replace('+slots8', '+slots7', $body))];
        yield 'reordered header' => [self::record(str_replace($header, "active\nqmx-history-v1+ledger2+slots8\n", $body))];
        yield 'duplicate field' => [self::record($body . "3\n")];
        yield 'CRLF' => [self::record(str_replace("\n", "\r\n", $body))];

        foreach (['', strtoupper(self::GENERATION), str_repeat('g', 32), str_repeat('1', 31), str_repeat('1', 33)] as $generation) {
            yield "generation: {$generation}" => [self::record($header . $generation . "\n1\n2\n3\n")];
        }

        foreach (['', '-0', '01', '-01', '+1', ' 1', '1 ', '1.0', '1e0', "1\0", '9223372036854775808', '-9223372036854775809'] as $index => $inode) {
            yield "invalid decimal #{$index}" => [self::record($prefix . $inode . "\n2\n3\n")];
        }
    }

    private static function record(string $body): string
    {
        return $body . hash('sha256', $body) . "\n";
    }
}
