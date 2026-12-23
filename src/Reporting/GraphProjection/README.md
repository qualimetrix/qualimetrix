# Graph Projection

`GraphProjection` renders the DependencyModel graph for delivery adapters.

The public `Contract\DependencyGraphProjectionInterface` takes a
`Contract\GraphProjectionRequest` with `Contract\GraphDirection` (DOT `rankdir`)
and `Contract\GraphExportFormat` (`dot`/`json`). The dispatcher, both exporters
and their options remain internal.

`snapshot:export --format=dot` uses `GraphExportInput` to build the request
and bind namespace filters against `SnapshotSelection::graph()`. Console
prefixes a `//` status line to the unchanged DOT projection. The projection
knows nothing about snapshot IDs, age, refresh or preview limits.

The JSON API below is the aggregate graph projection. The CLI's JSON export
uses [Snapshot](../../Analysis/Snapshot/README.md#questions-and-export) for
public evidence, including every dependency occurrence and its source sites.

## Structure

```text
GraphProjection/
├── Contract/
│   ├── DependencyGraphProjectionInterface.php
│   ├── GraphDirection.php
│   ├── GraphExportFormat.php
│   └── GraphProjectionRequest.php
├── DependencyGraphProjector.php
├── DotExporter.php
├── DotExporterOptions.php
├── JsonGraphExporter.php
├── NamespaceFilter.php
└── NamespaceSelection.php
```

`NamespaceFilter` is the module's only namespace comparison. Both exporters
used to carry a private copy of it. `NamespaceSelection` captures the original
graph's namespace inventory and owns exact binding and case-only suggestions
before any projection removes nodes. `unboundIncludeNamespaces()` and
`unboundExcludeNamespaces()` report values on `--namespace` or
`--exclude-namespace` that match no class of the original graph. Both doors
refuse an unbound value (exit 3), before filtering. A case-only near match
suggests the exact graph spelling without accepting the wrong case.

Graph projection JSON edges aggregate `types`, occurrence `count`, and an always-object `shape`
map from dependency positions to sorted syntax forms. For example,
`{"property_type":["nullable"],"type_hint":["union"]}` preserves the association
between each position and its shapes; no facts gives `{}`. Relation selection
uses positions, not the shape names. A reference inside an attribute's arguments
publishes the kind `attribute_argument`, and its type edges carry no `shape`.

`JsonGraphExporter` separates node, class-set and edge projection internally,
while retaining the same deterministic JSON shape and ordering. These helpers
are format mechanics; graph identity and dependency semantics remain owned by
DependencyModel.

## Definition of Done

- Only the four `Contract` types are imported by delivery adapters.
- Exactly one namespace comparison exists in this module: exporters and the
  binding report never disagree about what a `--namespace` value matches.
- Preserve the DOT body, including isolated nodes and repeated arcs, and
  the independent aggregate JSON API. Status belongs to Console.
- `GraphDirection` and `GraphExportFormat` own the typed projection vocabulary.
  Console separately selects text preview, public snapshot JSON or DOT.

## Locality

GraphProjection owns delivery-facing graph rendering. Console imports its
four declared contracts; exporters and options remain internal, while graph
semantics stay with DependencyModel.

A symbol name can carry a byte the parser accepts inside an identifier but
that is not valid UTF-8. `JsonGraphExporter` and `DotExporter` both repair it
via `Reporting\Formatter\PublishedUtf8` — the same repair-and-mark treatment
`check`'s own formatters give published strings — rather than let the export
fail (JSON) or silently write the invalid byte into the document (DOT). This
is the one production import this module takes from outside its own tree.
