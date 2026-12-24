<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Composer\Declaration;

use Closure;
use PhpParser\Parser;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ExternalSupertypes;
use Qualimetrix\Infrastructure\Composer\Comparison\ComparedInstall;
use Qualimetrix\Infrastructure\Composer\ComposerAutoloadMap;
use Qualimetrix\Infrastructure\Composer\Declaration\Observation\DeclarationAttempts;
use Qualimetrix\Infrastructure\Composer\Declaration\Observation\DeclarationObservation;
use Qualimetrix\Infrastructure\Composer\Declaration\Observation\DeclarationOrigin;
use Qualimetrix\Infrastructure\Composer\Declaration\Observation\DeclarationRead;
use Qualimetrix\Infrastructure\Composer\Declaration\Observation\ObservedDeclarationReaderInterface;
use Qualimetrix\Infrastructure\Composer\Observation\InstallBudget;
use Qualimetrix\Infrastructure\Composer\Observation\InstallInputs;
use Throwable;
use WeakReference;

/**
 * Reads class-like facts from source files placed by the analysed Composer install.
 *
 * During movement, both readers share exact placement and declaration answers.
 * Ordinary lookups use the current map directly.
 *
 * `packagesOnly` leaves out every file that does not lie in an installed package.
 * The name cannot tell: PSR-4 looks for a class its package lacks under the
 * shorter prefix of the project.
 */
final class DeclaredSupertypeReader implements ObservedDeclarationReaderInterface
{
    private readonly DeclaredSupertypeParser $parser;
    private readonly DeclarationObservation $observation;

    /** @var array<string, ExternalSupertypes> what packages declare, kept for one install */
    private array $packages = [];
    private ?object $anchor = null;

    private function __clone() {}

    /** @param (Closure(): Parser)|null $additionalParserFactory */
    public function __construct(
        private readonly ComposerAutoloadMap $map,
        ?Parser $parser = null,
        private readonly ?ComparedInstall $comparison = null,
        private readonly ?Closure $additionalParserFactory = null,
        private readonly bool $packagesOnly = false,
    ) {
        $this->parser = new DeclaredSupertypeParser($parser);
        $this->observation = new DeclarationObservation(new DeclarationOrigin($this, $map, $comparison));
    }

    public function declarationAttempts(int $limit, ?InstallInputs $inputs = null): DeclarationAttempts
    {
        return new DeclarationAttempts(WeakReference::create($this->observation), $limit, $inputs === null ? null : WeakReference::create($inputs));
    }

    public function uses(ComposerAutoloadMap $map): bool
    {
        return $this->map === $map;
    }

    public function spelling(string $fqcn): ?string
    {
        return $this->lookup($fqcn, true)->declaredSpelling;
    }

    public function isConfigured(): bool
    {
        $this->observation->configurationQuestion();

        return $this->map->isConfigured();
    }

    public function supertypesOf(string $fqcn): ExternalSupertypes
    {
        return $this->lookup($fqcn, false);
    }

    private function lookup(string $fqcn, bool $isGraph): ExternalSupertypes
    {
        if ($this->packagesOnly) {
            return $this->inPackages($fqcn);
        }
        // Keep the journal off argument lists: retained exception traces can own their arguments.
        try {
            $this->observation->enter();
            if ($this->comparison?->active() === true) {
                return $this->comparison->lookup($this, $fqcn, $this->read(...));
            }

            return $this->read($this->map->fileFor($fqcn), $fqcn, $isGraph);
        } catch (Throwable $failure) {
            $this->observation->invalidate();

            throw $failure;
        } finally {
            $this->observation->leave();
        }
    }

    /** Thousands of small projects ask about the same few classes. */
    private function inPackages(string $fqcn): ExternalSupertypes
    {
        if ($this->anchor !== $this->map->anchor) {
            $this->anchor = $this->map->anchor;
            $this->packages = [];
        }

        return $this->packages[$fqcn] ??= $this->read($this->map->packageFileFor($fqcn), $fqcn);
    }

    private function read(?string $file, string $fqcn, bool $isGraph = false): ExternalSupertypes
    {
        $source = $file === null ? false : ($this->map->inputs()?->read($file) ?? @file_get_contents($file));
        $answer = match (true) {
            $file === null => ExternalSupertypes::notPlaced(),
            $source === false => ExternalSupertypes::unreadable('the mapped source file could not be read'),
            default => $this->parser->parse($source, $fqcn),
        };
        if ($this->observation->recording()) {
            $this->observation->record(new DeclarationRead($fqcn, $answer, $file, $source, $isGraph));
        }

        return $answer;
    }

    public function additional(string $fqcn, string $path, string $bytes, InstallBudget $budget): DeclarationRead
    {
        // The parser retains its last tokens, including on some failures.
        $parser = new DeclaredSupertypeParser($this->additionalParserFactory === null ? null : ($this->additionalParserFactory)());

        return new DeclarationRead($fqcn, $parser->parse($bytes, $fqcn, $budget), $path, $bytes);
    }
}
