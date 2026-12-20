<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\RunTarget;

use LogicException;
use Qualimetrix\Core\FileTarget\FileIdentity;
use Qualimetrix\Core\FileTarget\FileTargetFailure;
use Qualimetrix\Core\FileTarget\Publication\HeldTarget;
use Qualimetrix\Core\FileTarget\Publication\PreparedTarget;
use Qualimetrix\Core\FileTarget\Resolution\ResolvedTarget;
use Qualimetrix\Core\FileTarget\TargetKind;
use Qualimetrix\Infrastructure\Console\Refusal\FileTargetRefusal;
use Throwable;

/** Keeps each acquisition reachable by exhaustion cleanup even during a partial claim. */
final class ClaimedTargets
{
    /** @var array<string, HeldTarget> */
    private array $held = [];

    /** @var array<string, PreparedTarget> */
    private array $prepared = [];

    private ?FileIdentity $checkedStandardOutput = null;

    /** @param array<string, ResolvedTarget> $judged */
    public function claim(array $judged): void
    {
        foreach ($judged as $subject => $target) {
            try {
                if ($subject !== '--log-file' && \in_array($target->kind, [TargetKind::Regular, TargetKind::Absent], true)) {
                    $this->prepared[$subject] = PreparedTarget::prepare($target);
                } else {
                    $this->held[$subject] = HeldTarget::claim($target);
                }
            } catch (FileTargetFailure $failure) {
                throw FileTargetRefusal::forOption($subject, $failure);
            }
        }
    }

    /** @param array<string, TargetIdentity> $judged */
    public function verify(array $judged, ?FileIdentity $stdout): void
    {
        TargetCollisions::assertAfterClaim($this->identities(), $judged, $stdout);
        $this->checkedStandardOutput = $stdout;
    }

    public function document(string $subject): PreparedTarget|HeldTarget
    {
        return $this->prepared[$subject] ?? $this->held[$subject] ?? throw new LogicException('Target is not available for publication: ' . $subject);
    }

    public function log(): ?HeldTarget
    {
        return $this->held['--log-file'] ?? null;
    }

    public function outputAttempted(): bool
    {
        return isset($this->prepared['--output']) && $this->prepared['--output']->publicationState() !== 'pending';
    }

    /** @return iterable<string, ?FileIdentity> */
    public function identities(): iterable
    {
        foreach ($this->held as $subject => $target) {
            yield $subject => $target->identity();
        }
        foreach ($this->prepared as $subject => $target) {
            yield $subject => $target->target()->identity;
        }
    }

    public function collidingSubject(FileIdentity $identity): ?string
    {
        foreach ($this->prepared as $subject => $target) {
            if (TargetCollisions::overlaps($identity, $target->target()->identity) || $identity->sameAs($target->siblingIdentity())) {
                return $subject;
            }
        }
        // Claim already applied the explicit descriptor and terminal policy to this exact stdout.
        if (TargetCollisions::overlaps($identity, $this->checkedStandardOutput)) {
            return null;
        }
        foreach ($this->held as $subject => $target) {
            if ($identity->sameAs($target->identity())) {
                return $subject;
            }
        }

        return null;
    }

    /**
     * @param array<string, ResolvedTarget> $judged
     *
     * @return array<string, string>
     */
    public function siblings(array $judged): array
    {
        $siblings = [];
        foreach ($this->prepared as $subject => $target) {
            if ($target->target() === ($judged[$subject] ?? null)) {
                $siblings[$subject] = $target->siblingPath();
            }
        }

        return $siblings;
    }

    public function release(): ?Throwable
    {
        $this->checkedStandardOutput = null;
        $failure = self::releaseAll($this->prepared, static fn(PreparedTarget $target) => $target->discard());
        $this->prepared = [];
        $heldFailure = self::releaseAll($this->held, static fn(HeldTarget $target) => $target->release());
        $this->held = [];

        return $failure ?? $heldFailure;
    }

    /** @template T of HeldTarget|PreparedTarget
     * @param array<string, T> $targets
     * @param callable(T): void $release
     */
    private static function releaseAll(array $targets, callable $release): ?Throwable
    {
        $failure = null;
        foreach ($targets as $target) {
            try {
                $release($target);
            } catch (Throwable $caught) {
                $failure ??= $caught;
            }
        }

        return $failure;
    }
}
