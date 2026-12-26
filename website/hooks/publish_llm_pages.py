"""MkDocs hook: publishes a compact markdown copy of every English page.

`llms.txt` (hand-written, in manual/) is the index an agent reads first. Each
page it links to is served beside the HTML under its source path, so an agent
loads the one page it needs instead of the whole documentation.

The copies are rendered by `scripts/publish-manual-pages.php`, with the code the
product itself uses. The hook passes the navigation, which belongs to the site.
A problem in the texts is a warning here and fails the build under `--strict`.
"""

from __future__ import annotations

import json
import logging
import subprocess
from pathlib import Path
from typing import Any

from mkdocs.exceptions import PluginError

log = logging.getLogger("mkdocs.hooks.publish_llm_pages")

SCRIPT = Path(__file__).resolve().parents[2] / "scripts" / "publish-manual-pages.php"
PROBLEMS_FOUND = 3


def on_post_build(config: dict[str, Any], **kwargs: Any) -> None:
    i18n = config["plugins"].get("i18n")
    if i18n is not None and not i18n.is_default_language_build:
        # The plugin builds the site again for every other language.
        return

    try:
        result = subprocess.run(
            ["php", str(SCRIPT), config["site_dir"]],
            input=json.dumps(_collect_pages(config.get("nav") or [])),
            capture_output=True,
            text=True,
        )
    except OSError as error:
        raise PluginError(f"Page copies need PHP: {error}") from error

    if result.returncode not in (0, PROBLEMS_FOUND):
        raise PluginError(f"{SCRIPT.name} failed: {result.stderr or result.stdout}")
    for problem in (result.stdout + result.stderr).splitlines():
        log.warning(problem)


def _collect_pages(nav: list[Any]) -> list[str]:
    pages: list[str] = []
    for item in nav:
        for value in item.values() if isinstance(item, dict) else [item]:
            if isinstance(value, list):
                pages.extend(_collect_pages(value))
            elif not value.startswith(("http://", "https://")):
                pages.append(value)
    return pages
