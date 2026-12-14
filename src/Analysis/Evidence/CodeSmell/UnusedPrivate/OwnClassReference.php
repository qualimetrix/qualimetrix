<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\CodeSmell\UnusedPrivate;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\Clone_;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\MagicConst;
use PhpParser\Node\Scalar\String_;
use Qualimetrix\Core\Ast\CallTargetName;
use Qualimetrix\Core\Ast\ResolvedName;

/** Recognizes references to the class whose private members are being inspected. */
final class OwnClassReference
{
    /**
     * A class position: a name, or an expression whose value is an object of the class
     * (`$this::C`, `$other::h()`).
     *
     * @param array<string, true> $sameClassReceiverVariables
     */
    public static function node(Node $class, UnusedPrivateClassData $data, array $sameClassReceiverVariables = []): bool
    {
        if ($class instanceof Expr) {
            return self::receiver($class, $data, $sameClassReceiverVariables);
        }

        if (!$class instanceof Name) {
            return false;
        }

        if (self::isSelfOrStatic($class)) {
            return true;
        }

        $resolved = ResolvedName::className($class);

        return $resolved !== null && self::literal($resolved, $data);
    }

    /**
     * An expression whose value is an object of this class: `$this`, `new self`, `clone` of such
     * an object, or a variable proven to hold one.
     *
     * @param array<string, true> $sameClassReceiverVariables
     */
    public static function receiver(Expr $receiver, UnusedPrivateClassData $data, array $sameClassReceiverVariables): bool
    {
        if ($receiver instanceof New_) {
            return self::node($receiver->class, $data);
        }

        if ($receiver instanceof Clone_) {
            return self::receiver($receiver->expr, $data, $sameClassReceiverVariables);
        }

        return $receiver instanceof Variable
            && ($receiver->name === 'this' || (\is_string($receiver->name) && isset($sameClassReceiverVariables[$receiver->name])));
    }

    /**
     * An expression whose value is the name of this class: `self::class`, `__CLASS__`,
     * `get_class($this)`, `get_called_class()` or a string naming it.
     *
     * @param array<string, true> $sameClassReceiverVariables
     */
    public static function nameValue(Expr $value, UnusedPrivateClassData $data, array $sameClassReceiverVariables): bool
    {
        return match (true) {
            $value instanceof ClassConstFetch => $value->name instanceof Identifier
                && $value->name->toLowerString() === 'class'
                && self::node($value->class, $data, $sameClassReceiverVariables),
            $value instanceof MagicConst => $value->getName() === '__CLASS__',
            $value instanceof String_ => self::literal($value->value, $data),
            $value instanceof FuncCall => self::classOfCall($value, $data, $sameClassReceiverVariables),
            default => false,
        };
    }

    /** A member name written as an identifier or as a string literal (`$this->{'p'}`). */
    public static function memberName(Node $name): ?string
    {
        return match (true) {
            $name instanceof Identifier => $name->toString(),
            $name instanceof String_ => $name->value,
            default => null,
        };
    }

    public static function literal(string $class, UnusedPrivateClassData $data): bool
    {
        if (\in_array(strtolower($class), ['self', 'static'], true)) {
            return true;
        }

        $own = ($data->namespace === null || $data->namespace === '')
            ? $data->className
            : $data->namespace . '\\' . $data->className;

        return ResolvedName::sameClass(ltrim($class, '\\'), $own);
    }

    /** @param array<string, true> $sameClassReceiverVariables */
    private static function classOfCall(FuncCall $call, UnusedPrivateClassData $data, array $sameClassReceiverVariables): bool
    {
        $arguments = $call->getArgs();
        if (\count($arguments) !== \count($call->args)) {
            return false;
        }

        return match (CallTargetName::globalFunction($call)) {
            'get_called_class' => $arguments === [],
            'get_class' => $arguments === [] || (\count($arguments) === 1 && self::isPlainArgument($arguments[0])
                && self::receiver($arguments[0]->value, $data, $sameClassReceiverVariables)),
            default => false,
        };
    }

    private static function isPlainArgument(Arg $argument): bool
    {
        return !$argument->unpack && $argument->name === null;
    }

    private static function isSelfOrStatic(Name $name): bool
    {
        $lower = $name->toLowerString();

        return $lower === 'self' || $lower === 'static';
    }
}
