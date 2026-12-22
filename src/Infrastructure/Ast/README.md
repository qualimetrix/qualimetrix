# Infrastructure Ast

AST parsing and cache-backed parser adapters live here. Core owns the PHP
file parser contract. DependencyModel owns the documented type syntax port.

`PhpFileParser` creates a newest-supported PHP parser for each `parseContent()`
call. PHP-Parser keeps its last token stream, so the adapter releases the
default parser on both success and failure. An explicitly injected parser
is reused across calls and its tokens remain available to the caller.

`DocumentedTypeSyntaxFactory::create()` supplies `WorkerComposition` and
`DependencyModelConfigurator` with a fresh `Docblock/PhpDocSyntax` instance.
The first parsed block initializes the lexer and parser. Both survive file
changes. `PhpDocSyntax` claims each positioned doc comment once by byte
offset and clears those offsets on file reset. `LexicalNames` resets its PHP
import context for each file and observes namespace and import statements
in traversal order, including on AST cache hits. `TagBindings` recovers
binders independently of reference validity. `TypeReferences` walks the
type tree in order using `TypeChildren`, `SignatureTypes` and
`GenericArguments`. Only raw names, tag lines and binding facts leave
the adapter. The worker payload and the AST cache contain no PHPStan nodes.

`BoundedTokenIterator` allows up to 384 opening delimiters, question
marks and nested tags combined per top-level tag. It counts each token
once, skipping quoted tokens and prose. PHPStan opens savepoints for
speculative tags and nested annotations, so only tags outside a savepoint
reset the count. Lookahead can charge later tags to the current tag,
for example when searching for a matching HTML end tag. The iterator
charges each rollback one unit plus the number
of tokens rewound. `DocblockLimitReached` stops speculative parsing
after 128 units plus 32 per input token. The allowance scales with block
length so ordinary nested types remain eligible. Only this block loses
its references; possible lost binders also make unqualified names in
its scope ambiguous. For a class comment this includes unqualified names
in member comments. No diagnostic is emitted for either limit. The adapter
does not search sibling declarations to disambiguate pseudo-types.

`FileParserFactory::create()` builds a `CachedFileParser`. Whether it
caches is asked through the run cache opener per coordinator parse (a worker
uses its supplied configuration), because the
container builds this service before a run is configured — a decision taken in
the factory is a decision taken against the defaults. See
[Cache README](../Cache/README.md).

`FileParserFactory::previousSource()` builds a fresh uncached parser with a
`NullLogger` for each historical batch. Run reports `previous-traversal-failed`
with a sample path so a historical syntax error cannot implicate the live file.

`WorkerParserFactory` provides the cache-aware
assembly for a parallel worker, which has no container and must build one
itself. It lives here rather than beside the worker so that the cache
vocabulary stays out of a namespace whose subject is parallelism. It also
uses a `NullLogger`: a worker's own STDERR
is not a channel the user reads, and both diagnostics it would silence are
already carried — a refused source as an `unreadable-file` coverage entry, and
the parser-version verdict by the parent's single warning.

Both parsers consume caller-supplied `parseContent()` bytes, retaining original
absolute file identity for diagnostics. They do not open source or infer cwd.
Run's private `SourceReader` refuses unreadable/non-regular source before parsing
with `unreadable-file` coverage, rather than an empty successful AST. Syntax
errors remain `parse` failures.
