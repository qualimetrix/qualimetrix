<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Refusal;

use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationOrigin;

use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationRefusal;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\RefusedPosition;
use Qualimetrix\Infrastructure\Console\Publication\AnswerChannel;
use Qualimetrix\Reporting\Publication\PublishedUtf8;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Output\StreamOutput;

final class RefusalEnvelope
{
    /**
     * Encodes the `{error, exit_code, position, source}` envelope before the
     * presenter commits to the first write.
     *
     * `position` is the refusal's {@see RefusedPosition} — `{path, written,
     * accepted, closed}` — and `null` whenever the run ended without one: a
     * refusal about a whole document, a command-line value, a merged value
     * (even when the sentence names its key), the fallback, an internal
     * error. What `path` and `written` promise is what `RefusedPosition`
     * promises, no more. The key is always present, so the document's shape
     * does not depend on what ended the run. The text path does not print it:
     * the wording of `$message` already names the key for a reader.
     *
     * `source` lists every source a {@see ConfigurationRefusal} names —
     * `{kind, name, imported_by}`, one entry, or each contributing layer of a
     * refusal across layers — and is `null` for an outcome that is not one.
     *
     * Invalid bytes are percent-escaped because a refusal can quote raw argv
     * bytes. A JSON encoding failure would turn the refused input into
     * ConsoleExitCode::InternalError instead of its committed refusal status.
     *
     * @param ?list<ConfigurationOrigin> $sources
     */
    public static function encode(string $message, int $exitCode, ?RefusedPosition $position, ?array $sources): string
    {
        return PublishedUtf8::encodeJsonObject(
            [
                'error' => $message,
                'exit_code' => $exitCode,
                'position' => self::positionDocument($position),
                'source' => $sources === null ? null : array_map(self::sourceDocument(...), $sources),
            ],
            \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES,
        ) . "\n";
    }

    public static function deliver(OutputInterface $output, string $payload, AnswerChannel $channels): bool
    {
        // amphp can leave STDOUT non-blocking after worker communication. A
        // direct full write is needed here because StreamOutput ignores false
        // and short fwrite results, leaving an exit with no diagnostic.
        if ($output instanceof StreamOutput) {
            $stream = $channels->answerStream;
            if (!\is_resource($stream)) {
                return false;
            }

            return self::writeStream($stream, $payload);
        }

        // Non-stream outputs retain their own raw, quiet write semantics.
        $output->write($payload, false, OutputInterface::OUTPUT_RAW | OutputInterface::VERBOSITY_QUIET);

        return true;
    }

    /** @param resource $stream */
    private static function writeStream($stream, string $payload): bool
    {
        set_error_handler(static fn(int $severity, string $message): bool => true);

        try {
            if (!stream_set_blocking($stream, true)) {
                return false;
            }
            $length = \strlen($payload);
            $offset = 0;
            while ($offset < $length) {
                $written = fwrite($stream, substr($payload, $offset));
                if ($written === false || $written === 0) {
                    return false;
                }
                $offset += $written;
            }

            return fflush($stream);
        } finally {
            restore_error_handler();
        }
    }

    /**
     * One source as every structured document publishes it: the refusal
     * envelope's `source` entries and a report's configuration diagnostics.
     *
     * @return array{kind: string, name: ?string, imported_by: ?array<string, mixed>}
     */
    public static function sourceDocument(ConfigurationOrigin $origin): array
    {
        return [
            'kind' => $origin->source()->value,
            'name' => $origin->locator(),
            'imported_by' => $origin->importer() === null ? null : self::sourceDocument($origin->importer()),
        ];
    }

    /** @return ?array{path: list<string>, written: string, accepted: list<string>, closed: bool} */
    private static function positionDocument(?RefusedPosition $position): ?array
    {
        if ($position === null) {
            return null;
        }

        return [
            'path' => $position->segments,
            'written' => $position->written,
            'accepted' => $position->accepted,
            'closed' => $position->closed,
        ];
    }
}
