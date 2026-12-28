<?php

declare(strict_types=1);

use Composer\Autoload\ClassLoader;
use PhpParser\Node\Stmt\TraitUse;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;

if (!isset($argv[1], $argv[2])) {
    fwrite(STDERR, "Expected the hook's root pattern and staged PHP files.\n");
    exit(1);
}

/** @var ClassLoader $loader */
$loader = require 'vendor/autoload.php';
$roots = $argv[1];
$files = array_slice($argv, 2);
$root = getcwd() . '/';
$seen = [];
foreach ($files as $file) {
    $seen[realpath($file)] = true;
}

// PHPStan only visits a trait body when its file is an explicit analysis input.
$parser = (new ParserFactory())->createForNewestSupportedVersion();
$resolver = new NodeTraverser(new NameResolver());
$finder = new NodeFinder();
for ($i = 0; $i < count($files); ++$i) {
    $source = file_get_contents($files[$i]);
    if ($source === false) {
        exit(1);
    }

    $nodes = $resolver->traverse($parser->parse($source) ?? []);
    foreach ($finder->findInstanceOf($nodes, TraitUse::class) as $use) {
        foreach ($use->traits as $name) {
            $path = $loader->findFile($name->toString());
            $absolute = $path === false ? false : realpath($path);
            if ($absolute === false || isset($seen[$absolute]) || !str_starts_with($absolute, $root)) {
                continue;
            }

            $relative = substr($absolute, strlen($root));
            // Fixture exclusions apply only to dependencies, never to the staged list.
            if (preg_match("~$roots~", $relative) !== 1 || str_contains($relative, '/Fixtures/') || !str_ends_with($relative, '.php')) {
                continue;
            }

            $seen[$absolute] = true;
            $files[] = $relative;
        }
    }
}

echo implode("\n", $files), "\n";
