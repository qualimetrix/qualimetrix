<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\CodeSmell\UnusedPrivate;

use PhpParser\Node;
use PhpParser\Node\Expr\BinaryOp\Concat;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Scalar\String_;
use Qualimetrix\Core\Ast\CallTargetName;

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
        if ($text instanceof String_) {
            return self::split($text->value, $data);
        }

        if ($text instanceof Concat
            && $text->right instanceof String_
            && str_starts_with($text->right->value, '::')
            && preg_match('/^\w+$/', substr($text->right->value, 2)) === 1
            && OwnClassReference::nameValue($text->left, $data, $sameClassReceiverVariables)
        ) {
            return substr($text->right->value, 2);
        }

        return null;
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

        return \count($arguments) === 1 && !$arguments[0]->unpack && $arguments[0]->name === null
            ? self::member($arguments[0]->value, $data, $sameClassReceiverVariables)
            : null;
    }

    private static function split(string $text, UnusedPrivateClassData $data): ?string
    {
        $separator = strrpos($text, '::');
        if ($separator === false || $separator === 0 || $separator === \strlen($text) - 2) {
            return null;
        }

        return OwnClassReference::literal(substr($text, 0, $separator), $data) ? substr($text, $separator + 2) : null;
    }
}
