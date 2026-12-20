<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\RunTarget;

use Closure;
use Qualimetrix\Core\FileTarget\FileIdentity;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Infrastructure\Console\Refusal\AnswerChannel;
use Qualimetrix\Infrastructure\Console\Refusal\EnvironmentRefusal;
use Symfony\Component\Console\Output\OutputInterface;

/** Protects known inputs before any fallible source discovery. */
final class RunInputs
{
    /** @var array<string, TargetIdentity> */
    private array $inputs = [];

    private ?Closure $document = null;
    private ?Closure $resolved = null;
    private ?TargetIdentity $report = null;
    private bool $stdout = false;

    /**
     * @param Closure(): void $disableAnswer
     * @param Closure(): void $disableDiagnostics
     */
    public function __construct(
        private readonly Closure $disableAnswer,
        private readonly Closure $disableDiagnostics,
        public readonly ?OutputInterface $output = null,
    ) {}

    public function snapshot(): AnswerChannel
    {
        return new AnswerChannel($this->output, ProcessStreams::identity(1), ProcessStreams::identity(2));
    }

    public function reportOn(?TargetIdentity $target): void
    {
        $this->stdout = $target === null;
        $this->report = $target;
        $this->protectReport($this->snapshot());
    }

    private function protectReport(AnswerChannel $channels): void
    {
        if ($this->report !== null && $channels->carriesDiagnostics(TargetCollisions::identityOf($this->report))) {
            ($this->disableDiagnostics)();
        }
        if ($this->stdout && $channels->sharedNonInteractive()) {
            ($this->disableDiagnostics)();
        }
    }

    /** @param Closure(?FileIdentity): ?string $lookup */
    public function register(Closure $lookup): ?string
    {
        $this->document ??= $lookup;
        if ($lookup !== $this->document) {
            $this->resolved = $lookup;
        }

        return $this->recheck();
    }

    public function recheck(): ?string
    {
        $channels = $this->snapshot();
        $this->protectReport($channels);
        $document = $this->document;
        if ($document === null) {
            return null;
        }
        $read = $this->inspect($channels, fn(?FileIdentity $id): ?string => $this->readAs($id, $document));
        $resolved = $this->resolved;
        if ($resolved !== null) {
            // A newly redirected regular stream can trigger the first source walk.
            // Never retry a failed walk while presenting its refusal.
            $this->resolved = null;
            $source = $this->inspect($channels, $resolved);
            $this->resolved = $resolved;
            $read ??= $source;
        }

        return $read;
    }

    public function assertAnswerAvailable(?string $read): void
    {
        if ($this->stdout && $read !== null) {
            throw EnvironmentRefusal::aboutStandardOutput(\sprintf('standard output and %s name the same input target', $read));
        }
    }

    /** @param Closure(?FileIdentity): ?string $lookup */
    private function inspect(AnswerChannel $channels, Closure $lookup): ?string
    {
        $read = $channels->answerInput($lookup);
        if ($read !== null || $channels->stdout === null) {
            ($this->disableAnswer)();
        }
        if ($channels->diagnosticIsInput($lookup)) {
            ($this->disableDiagnostics)();
        }

        return $read;
    }

    /** @param array<string, string> $inputs */
    public function remember(array $inputs): void
    {
        foreach ($inputs as $subject => $spelling) {
            $this->inputs[$subject] = TargetAccess::input($spelling);
        }
    }

    /**
     * @param array<string, TargetIdentity> $judged
     * @param array<string, string> $siblings
     */
    public static function assertCacheClearSafe(array $judged, array $siblings, string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }
        $root = AbsolutePath::fromString($directory)->canonicalize()->value();
        foreach ($judged as $subject => $target) {
            $sibling = $siblings[$subject] ?? null;
            if (self::within($target->path?->value(), $root) || self::within($sibling, $root)) {
                throw EnvironmentRefusal::aboutFile($target->spelling, 'clear cache', 'cache directory contains a claimed output target');
            }
        }
    }

    private static function within(?string $path, string $root): bool
    {
        return $path !== null && str_starts_with(rtrim($path, '/') . '/', rtrim($root, '/') . '/');
    }

    /** @param Closure(?FileIdentity): ?string $lookup */
    private function readAs(?FileIdentity $identity, Closure $lookup): ?string
    {
        foreach ($this->inputs as $subject => $input) {
            if (TargetCollisions::overlaps($identity, TargetCollisions::identityOf($input))) {
                return $subject;
            }
        }

        return $lookup($identity);
    }

    /**
     * @param array<string, TargetIdentity> $judged
     * @param Closure(?FileIdentity): ?string $lookup
     */
    public function assertSeparateFromInputs(array $judged, Closure $lookup): void
    {
        foreach ($judged as $outputSubject => $output) {
            $read = $this->readAs(TargetCollisions::identityOf($output), $lookup);
            foreach ($this->inputs as $subject => $input) {
                if ($input->path !== null && $output->path?->equals($input->path) === true) {
                    $read = $subject;
                }
            }
            if ($read !== null) {
                throw EnvironmentRefusal::aboutFile(
                    $output->spelling,
                    'use',
                    \sprintf('%s and %s name the same input target', $outputSubject, $read),
                );
            }
        }
    }
}
