<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Snapshot\History;

use Closure;
use InvalidArgumentException;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationRefusal;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\FixedQuestions;
use Qualimetrix\Core\ProductIdentity;
use Qualimetrix\Infrastructure\Console\Snapshot\Query\LinkText;
use Qualimetrix\Infrastructure\Console\Snapshot\Query\QueryAnswer;
use Qualimetrix\Infrastructure\Console\Snapshot\SnapshotFailure;

/** @phpstan-import-type Question from BatchInput */
final readonly class BatchAnswers
{
    private const int MAX_BYTES = 16 * 1024 * 1024;

    /** @param Closure(): ?int $signal */
    public function __construct(private BatchInput $batch, private Closure $signal) {}

    public function render(FixedQuestions $fixed): QueryAnswer
    {
        $json = $this->batch->format === 'json';
        $content = $json ? self::header($fixed) : '';
        $bytes = 0;
        foreach ($this->batch->questions as $index => $question) {
            SnapshotFailure::checkCancellation(($this->signal)());
            try {
                $answer = $this->answer($fixed, $question);
                $bytes += \strlen($answer);
                if ($bytes > self::MAX_BYTES) {
                    throw new InvalidArgumentException('Combined answers exceed 16 MiB. Reduce --limit or ask fewer questions.');
                }
                // Allow for a copy of the growing string during reallocation.
                $fixed->reserve(\strlen($content) + \strlen($answer) + 4);
                if ($json && $index > 0) {
                    $content .= ',';
                }
                $content .= $answer;
                unset($answer);
            } catch (InvalidArgumentException $failure) {
                $number = $index + 1;
                throw ConfigurationRefusal::aboutCommandLineInput('--ask', "Question {$number}: " . $failure->getMessage());
            }
        }
        if ($json) {
            $content .= "]}\n";
        }

        return QueryAnswer::rendered($content, $fixed->summary);
    }

    private static function header(FixedQuestions $fixed): string
    {
        $fields = ['meta' => ProductIdentity::meta(gmdate('c')), 'id' => $fixed->summary['id'], 'complete' => $fixed->summary['complete']];

        return substr(json_encode($fields, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES), 0, -1) . ',"answers":[';
    }

    /** @param Question $question */
    private function answer(FixedQuestions $fixed, array $question): string
    {
        $limit = $this->batch->limit;
        if ($question[0] === 'show') {
            return SnapshotPresenter::render($fixed->summary, $this->batch->format, $limit);
        }
        $answer = match ($question[0]) {
            'deps' => QueryAnswer::to(
                static fn(): array => $fixed->ask('deps', ['class' => $question[1]], $limit),
                $fixed->summary,
                static fn(array $data): iterable => LinkText::neighbors($data, 'dependencies'),
            ),
            'metrics:show' => QueryAnswer::metrics($fixed->metricShow($question[1], $limit)),
            'metrics:rank' => QueryAnswer::metrics($fixed->metricRank($question[1], $limit)),
        };

        return $answer->render($this->batch->format);
    }
}
