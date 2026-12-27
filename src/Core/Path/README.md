# Core\Path

Value objects for file paths: `AbsolutePath` and `RelativePath`, plus the boundary
factory `PathFactory`. They replace untyped `string` file paths across the analysis
pipeline so PHPStan rejects mismatched mixes (absolute vs. relative vs. git-relative)
at compile time.

The private `PathSegments` trait resolves dot segments for both values.
Each value handles its own root, empty result and error messages.

See [Core decisions](../DECISIONS.md) for the bug class this closes and the design
decisions.

## Locality

Path is a direct public Core primitive because its subject is the value itself,
not a feature implementation. Its tests and documentation remain with
`Core\Path`; consumers must not wrap it in a role-only contract layer.
