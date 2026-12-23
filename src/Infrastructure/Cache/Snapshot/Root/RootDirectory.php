<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\Root;

use Closure;
use Qualimetrix\Core\FileTarget\FileIdentity;
use Qualimetrix\Core\FileTarget\NativeCall;
use Qualimetrix\Core\Path\AbsolutePath;

final readonly class RootDirectory
{
    public ?FileIdentity $identity;
    public AbsolutePath $path;

    private function __construct(private DirectoryAuthority $authority)
    {
        $this->path = AbsolutePath::fromString($authority->parent->value() . '/' . DirectoryInventory::NAME);
        $this->identity = $authority->child($this->path->value());
        $this->verify();
    }

    public static function inspect(AbsolutePath $parent, AbsolutePath $working): self
    {
        return new self(new DirectoryAuthority($parent, $working));
    }

    public function verify(): void
    {
        $this->checkIdentity();
        DirectoryInventory::parent($this->authority->parent->value(), $this->identity, $this->checkIdentity(...));
    }

    public function requireIdentity(): FileIdentity
    {
        return $this->identity ?? throw new RootFailure(RootRefusal::Absent);
    }

    public function checkIdentity(): void
    {
        $this->authority->verify();
        $path = $this->path->value();
        $current = $this->authority->child($path);
        if ($this->identity === null && $current !== null) {
            throw new RootFailure(RootRefusal::Busy);
        }
        if ($this->identity !== null && ($current === null || !$this->identity->sameAs($current))) {
            throw new RootFailure(RootRefusal::Unsafe);
        }
    }

    /**
     * @param Closure(): void $beforeMkdir
     * @param (Closure(): void)|null $onElection
     */
    public function create(Closure $beforeMkdir, ?Closure $onElection = null): self
    {
        if ($this->identity !== null) {
            throw new RootFailure(RootRefusal::Busy);
        }
        $this->verify();
        if ((umask() & 0700) !== 0) {
            throw new RootFailure(RootRefusal::Unsafe);
        }
        $path = $this->path->value();
        $beforeMkdir();
        [$created, $warning] = NativeCall::attempt(static fn() => mkdir($path, 0700));
        if (!$created) {
            clearstatcache(true);
            throw new RootFailure(file_exists($path) || is_link($path) ? RootRefusal::Busy : RootRefusal::Unavailable);
        }
        if ($onElection !== null) {
            $onElection();
        }
        if ($warning !== null) {
            throw new RootFailure(RootRefusal::Unavailable);
        }
        $winner = new self($this->authority);
        if ($winner->identity === null) {
            throw new RootFailure(RootRefusal::Unsafe);
        }

        return $winner;
    }

    /** @return list<string> */
    public function entries(): array
    {
        if ($this->identity === null) {
            throw new RootFailure(RootRefusal::Absent);
        }
        $this->verify();

        return DirectoryInventory::controls($this->path->value(), $this->checkIdentity(...));
    }
}
