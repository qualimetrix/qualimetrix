<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\CodeSmell;

use Qualimetrix\Analysis\Finding\Contract\Severity;

/**
 * Detects usage of error suppression operator (@).
 *
 * The @ operator hides errors which can make debugging difficult.
 * Handle errors explicitly instead.
 *
 * Supports `allowed_functions` option to whitelist specific functions
 * where @ usage is acceptable (e.g., fopen, unlink).
 */
final class ErrorSuppressionRule extends AbstractCodeSmellRule
{
    public const string NAME = 'code-smell.error-suppression';
    public const string DOCS_PAGE = 'rules/code-smell.md';
    public const int REMEDIATION_MINUTES = 10;
    public const string DESCRIPTION = 'Detects usage of error suppression operator (@)';
    protected const string SMELL_TYPE = 'error_suppression';
    protected const Severity SEVERITY = Severity::Warning;
    protected const string MESSAGE_TEMPLATE = 'Error suppression operator (@) detected - handle errors explicitly';
    protected const ?string MESSAGE_TEMPLATE_WITH_EXTRA = 'Error suppression (@) on %s - handle errors explicitly';
    protected const ?string RECOMMENDATION = 'Handle the error explicitly with try/catch or conditional checks.';

    /**
     * Names every function the `@` silences: `on fopen()`, or `on rmdir(), unlink()` for an operand
     * whose branches call different functions.
     *
     * @param array<string, mixed> $entry
     */
    protected function buildMessage(array $entry): string
    {
        $extra = $entry['extra'] ?? null;
        if (!\is_string($extra) || $extra === '') {
            return self::MESSAGE_TEMPLATE;
        }
        $calls = array_map(static fn(string $name): string => $name . '()', explode(ErrorSuppressionOptions::NAME_SEPARATOR, $extra));

        return \sprintf(self::MESSAGE_TEMPLATE_WITH_EXTRA, implode(', ', $calls));
    }

    /**
     * @return class-string<ErrorSuppressionOptions>
     */
    public static function getOptionsClass(): string
    {
        return ErrorSuppressionOptions::class;
    }
}
