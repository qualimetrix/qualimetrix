"""MkDocs hook: publishes a compact markdown copy of every English page.

`llms.txt` (hand-written, in docs/) is the index an agent reads first. Each
page it links to is served beside the HTML under its source path, so an agent
loads the one page it needs instead of the whole documentation.

Warnings fail the build under `--strict`. They cover what is invisible on the
rendered site: a page missing from llms.txt, a link to nothing, and
unbalanced llms markers.
"""

from __future__ import annotations

import logging
import posixpath
import re
from pathlib import Path
from typing import Any, Callable

log = logging.getLogger("mkdocs.hooks.publish_llm_pages")

SITE_URL = "https://qualimetrix.dev/"
INDEX = "llms.txt"

# Full source paths. The home page advertises the product to people, and the
# changelog is longer than the rest of the documentation. Links to them lead
# to the HTML page.
HTML_ONLY_PAGES = {"index.md", "changelog.md"}

_generated = False

_SKIP_BEGIN_RE = re.compile(r"<!--\s*llms:skip-begin\s*-->")
_SKIP_END_RE = re.compile(r"<!--\s*llms:skip-end\s*-->")
_SKIP_BLOCK_RE = re.compile(
    r"<!--\s*llms:skip-begin\s*-->.*?<!--\s*llms:skip-end\s*-->", re.DOTALL
)
_ONLY_OPEN_RE = re.compile(r"<!--\s*llms-only\s*\n")
_ONLY_BLOCK_RE = re.compile(r"<!--\s*llms-only\s*\n(.*?)\s*-->", re.DOTALL)
_COMMENT_LINE_RE = re.compile(r"^\s*<!--.*-->\s*$")
_FENCE_RE = re.compile(r"^\s*(`{3,}|~{3,})(.*)$")
_CALLOUT_RE = re.compile(r'^(?:!!!|\?\?\?\+?)\s+(\w+)\s*(?:"([^"]*)")?\s*$')
_TAB_RE = re.compile(r'^===\s+"([^"]+)"\s*$')
_LINK_RE = re.compile(r"\]\(([^)\s]+)\)")
_LINK_ID_RE = re.compile(r"(\]\([^)\s]+\))\{ #[^}]+\}")


def on_post_build(config: dict[str, Any], **kwargs: Any) -> None:
    """Runs once: the i18n plugin builds the site again for every language."""
    global _generated  # noqa: PLW0603
    if _generated:
        return
    _generated = True

    docs_dir = Path(config["docs_dir"])
    site_dir = Path(config["site_dir"])
    pages = [p for p in _collect_pages(config.get("nav") or []) if p not in HTML_ONLY_PAGES]

    for page in pages:
        content = (docs_dir / page).read_text(encoding="utf-8")
        _validate_markers(content, page)
        target = site_dir / page
        target.parent.mkdir(parents=True, exist_ok=True)
        target.write_text(transform(content, page, set(pages)), encoding="utf-8")

    _validate_index((docs_dir / INDEX).read_text(encoding="utf-8"), set(pages))
    log.info("Published %d markdown pages for %s", len(pages), INDEX)


def _collect_pages(nav: list[Any]) -> list[str]:
    pages: list[str] = []
    for item in nav:
        for value in item.values() if isinstance(item, dict) else [item]:
            if isinstance(value, list):
                pages.extend(_collect_pages(value))
            elif not value.startswith(("http://", "https://")):
                pages.append(value)
    return pages


def _validate_markers(content: str, page: str) -> None:
    begins, ends = len(_SKIP_BEGIN_RE.findall(content)), len(_SKIP_END_RE.findall(content))
    if begins != ends:
        log.warning("%s: unbalanced llms:skip markers (%d begin, %d end)", page, begins, ends)

    opened, closed = len(_ONLY_OPEN_RE.findall(content)), len(_ONLY_BLOCK_RE.findall(content))
    if opened != closed:
        log.warning("%s: unbalanced llms-only blocks (%d opened, %d closed)", page, opened, closed)


def _validate_index(index: str, pages: set[str]) -> None:
    linked = {
        href[len(SITE_URL):].split("#")[0]
        for href in _LINK_RE.findall(index)
        if href.startswith(SITE_URL)
    }
    for page in sorted(pages - linked):
        log.warning("%s: no link to %s, so agents cannot find the page", INDEX, page)
    for href in sorted(linked - pages):
        log.warning("%s: link to %s, which is not a published markdown page", INDEX, href)


def transform(content: str, page: str, pages: set[str]) -> str:
    """Turns MkDocs markdown into compact plain markdown.

    Fenced code is copied as written.
    """
    content = _SKIP_BLOCK_RE.sub("", content)
    content = _ONLY_BLOCK_RE.sub(lambda match: match.group(1), content)
    text = "\n".join(_render(content.split("\n"), lambda line: _convert_links(line, page, pages)))

    return re.sub(r"\n{3,}", "\n\n", text).strip() + "\n"


def _render(lines: list[str], link: Callable[[str], str]) -> list[str]:
    result: list[str] = []
    fence: str | None = None
    i = 0
    while i < len(lines):
        line = lines[i]
        i += 1

        marker = _FENCE_RE.match(line)
        if fence is not None:
            result.append(line)
            if marker and marker[1].startswith(fence) and not marker[2].strip():
                fence = None
            continue
        if marker:
            fence = marker[1]
            result.append(line)
            continue

        if re.match(r"^---\s*$", line) or _COMMENT_LINE_RE.match(line):
            continue

        callout, tab = _CALLOUT_RE.match(line), _TAB_RE.match(line)
        if callout or tab:
            body: list[str] = []
            while i < len(lines) and (lines[i].startswith("    ") or not lines[i].strip()):
                body.append(lines[i][4:])
                i += 1
            while body and not body[-1].strip():
                body.pop()
            rendered = _render(body, link)
            if callout:
                result.append(f"> **{callout[2] or callout[1].capitalize()}:**")
                result.extend(f"> {row}".rstrip() for row in rendered)
            else:
                result.extend([f"**{tab[1]}:**", "", *rendered])
            result.append("")
            continue

        if line.lstrip().startswith("|"):
            line = re.sub(r"-{4,}", "---", line) if re.match(r"^[\s|:-]+$", line) else line
            line = re.sub(r" {2,}", " ", line)

        result.append(link(line))

    return result


def _convert_links(line: str, page: str, pages: set[str]) -> str:
    """Makes relative links absolute, addressing markdown pages where they exist."""

    def replace(match: re.Match[str]) -> str:
        href = match.group(1)
        if href.startswith(("http://", "https://", "#", "mailto:")):
            return match.group(0)

        path, hash_, fragment = href.partition("#")
        resolved = posixpath.normpath(posixpath.join(posixpath.dirname(page), path))
        if resolved.endswith(".md") and resolved not in pages:
            if resolved not in HTML_ONLY_PAGES:
                log.warning("%s: link to %s, which is not in the nav", page, resolved)
            resolved = re.sub(r"(^|/)index\.md$|\.md$", "/", resolved).lstrip("/")

        return f"]({SITE_URL}{resolved}{hash_}{fragment})"

    return _LINK_ID_RE.sub(r"\1", _LINK_RE.sub(replace, line))
