# Profiler decisions

**Keep the reciprocal Export dependency.** The profiler invokes the exporter
and exporters read its spans. A second span representation would need to
duplicate timing and nesting semantics.
