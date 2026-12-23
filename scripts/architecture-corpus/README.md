# Architecture corpus capture

This manual protocol uses a shell script because the measurements depend on
macOS resource accounting and a private inventory unavailable in CI. A check
must analyze at least one file with complete coverage. Zero edges or findings
are valid results.

On macOS, install the locked Composer dependencies and `jq`. Configure each
target's source directory in the ignored `benchmarks/local-projects.json`
using its `.example`. Run from a clean product checkout:

```sh
QMX_CORPUS_REVISION=<commit> bash scripts/architecture-corpus/run.sh <id> <config>
```

Replace the placeholders before running. The revision defaults to the target's
local `HEAD`. Supply a trusted, standalone analysis config without imports,
output paths or a baseline. The runner archives the committed tree and runs
from the repository root, or from the Composer project directly above a nested
`src/`. Untracked dependencies and local edits are absent.

Each invocation creates a private directory under `benchmark-results/architecture/`.
`snapshot:export.json` contains the complete graph evidence, including
individual occurrences and their sites. The snapshot itself stays in the
temporary cache and is discarded with the archived checkout.
It contains raw JSON, finding counts by channel and `/usr/bin/time -lp` wall
seconds and peak resident bytes per command. Both commands use one process,
no AST cache and an unlimited PHP memory limit. Compare captures only with
matching target revisions, config, runtime and dependencies. A capture is
complete only when the runner exits successfully. Treat even failed captures
as private: reports can contain paths and source identifiers.
