"""MkDocs hook: the language switcher of the "not found" page leads to the front pages.

The i18n plugin gives a page without a source the links of the page before it,
so the switcher there opened an unrelated article. The build of every language
writes the page again, so this runs after each.
"""

from __future__ import annotations

import re
from pathlib import Path
from typing import Any

from mkdocs.exceptions import PluginError

LINK = re.compile(r'(<(?:a|link)\b[^>]*\bhref=")[^"]*("[^>]*\bhreflang="(\w+)")')


def on_post_build(config: dict[str, Any], **kwargs: Any) -> None:
    i18n = config["plugins"].get("i18n")
    if i18n is None or len([language for language in i18n.config.languages if language.build]) < 2:
        # One language has no switcher.
        return

    page = Path(config["site_dir"]) / "404.html"
    fronts = {language.locale: "/" if language.default else f"/{language.locale}/" for language in i18n.config.languages}
    html, count = LINK.subn(lambda match: match[1] + fronts[match[3]] + match[2], page.read_text(encoding="utf-8"))
    if count == 0:
        raise PluginError("404.html has no language links; the hook language_switch_404 is not needed or misses them")
    page.write_text(html, encoding="utf-8")
