<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\CodeSmell\UnusedPrivate;

use PhpParser\Node;
use PhpParser\Node\Expr\BinaryOp\Concat;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Scalar\String_;
use Qualimetrix\Core\Ast\CallTargetName;
use Qualimetrix\Core\Ast\OwnCallable;

/** The member of this class that a literal `Class::member` text names, as written or built from the own class name. */
final class OwnMemberText
{
    /**
     * @param array<string, true> $sameClassReceiverVariables
     *
     * @return ?string The member name as written
     */
    public static function member(Node $text, UnusedPrivateClassData $data, array $sameClassReceiverVariables = []): ?string
    {
        $member = $text instanceof String_ || $text instanceof Concat
            ? OwnCallable::method($text, $data->qualifiedName(), $sameClassReceiverVariables)
            : null;

        return $member === OwnCallable::UNNAMED ? null : $member;
    }

    /**
     * The constant a call `constant('self::C')` names.
     *
     * @param array<string, true> $sameClassReceiverVariables
     */
    public static function constantNamedByText(Node $call, UnusedPrivateClassData $data, array $sameClassReceiverVariables): ?string
    {
        if (!$call instanceof FuncCall || CallTargetName::globalFunction($call) !== 'constant') {
            return null;
        }

        $arguments = $call->getArgs();

        return \count($arguments) === 1 && !$arguments[0]->unpack && ($arguments[0]->name === null || $arguments[0]->name->toLowerString() === 'name')
            ? self::member($arguments[0]->value, $data, $sameClassReceiverVariables)
            : null;
    }
}
