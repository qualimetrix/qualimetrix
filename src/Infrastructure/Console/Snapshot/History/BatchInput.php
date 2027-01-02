<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Snapshot\History;

use InvalidArgumentException;
use JsonException;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationRefusal;
use Qualimetrix\Infrastructure\Console\Invocation\CommandLineSpelling;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;

/**
 * @phpstan-type Criteria array{key:string, level:string, minimum:?string, consumers:?string, marked:?string}
 * @phpstan-type Question array{'show'}|array{'deps', string}|array{'metrics:show', string}|array{'metrics:rank', Criteria}
 */
final readonly class BatchInput
{
    public string $id;
    public string $format;
    public int $limit;
    /** @var non-empty-list<Question> */
    public array $questions;

    public function __construct(InputInterface $input)
    {
        $this->id = HistoryInput::requiredId($input);
        $this->format = $input->getOption('format');
        $this->limit = (int) $input->getOption('limit');
        $this->questions = self::parse($input->getOption('ask'));
    }

    public static function define(InputDefinition $definition): void
    {
        $definition->addArgument(new InputArgument('id', InputArgument::REQUIRED, 'Full snapshot ID'));
        $definition->addOption(new InputOption('ask', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'JSON array of strings (repeat 1 to 32 times, up to 16384 bytes each)'));
    }

    /** @return non-empty-list<Question> */
    public static function parse(mixed $values): array
    {
        $items = \is_array($values) ? array_values($values) : [$values];
        if ($items === [] || \count($items) > 32) {
            throw ConfigurationRefusal::aboutCommandLineInput('--ask', 'Expected 1 to 32 questions.');
        }
        $questions = [];
        foreach ($items as $index => $item) {
            $number = $index + 1;
            try {
                $raw = CommandLineSpelling::of($item, '--ask');
                $questions[] = self::question($raw);
            } catch (InvalidArgumentException|ConfigurationRefusal $failure) {
                throw ConfigurationRefusal::aboutCommandLineInput('--ask', "Question {$number}: " . $failure->getMessage());
            }
        }

        return $questions;
    }

    /** @return Question */
    private static function question(string $raw): array
    {
        if (\strlen($raw) > 16384) {
            throw new InvalidArgumentException('Each --ask must fit in 16384 bytes.');
        }
        try {
            $parts = json_decode($raw, false, 2, \JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new InvalidArgumentException('Expected a JSON array of strings.');
        }
        if (!\is_array($parts) || !array_is_list($parts) || $parts === []) {
            throw new InvalidArgumentException('Expected a non-empty JSON array of strings.');
        }
        foreach ($parts as $part) {
            if (!\is_string($part) || trim($part) === '') {
                throw new InvalidArgumentException('Expected non-blank strings.');
            }
        }

        return self::operation($parts);
    }

    /**
     * @param non-empty-list<string> $parts
     *
     * @return Question
     */
    private static function operation(array $parts): array
    {
        return match (true) {
            $parts === ['show'] => ['show'],
            $parts[0] === 'deps' && \count($parts) === 2 => ['deps', $parts[1]],
            $parts[0] === 'metrics:show' && \count($parts) === 2 => ['metrics:show', $parts[1]],
            $parts[0] === 'metrics:rank' && \count($parts) >= 3 => ['metrics:rank', self::criteria($parts[1], $parts[2], \array_slice($parts, 3))],
            default => throw new InvalidArgumentException('Unknown question or wrong number of arguments. See snapshot:batch --help.'),
        };
    }

    /**
     * @param list<string> $options
     *
     * @return Criteria
     */
    private static function criteria(string $key, string $level, array $options): array
    {
        $values = [];
        foreach ($options as $option) {
            [$name, $value] = explode('=', $option, 2) + [1 => ''];
            if (!\in_array($name, ['min', 'consumers', 'marked'], true) || isset($values[$name]) || trim($value) === '') {
                throw new InvalidArgumentException('Expected min=VALUE, consumers=VIEW or marked=VIEW, each at most once.');
            }
            $values[$name] = $value;
        }
        if (isset($values['consumers'], $values['marked'])) {
            throw new InvalidArgumentException('Choose only one of consumers and marked.');
        }

        return [
            'key' => $key, 'level' => $level, 'minimum' => $values['min'] ?? null,
            'consumers' => $values['consumers'] ?? null, 'marked' => $values['marked'] ?? null,
        ];
    }
}
