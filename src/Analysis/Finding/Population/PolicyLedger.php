<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Finding\Population;

use LogicException;
use Qualimetrix\Analysis\Finding\Contract\Finding;
use Qualimetrix\Analysis\Finding\Contract\Population\PolicyCoverage;
use Qualimetrix\Analysis\Finding\Contract\Population\PolicyObligation;

/** @phpstan-import-type Answer from PolicyCoverage */
final class PolicyLedger
{
    /** @var array<string, array<string, PolicyObligation>> */
    private array $pending = [];
    /** @var list<Answer> */
    private array $answers = [];

    private ?PolicyCoverage $frozen = null;

    public function __construct(private readonly PolicyCoverage $seed)
    {
        foreach ($seed->answers as $answer) {
            $item = $answer['obligation'];
            if ($answer['state'] === 'skipped') {
                $this->answers[] = $answer;
            } else {
                $this->pending[$item->owner][$item->key] = $item;
            }
        }
    }

    public function expects(string $owner, string $key): bool
    {
        return $this->frozen === null && isset($this->pending[$owner][$key]);
    }

    /**
     * @param list<string> $reasons
     * @param list<Finding> $breaches
     */
    public function record(string $owner, string $key, array $reasons, array $breaches, ?string $skipped): void
    {
        if ($this->frozen !== null) {
            throw new LogicException('Policy coverage has already been published.');
        }
        $item = $this->pending[$owner][$key] ?? throw new LogicException("Unexpected or duplicate policy answer: $owner / $key.");
        self::validateReasons($reasons, $skipped, $breaches);
        $details = self::details($item, $breaches);
        unset($this->pending[$owner][$key]);
        $this->answers[] = [
            'obligation' => $item,
            'state' => $skipped !== null ? 'skipped' : ($reasons === [] ? 'evaluated' : 'unjudged'),
            'reasons' => $skipped === null ? $reasons : [$skipped],
            'breaches' => $details,
        ];
    }

    /**
     * @param list<string> $reasons
     * @param list<Finding> $breaches
     */
    private static function validateReasons(array $reasons, ?string $skipped, array $breaches): void
    {
        if ($skipped !== null && (trim($skipped) === '' || $breaches !== [] || $reasons !== [])) {
            throw new LogicException('A skipped policy check needs a reason and cannot report breaches.');
        }
        if (array_any($reasons, static fn(string $reason): bool => trim($reason) === '')) {
            throw new LogicException('An unresolved policy check needs non-empty reasons.');
        }
    }

    /**
     * @param list<Finding> $breaches
     *
     * @return list<array{reference:string, channel:string, message:string, path:string, line:?int}>
     */
    private static function details(PolicyObligation $item, array $breaches): array
    {
        $details = [];
        foreach ($breaches as $finding) {
            if ($finding->code !== $item->channel->code || $finding->level() !== $item->level) {
                throw new LogicException('A policy breach must belong to its declared channel and level.');
            }
            $details[] = ['reference' => $finding->getFingerprint(), 'channel' => $finding->code, 'message' => $finding->message, 'path' => $finding->location->pathString(), 'line' => $finding->location->line];
        }
        return $details;
    }

    public function freeze(): PolicyCoverage
    {
        if ($this->frozen !== null) {
            return $this->frozen;
        }
        $answers = $this->answers;
        foreach ($this->seed->answers as $answer) {
            $item = $answer['obligation'];
            if ($this->expects($item->owner, $item->key)) {
                $answers[] = $answer;
            }
        }
        return $this->frozen = new PolicyCoverage($this->seed->sources, $answers);
    }
}
