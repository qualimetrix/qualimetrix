<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Format\Measurement\Lookup;

use Closure;
use InvalidArgumentException;
use UnexpectedValueException;

final class SubjectDetails implements SubjectProjectionInterface
{
    private readonly Preview $declarations;
    /** @var array<string,int> */
    private array $population = [];
    /** @var array{subject:string,kind:string,file:?string,line:?int} */
    private array $selected;
    private ?int $selectedId = null;
    /** @var array<int,array{int|float,int}> */
    private array $values = [];
    /** @var list<string> */
    private array $hints = [];

    /**
     * @param Closure(int):void $checkpoint
     * @param Closure(self,int,?int):void $load
     */
    public function __construct(
        private readonly string $subject,
        private readonly int $limit,
        private readonly Closure $checkpoint,
        private readonly Closure $load,
    ) {
        $this->declarations = new Preview($limit, $checkpoint);
    }

    public function subject(int $id, ?int $logical, array $site): void
    {
        $kind = $site['kind'];
        $this->population[$kind] = ($this->population[$kind] ?? 0) + 1;
        if ($logical !== null && $logical === $this->selectedId) {
            $this->declarations->add($site);
        }
        if ($site['subject'] !== $this->subject) {
            if ($logical !== null && $this->selectedId === null) {
                $this->hint($site['subject'], $site['line']);
            }

            return;
        }
        if ($this->selectedId !== null) {
            throw new UnexpectedValueException('Duplicate metric subject.');
        }
        $this->selectedId = $id;
        $this->selected = $site;

        ($this->load)($this, $id, $logical);
    }

    private function hint(string $canonical, ?int $line): void
    {
        if (\count($this->hints) >= min(3, $this->limit) || \strlen($canonical) > 160 || \strlen($this->subject) > 160
            || preg_match('~\A[a-zA-Z0-9_:.@%/#\\\\-]+\z~', $canonical) !== 1) {
            return;
        }
        $name = explode('@', substr($canonical, \strlen('declaration:class:')), 2)[0];
        $short = strrchr($name, '\\');
        $input = ltrim($this->subject, '\\');
        if (strcasecmp($input, $name) === 0 || ($short !== false && strcasecmp($input, substr($short, 1)) === 0)) {
            $this->hints[] = "'" . $canonical . "' (line " . $line . ')';
        }
    }

    /**
     * @param Closure(int,int|float,int):void $validate
     * @param array{int,int,int|float,int} $row
     */
    public function number(Closure $validate, int $expected, int $last, array $row): int
    {
        [$subject, $definition, $value, $quality] = $row;
        if ($subject !== $expected || $definition <= $last || isset($this->values[$definition])) {
            throw new UnexpectedValueException('Invalid subject measurement.');
        }
        $validate($definition, $value, $quality);
        ($this->checkpoint)(1024 + 160 * \count($this->values));
        $this->values[$definition] = [$value, $quality];

        return $definition;
    }

    /** @return array<string,mixed> */
    public function result(RecordedMeasurements $records, ?int $population = null): array
    {
        if ($this->selectedId === null) {
            $hint = $this->hints === [] ? '' : ' Candidates: ' . implode(', ', $this->hints) . '.';
            throw new InvalidArgumentException('Unknown metric subject. Use an exact canonical subject.' . $hint);
        }
        $kind = $this->selected['kind'];

        return $this->selected + [
            'level' => $kind === 'logical' ? 'class' : $kind,
            'declarations' => $this->declarations->result(),
            'metrics' => $records->metrics($this->subject, $kind, $population ?? $this->population[$kind], $this->values),
        ];
    }
}
