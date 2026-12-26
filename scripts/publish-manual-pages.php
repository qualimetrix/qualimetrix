#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Writes a compact markdown copy of every English page of the manual into a
 * built website. The MkDocs hook `website/hooks/publish_llm_pages.py` runs it.
 *
 * Usage: php scripts/publish-manual-pages.php SITE_DIR < navigation.json
 *
 * The input is a JSON list of the source paths of the pages in the navigation.
 *
 * Exit codes:
 *   0 - written
 *   2 - cannot run
 *   3 - written, with problems in the texts: one per line on stderr. Not 1,
 *       which PHP itself returns when it cannot open this file
 */

use Qualimetrix\Manual\ManualLibrary;
use Qualimetrix\ManualPublication\PageCopies;
use Qualimetrix\ManualPublication\SiteAnchors;

$root = dirname(__DIR__);

try {
    if (!is_file($root . '/vendor/autoload.php')) {
        throw new RuntimeException('vendor/ is missing: run `composer install` first, the page copies are rendered in PHP.');
    }
    require_once $root . '/vendor/autoload.php';

    $arguments = array_slice($_SERVER['argv'], 1);
    $site = $arguments[0] ?? '';
    if (count($arguments) !== 1 || !is_dir($site)) {
        throw new RuntimeException('expected one argument, the directory of a built site.');
    }
    $navigation = json_decode((string) stream_get_contents(STDIN), true, 8, JSON_THROW_ON_ERROR);
    if (!is_array($navigation) || !array_is_list($navigation) || array_filter($navigation, is_string(...)) !== $navigation || $navigation === []) {
        throw new RuntimeException('expected a non-empty JSON list of page paths on stdin.');
    }

    $copies = PageCopies::of(new ManualLibrary($root . '/manual'), $navigation);
    $problems = [...$copies->problems, ...new SiteAnchors($site)->problems($copies->anchors)];
    foreach ($copies->texts as $page => $text) {
        $directory = dirname($site . '/' . $page);
        if (!is_dir($directory) && !mkdir($directory, 0o777, true)) {
            throw new RuntimeException('cannot create ' . $directory);
        }
        if (file_put_contents($site . '/' . $page, $text) !== strlen($text)) {
            throw new RuntimeException('cannot write ' . $site . '/' . $page);
        }
    }
} catch (Throwable $failure) {
    fwrite(STDERR, $failure->getMessage() . "\n");

    exit(2);
}

foreach ($problems as $problem) {
    fwrite(STDERR, $problem . "\n");
}

exit($problems === [] ? 0 : 3);
