# Installation
<!-- man: guide installation -->

## Requirements

- **PHP 8.4** or higher (tested on 8.4, 8.5 and 8.6; analysed code may use syntax up to PHP 8.6)
- **Composer** (any modern version)

For [snapshots](../usage/snapshots.md) only, enable **ext-sqlite3** with
SQLite 3.31.0 or later in the PHP CLI that runs QMX (Composer or PHAR).
Check `php --ri sqlite3` and use `php --ini` to locate the CLI configuration.
`pdo_sqlite` alone is insufficient. The Docker image includes `sqlite3`.

!!! tip
    Not sure which PHP version you have? Run `php -v` in your terminal.

---

## Composer (recommended)

Install Qualimetrix as a development dependency in your project:

```bash
composer require --dev qualimetrix/qualimetrix
```

After installation, the `qmx` binary is available at:

```bash
vendor/bin/qmx
```

---

## PHAR

A standalone archive that runs without adding Qualimetrix to your project's dependencies. Download
`qmx.phar` from the [latest release](https://github.com/qualimetrix/qualimetrix/releases/latest),
make it executable, and run it:

```bash
chmod +x qmx.phar
./qmx.phar check src/
```

!!! warning "Keep the `.phar` suffix"
    Parallel analysis copies the whole archive into your temporary directory on every run when the
    file it runs from is not named `*.phar`. Renaming it to `qmx` costs several megabytes of copying
    per run.

Notes for PHAR use:

- The PHAR bundles dependencies that need PHP 8.4.1 or newer.
- HTML reports use the analysed project's `composer.json` `name`, falling back
  to its directory name. Pass `--format-opt=project-name=your/project` to override the label.
- Releases published before this feature carry no `qmx.phar` asset; the first release that does is
  the one whose changelog entry announces it.

!!! note "Building it yourself"
    From a checkout of this repository, `composer phar` writes `build/qmx.phar`. It fetches its
    build tool from GitHub, so it needs the [GitHub CLI](https://cli.github.com/) on `PATH`.

---

## Docker

Run `docker build -t qmx .` in a Qualimetrix checkout. The build downloads
Box, verifies its checksum and packages `qmx.phar` in the image. No local PHP
installation is needed. To set the reported version, add
`--build-arg COMPOSER_ROOT_VERSION=1.2.3` before the final `.`. Without
the argument Composer reports `1.0.0+no-version-set` because the build excludes `.git`.

!!! warning "Install Git hooks on the host"
    Run `vendor/bin/qmx hook:install` on the machine where you commit. The hook
    needs Bash and a working Qualimetrix executable there. Installation in Docker
    can succeed but leave commits blocked: the saved path points inside the
    container, and the host may lack both `vendor/bin/qmx` and `bin/qmx`.

From the project you want to analyze, run:

```bash
docker run --rm -v $(pwd):/app qmx check src/
```

This mounts your current directory into the container and analyzes the `src/` folder. The image sets `XDG_CACHE_HOME=/cache`. Without a `/cache` volume, AST entries and snapshots disappear with the container. Mount a persistent volume per project and uid; a volume owned by another uid disables the implicit cache with a warning. Keep it outside `/app`. For runs with `--user $(id -u)`, use a separate volume owned by that uid.

You can pass any CLI options after `check`:

```bash
# JSON output
docker run --rm -v $(pwd):/app qmx check src/ --format=json

# With baseline
docker run --rm -v $(pwd):/app qmx check src/ --baseline=baseline.json
```

---

## Verifying Installation

=== "Composer"

    ```bash
    vendor/bin/qmx --version
    ```

=== "Global or bin-dir"

    ```bash
    bin/qmx --version
    ```

=== "PHAR"

    ```bash
    ./qmx.phar --version
    ```

=== "Docker"

    ```bash
    docker run --rm qmx --version
    ```

You should see output like:

```
Qualimetrix x.x.x
```

---

## What's Next?

Head to the [Quick Start](quick-start.md) guide to run your first analysis and set up integration with your workflow.
