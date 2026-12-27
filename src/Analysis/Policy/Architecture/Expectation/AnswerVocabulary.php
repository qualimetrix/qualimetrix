<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Expectation;

use Qualimetrix\Analysis\Policy\Architecture\Contract\ArchitectureChannels;

/** The answers an entry may expect, by what it asks about. */
enum AnswerVocabulary
{
    case Pair;
    case Route;
    case OneClass;

    public const string ALLOWED = 'allowed';
    public const string UNASSIGNED = 'unassigned';

    /** Names of layers and of template instances; a rule name has a dot and is none of them. */
    private const string LAYER_NAME = '/\A[A-Za-z][A-Za-z0-9_-]*\z/';

    public static function forClasses(int $count): self
    {
        return match ($count) {
            1 => self::OneClass,
            2 => self::Pair,
            default => self::Route,
        };
    }

    /** @return non-empty-list<string> the words with a fixed meaning; a class entry also accepts a layer name */
    public function words(): array
    {
        return match ($this) {
            self::Pair => [self::ALLOWED, self::UNASSIGNED, ...$this->rules()],
            self::Route => [self::ALLOWED, ...$this->rules()],
            self::OneClass => [self::UNASSIGNED, ...$this->rules()],
        };
    }

    /** @return non-empty-list<string> the rules whose objection answers the question itself */
    public function rules(): array
    {
        return match ($this) {
            self::Pair => [ArchitectureChannels::PRODUCER_RULE_NAME, ArchitectureChannels::INTERNAL_ACCESS, ArchitectureChannels::CONTRACT_LEAK],
            self::Route => [ArchitectureChannels::GROUP_CYCLE, ArchitectureChannels::FORBIDDEN_REACH],
            self::OneClass => [ArchitectureChannels::UNASSIGNED_CLASS_DIAGNOSTIC_NAME],
        };
    }

    public function describe(): string
    {
        return match ($this) {
            self::Pair => 'an edge between two classes',
            self::Route => 'a route through three or more classes',
            self::OneClass => 'a class',
        };
    }

    /** Null when the answer can be expected here. */
    public function problemWith(string $answer): ?string
    {
        if (\in_array($answer, $this->words(), true)) {
            return null;
        }
        if ($this === self::OneClass && $answer !== 'refused' && $answer !== self::ALLOWED && preg_match(self::LAYER_NAME, $answer) === 1) {
            return null;
        }
        $accepted = implode(', ', $this->words()) . ($this === self::OneClass ? ' or a layer name' : '');
        if ($answer === 'refused') {
            return \sprintf('"refused" does not say which rule objects. Expect one of: %s.', $accepted);
        }

        return \sprintf('"%s" is not an answer about %s. Expect one of: %s.', $answer, $this->describe(), $accepted);
    }
}
