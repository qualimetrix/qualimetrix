"""Generate a deterministic collection workload outside the checkout."""

import argparse
from pathlib import Path


def generate(root: Path, files: int, methods: int, retry: bool) -> None:
    if files < 3 or methods < 0:
        raise ValueError("Expected at least three files and a nonnegative method count")
    root.mkdir()
    src = root / "src"
    src.mkdir()
    (root / "qmx.yaml").write_text(r"""architecture:
  layers:
    - name: client
      patterns: ['Client\**']
    - name: library
      patterns: ['Library\**']
  allow:
    client: []
    library: []
""")
    (src / "Library.php").write_text(
        "<?php namespace Library;\n"
        "trait Shared { public function value(): int { return 1; } }\n"
        "final class Target { use Shared; }\n"
    )
    (src / "Control.php").write_text(
        "<?php namespace Client;\n"
        + ("enum Broken { use \\Library\\Shared { missing as alias; } }\n" if retry
           else "final class Valid { use \\Library\\Shared; }\n")
    )
    for i in range(files - 2):
        name = f"Item{i:05}"
        count = methods if i == 0 else 6
        body = "".join(
            f"    public function read{j}(int $n): int {{ "
            f"return $n > {j} ? $this->target->value() : $n; }}\n"
            for j in range(count)
        )
        (src / f"{name}.php").write_text(
            f"<?php namespace Client;\nfinal class {name} {{\n"
            "    public function __construct(private \\Library\\Target $target) {}\n"
            + body + "}\n"
        )


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("root", type=Path)
    parser.add_argument("--files", type=int, default=100)
    parser.add_argument("--methods", type=int, default=6)
    parser.add_argument("--retry", action="store_true")
    args = parser.parse_args()
    generate(args.root, args.files, args.methods, args.retry)
