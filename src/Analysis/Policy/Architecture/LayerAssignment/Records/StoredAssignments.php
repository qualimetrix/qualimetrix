<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\Records;

use Closure;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\AssignmentRead;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Admission\AssignmentLimit;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\ClassContext;
use Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\AssignmentProjection;
use Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\AssignmentView;
use Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\EntryAssignments;
use Throwable;
use UnexpectedValueException;

final readonly class StoredAssignments implements AssignmentRead
{
    use AssignmentProjection;

    /**
     * @param array<string,ClassContext|null> $contexts
     * @param array<string,true> $edgeEnds
     * @param array<string,AssignmentView> $views
     * @param Closure():AssignmentInput $cursor
     * @param Closure(int):void $checkpoint
     */
    public function __construct(
        private array $contexts,
        private array $edgeEnds,
        private array $views,
        private EntryAssignments $entries,
        private Closure $cursor,
        private int $prefix,
        private Closure $checkpoint,
    ) {}

    public function definitions(string $viewName): array
    {
        $view = $this->view($viewName);
        // Criteria share their lists. Each expanded layer rebuilds a packed exposure list,
        // with up to twice its final width plus the old buffer during growth.
        $upcoming = 2048 * \count($view->layers);
        foreach ($view->layers as $layer) {
            $upcoming += 48 * \count($layer->exposes() ?? []);
        }
        ($this->checkpoint)($upcoming);

        return $view->definitions();
    }

    public static function outcomes(AssignmentInput $input, string $name, int $width): string
    {
        $input->expect(['entryClass', $name]);
        $result = '';
        for ($offset = 0; $offset < $width; $offset += EntryAssignments::CHUNK_BYTES) {
            [, $index, $value] = $input->read('entryOutcomes', 2);
            AssignmentInput::same($index, $offset);
            $chunk = $input->text($value);
            $length = min(EntryAssignments::CHUNK_BYTES, $width - $offset);
            AssignmentInput::same(\strlen($chunk), $length);
            AssignmentInput::same(strspn($chunk, '10?'), $length);
            $input->work->checkMemory($offset + $length);
            $result .= $chunk;
        }

        return $result;
    }

    public function assignments(): iterable
    {
        $input = ($this->cursor)();
        try {
            $input->skip($this->prefix);
            yield from $this->rows($input);
        } catch (Throwable $failure) {
            $input->abort($failure instanceof AssignmentLimit ? new UnexpectedValueException('Assignment limits exceeded.') : $failure);
        }
    }

    /** @return iterable<array{viewName:string,observedName:string,edgeEndOnly:bool,...<string,mixed>}> */
    public function rows(AssignmentInput $input): iterable
    {
        $decoders = [];
        foreach ($this->views as $name => $view) {
            $input->work->growing(\count($decoders));
            $decoders[$name] = new AnswerRecords($input, $view);
        }
        foreach ($this->contexts as $observedName => $context) {
            if ($context === null) {
                continue;
            }
            $facts = new ContextRecords($context);
            $edgeEndOnly = isset($this->edgeEnds[$observedName]);
            foreach ($decoders as $viewName => $decoder) {
                $input->expect(['assignment', $observedName, $viewName, $edgeEndOnly]);
                yield compact('observedName', 'viewName', 'edgeEndOnly') + $decoder->read($facts);
            }
        }
        $input->finish();
        $input->work->checkMemory();
    }
}
