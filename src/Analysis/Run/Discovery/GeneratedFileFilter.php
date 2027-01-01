<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Discovery;

use Qualimetrix\Analysis\Run\Contract\Discovery\GeneratedFileFilterInterface;
use Qualimetrix\Analysis\Run\Source\GeneratedHeader;
use Qualimetrix\Analysis\Run\Source\Header\HeaderClassifierInterface;
use SplFileInfo;

/**
 * Filters out files containing `@generated` annotation.
 *
 * Reads the first 2KB of each file and checks for `@generated` as a comment annotation.
 * This prevents false positives on YACC-generated parsers, Composer autoloaders,
 * protobuf output, and other generated code.
 *
 * The pattern requires `@generated` to appear in a comment line, with at most one token
 * (e.g. a filename) between the comment marker and the annotation. This avoids matching
 * prose that merely mentions `@generated` in documentation.
 */
final class GeneratedFileFilter implements GeneratedFileFilterInterface, HeaderClassifierInterface
{
    /**
     * Checks if a file is marked as generated.
     *
     * Reads the first 2KB and looks for `@generated` as a comment annotation.
     *
     * Readability is not enough to justify reading. `fopen()` succeeds on a
     * directory and `fread()` then raises a PHP notice, which the CLI writes to
     * **stdout** — in front of the JSON, SARIF or Checkstyle document the
     * caller is parsing. This is the only place a file's bytes are read before
     * the parser sees it, so the regular-file question is asked here too and
     * not left to whoever hands the list over.
     */
    public function isGenerated(SplFileInfo $file): ?bool
    {
        $path = $file->getPathname();

        if (!is_file($path) || !is_readable($path)) {
            return null;
        }

        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return null;
        }

        // @qmx-ignore-next-line code-smell.error-suppression -- A failed header read remains null and becomes UnreadableFile; interpreter notices must not precede the report document.
        $header = @fread($handle, GeneratedHeader::BYTES);
        fclose($handle);

        if ($header === false) {
            return null;
        }

        return $this->classifyHeader($header);
    }

    public function classifyHeader(string $header): bool
    {
        return GeneratedHeader::matches($header);
    }
}
