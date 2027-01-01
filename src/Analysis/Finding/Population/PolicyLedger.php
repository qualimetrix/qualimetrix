<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Finding\Population;

use Closure;
use LogicException;
use Qualimetrix\Analysis\Finding\Contract\Channel\FindingChannel;
use Qualimetrix\Analysis\Finding\Contract\Finding;
use Qualimetrix\Analysis\Finding\Contract\Population\PolicyCoverage;
use Qualimetrix\Analysis\Finding\Contract\Population\PolicyObligation;

/**
 * @phpstan-import-type Answer from PolicyCoverage
 * @phpstan-import-type Evidence from PolicyCoverage
 */
final class PolicyLedger
{
    /** @var array<string, array<string, PolicyObligation>> */
    private array $pending = [];
    /** @var list<Answer> */
    private array $answers = [];

    private ?PolicyCoverage $frozen = null;

    /** @var array<string, array<string, true>> Selected validator coordinates only. */
    private array $audits = [];
    /** @var list<string> */
    private array $owners = [];
    /** @var list<string>|null Null in a rule slot. */
    private ?array $validatorChannels = null;
    /** @var list<Finding> Retain object identity until the validator returns. */
    private array $recorded = [];

    /** @param Closure(FindingChannel): bool $validatorChannel */
    public function __construct(private readonly PolicyCoverage $seed, Closure $validatorChannel)
    {
        foreach ($seed->answers as $answer) {
            $item = $answer['obligation'];
            if ($answer['state'] === 'skipped') {
                $this->answers[] = $answer;
            } else {
                $this->pending[$item->owner][$item->key] = $item;
                if ($validatorChannel($item->channel)) {
                    $this->audits[$item->channel->code][$item->level->value] = true;
                }
            }
        }
    }

    /** @param list<string> $owners */
    public function enterRule(array $owners): void
    {
        $this->owners = $owners;
    }

    /** @param list<Finding> $findings */
    public function verifyRule(array $findings): void
    {
        $audit = array_find($findings, $this->isSelectedAudit(...));
        if ($audit !== null) {
            throw new LogicException(\sprintf(
                'Rule "%s" returned a policy audit finding on %s:%s. Only its validator may publish this finding.',
                $this->owners[0],
                $audit->code,
                $audit->level()->value,
            ));
        }
        $this->owners = [];
    }

    private function isSelectedAudit(Finding $finding): bool
    {
        return isset($this->audits[$finding->code][$finding->level()->value]);
    }

    /** @param list<string> $channels */
    public function enterValidator(string $owner, array $channels): void
    {
        $this->owners = [$owner];
        $this->validatorChannels = $channels;
    }

    /** @param list<Finding> $findings */
    public function verifyValidator(array $findings): void
    {
        $returned = array_filter($findings, $this->isSelectedAudit(...));
        $expected = array_map(spl_object_id(...), $this->recorded);
        $actual = array_map(spl_object_id(...), $returned);
        sort($expected);
        sort($actual);
        if ($expected !== $actual) {
            throw new LogicException('Recorded policy breaches must match returned validator findings for ' . $this->owners[0] . '.');
        }
        $this->recorded = [];
        $this->owners = [];
        $this->validatorChannels = null;
    }

    public function expects(string $owner, string $key): bool
    {
        $item = $this->pending[$owner][$key] ?? null;
        if ($this->frozen !== null || $item === null || !\in_array($owner, $this->owners, true)) {
            return false;
        }
        $audit = isset($this->audits[$item->channel->code][$item->level->value]);
        return $this->validatorChannels === null ? !$audit : $audit && \in_array($item->channel->code, $this->validatorChannels, true);
    }

    /**
     * @param list<string> $reasons
     * @param list<Finding> $breaches
     * @param list<Evidence> $evidence
     */
    public function record(string $owner, string $key, array $reasons, array $breaches, ?string $skipped, int $outside = 0, array $evidence = []): void
    {
        if ($this->frozen !== null) {
            throw new LogicException('Policy coverage has already been published.');
        }
        if (!$this->expects($owner, $key) || ($breaches !== [] && $this->validatorChannels === null)) {
            throw new LogicException("Unauthorized, unexpected or duplicate policy answer: $owner / $key.");
        }
        $item = $this->pending[$owner][$key];
        self::validateReasons($reasons, $skipped, $breaches);
        $details = self::details($item, $breaches);
        $observations = array_map(self::observation(...), $evidence);
        array_push($this->recorded, ...$breaches);
        unset($this->pending[$owner][$key]);
        $this->answers[] = [
            'obligation' => $item,
            'state' => $skipped !== null ? 'skipped' : ($reasons === [] ? 'evaluated' : 'unjudged'),
            'reasons' => $skipped === null ? self::strings($reasons) : [$skipped],
            'breaches' => $details,
            'outside' => $outside,
            ...($observations === [] ? [] : ['evidence' => $observations]),
        ];
    }

    /**
     * Copy each value to detach references held by the producer.
     *
     * @param Evidence $entry
     *
     * @return Evidence
     */
    private static function observation(array $entry): array
    {
        if (isset($entry['category'])) {
            $site = $entry['site'];
            return [
                'category' => $entry['category'], 'view' => $entry['view'], 'from' => $entry['from'], 'to' => $entry['to'],
                'roots' => self::strings($entry['roots']),
                'relations' => $entry['relations'] === null ? null : self::strings($entry['relations']),
                'source' => $entry['source'], 'grantSource' => $entry['grantSource'],
                'reserveSource' => $entry['reserveSource'], 'reserve' => $entry['reserve'],
                'omissions' => self::strings($entry['omissions']), 'status' => $entry['status'],
                'partialRanking' => $entry['partialRanking'],
                'site' => $site === null ? null : [
                    'declaration' => $site['declaration'], 'target' => $site['target'], 'file' => $site['file'],
                    'line' => $site['line'], 'kind' => $site['kind'],
                ],
            ];
        }
        return [
            'view' => $entry['view'], 'root' => $entry['root'], 'file' => $entry['file'],
            'reason' => $entry['reason'], 'source' => $entry['source'], 'status' => $entry['status'],
        ];
    }

    /**
     * @param list<string> $values
     *
     * @return list<string>
     */
    private static function strings(array $values): array
    {
        return array_map(static fn(string $value): string => $value, $values);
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
        if ($this->owners !== []) {
            throw new LogicException('Cannot freeze policy coverage before the executing slot finishes.');
        }
        if ($this->frozen !== null) {
            return $this->frozen;
        }
        $answers = $this->answers;
        foreach ($this->seed->answers as $answer) {
            $item = $answer['obligation'];
            if (isset($this->pending[$item->owner][$item->key])) {
                $answers[] = $answer;
            }
        }
        return $this->frozen = new PolicyCoverage($this->seed->sources, $answers);
    }
}
