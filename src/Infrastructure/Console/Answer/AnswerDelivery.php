<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Answer;

use BackedEnum;
use Closure;
use Exception;
use InvalidArgumentException;
use JsonSerializable;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationOrigin;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationRefusal;
use Qualimetrix\Infrastructure\Console\Invocation\CommandLineSpelling;
use Qualimetrix\Infrastructure\Console\Refusal\RefusalPresenter;
use Qualimetrix\Infrastructure\Console\Terminal\ReportPublication\OutputHelper;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/** Runs a command that prints one answer as text or JSON, and refuses in the format it was asked for. */
final readonly class AnswerDelivery
{
    private const array SUPPORTED_FORMATS = ['text', 'json'];

    public function __construct(private RefusalPresenter $refusalPresenter) {}

    /** @param Closure('text'|'json'): int $answer */
    public function deliver(InputInterface $input, OutputInterface $output, Closure $answer): int
    {
        // The envelope's format is the one written, read before anything can
        // refuse; a value of another type is refused inside the ladder below.
        $rawFormat = $input->getOption('format');
        $format = \is_string($rawFormat) ? $rawFormat : null;

        $this->refusalPresenter->beginInvocation()->format = $format;
        try {
            $format = $this->prepare($input);
            return $answer($format);
        } catch (ConfigurationRefusal $refusal) {
            // First clause: the carrier is a RuntimeException, and the
            // `catch (Exception)` clause below would otherwise catch it and
            // answer with the wrong text and, on a product defect, the wrong
            // code. `$format` here is always one of `self::SUPPORTED_FORMATS`
            // or the raw (possibly invalid) value read above — the presenter
            // decides the stream from {@see MachineReadableFormats}, not from
            // whether this command itself supports the value, so an unknown
            // `--format` still lands on stdout as a JSON envelope when it
            // names a JSON-document format (e.g. `--format=sarif`, which
            // this command does not support) and falls through to stderr for
            // any other value.
            return $this->refusalPresenter->refusal($output, $format, $refusal);
        } catch (InvalidArgumentException $failure) {
            // Named secondary signal for code 3: an
            // `InvalidArgumentException` that never became a
            // carrier. Read as the caller's mistake, exactly as `check` reads
            // it — the path and symbol value objects throw the same class on
            // a violated invariant, and one of those is a bug in the tool
            // wearing a configuration error's clothes. Diverging from `check`
            // here would be worse — one malformed option, two exit codes,
            // depending on which command saw it — so the coarseness is
            // inherited deliberately.
            return $this->refusalPresenter->fallbackRefusal($output, $format, $failure);
        } catch (Exception $failure) {
            // `Exception` and not `Throwable`: an `Error` is a bug in the tool.
            // The shared classifier distinguishes environment failures from
            // unexpected exceptions while preserving the command's envelope.
            return $this->refusalPresenter->unhandled($output, $format, $failure);
        } finally {
            $this->refusalPresenter->channels()->freeze();
            $this->refusalPresenter->endInvocation();
        }
    }

    /** @return 'text'|'json' */
    public function prepare(InputInterface $input, ?string $unknownFormat = null): string
    {
        OutputHelper::observeInputs($input, $this->refusalPresenter->channels());
        $format = self::option($input, 'format') ?? '';
        if (!\in_array($format, self::SUPPORTED_FORMATS, true)) {
            // A refusal like any other the command raises later: the
            // carrier lets one `catch` clause own presentation instead of
            // every check duplicating the JSON/text branch inline.
            throw ConfigurationRefusal::aboutCommandLineInput(
                '--format',
                $unknownFormat ?? \sprintf(
                    'Unknown format "%s". Supported formats: %s.',
                    $format,
                    implode(', ', self::SUPPORTED_FORMATS),
                ),
            );
        }

        return $format;
    }

    /** @return Closure(Closure): void */
    public function inputProtection(OutputInterface $output, string $format): Closure
    {
        return OutputHelper::inputProtection($output, $this->refusalPresenter->channels(), $format);
    }

    /** @return array{kind: string, name: ?string, imported_by: ?array<string, mixed>} */
    public static function sourceDocument(ConfigurationOrigin|string $source): array
    {
        return $source instanceof ConfigurationOrigin ? \Qualimetrix\Infrastructure\Console\Refusal\RefusalEnvelope::sourceDocument($source)
            : ['kind' => $source, 'name' => null, 'imported_by' => null];
    }

    public static function sourceText(ConfigurationOrigin|string $source): string
    {
        $text = $source instanceof ConfigurationOrigin ? $source->describe() : $source;
        return strtr(addcslashes($text, "\000..\037\177"), [
            mb_chr(0x0085, 'UTF-8') => '\u0085',
            mb_chr(0x2028, 'UTF-8') => '\u2028',
            mb_chr(0x2029, 'UTF-8') => '\u2029',
        ]);
    }

    /** @param array<string, mixed> $document */
    public static function encode(array $document): string
    {
        return \Qualimetrix\Reporting\Publication\PublishedUtf8::encodeJsonObject(array_map(self::scalarTree(...), $document), \JSON_UNESCAPED_SLASHES | \JSON_PRESERVE_ZERO_FRACTION);
    }

    private static function scalarTree(mixed $value): mixed
    {
        if ($value instanceof BackedEnum) {
            return $value->value;
        }
        if ($value instanceof JsonSerializable) {
            $value = $value->jsonSerialize();
        }
        if (\is_object($value)) {
            $value = get_object_vars($value);
        }
        return \is_array($value) ? array_map(self::scalarTree(...), $value) : $value;
    }

    public function publish(OutputInterface $output, string $format, string $content): void
    {
        if ($format === 'json') {
            OutputHelper::writeJson($output, $content, $this->refusalPresenter->channels());
        } else {
            OutputHelper::write($output, $content);
        }
    }

    public static function option(InputInterface $input, string $name): ?string
    {
        return CommandLineSpelling::option($input, $name);
    }
}
