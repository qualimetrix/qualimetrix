<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\Records;

/** Shared grammar of required-root and direction declarations. */
final class PolicyValues
{
    public static function reason(AssignmentInput $input, mixed $value): string
    {
        $reason = $input->text($value);
        AssignmentInput::same(str_contains($reason, "\0"), false);
        AssignmentInput::same(preg_match('/\S/u', $reason), 1);

        return $reason;
    }

    /** @return non-empty-list<string> A canonical set of layer names or directory references. */
    public static function orderedValues(AssignmentInput $input, mixed $count): array
    {
        $width = $input->positive($count);
        $values = [];
        $previous = '';
        do {
            $value = $input->text($input->read('value', 1)[1]);
            AssignmentInput::same(strcmp($previous, $value) < 0, true);
            $input->work->appending(\count($values));
            $values[] = $previous = $value;
        } while (--$width > 0);

        return $values;
    }
}
