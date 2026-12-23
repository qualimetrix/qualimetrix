<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Composer\Observation;

use Qualimetrix\Analysis\Snapshot\Contract\Capture\InstallEvidence;
use Qualimetrix\Infrastructure\Composer\Declaration\Observation\DeclarationAttempts;
use Qualimetrix\Infrastructure\Composer\Declaration\Observation\DeclarationObservationUnavailable;
use Qualimetrix\Infrastructure\Composer\Declaration\Observation\DeclarationRead;
use Qualimetrix\Infrastructure\Composer\Declaration\Observation\ReferenceDeclarations;

/** Only owner-replayed spelling and ancestry questions may trigger a live class lookup. */
final class InstallQuestions
{
    /** @param list<array{string, ?string}> $graphQuestions */
    public static function matchAnswers(DeclarationAttempts $attempts, InstallEvidence $install, array $graphQuestions): bool
    {
        if (!$attempts->begin()) {
            throw new DeclarationObservationUnavailable();
        }
        try {
            if (!self::ask($attempts->referenceSource(), $install, $graphQuestions)) {
                return false;
            }
            $journal = $attempts->finish() ?? throw new DeclarationObservationUnavailable();

            return self::sameReads($install, $journal['events']);
        } finally {
            $attempts->abort();
        }
    }

    /** @param list<array{string, ?string}> $graphQuestions */
    private static function ask(ReferenceDeclarations $source, InstallEvidence $install, array $graphQuestions): bool
    {
        foreach ($graphQuestions as [$name, $spelling]) {
            if (!self::allowed($install, $name) || $source->supertypesOf($name)->declaredSpelling !== $spelling) {
                return false;
            }
        }
        foreach ($install->demands as $question) {
            if (\is_bool($question)) {
                if ($source->isConfigured() !== $question) {
                    return false;
                }
                continue;
            }
            if (!self::allowed($install, $question)) {
                return false;
            }
            $source->supertypesOf($question);
        }

        return true;
    }

    private static function allowed(InstallEvidence $install, string $name): bool
    {
        // Placement appends the class suffix to a PSR-4 directory. Reject path syntax even after replay.
        return isset($install->answers[$name])
            && preg_match('/\A\\\\?[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*(?:\\\\[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*)*+\z/', $name) === 1;
    }

    /** @param list<bool|DeclarationRead> $events */
    private static function sameReads(InstallEvidence $install, array $events): bool
    {
        // ReferenceDeclarations records one cold event per exact name, including misses.
        if (\count($events) !== \count($install->answers)) {
            return false;
        }
        foreach ($events as $read) {
            if (!$read instanceof DeclarationRead) {
                return false;
            }
            $expected = $install->answers[$read->request];
            if ($read->path !== $expected->path || $read->digest !== $expected->digest || $read->length !== $expected->length
                || (array) $read->answer !== (array) $expected->answer
            ) {
                return false;
            }
        }

        return true;
    }
}
