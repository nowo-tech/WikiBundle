# Wiki Bundle

[![CI](https://github.com/nowo-tech/WikiBundle/actions/workflows/ci.yml/badge.svg)](https://github.com/nowo-tech/WikiBundle/actions/workflows/ci.yml) [![Packagist Version](https://img.shields.io/packagist/v/nowo-tech/wiki-bundle.svg?style=flat)](https://packagist.org/packages/nowo-tech/wiki-bundle) [![Packagist Downloads](https://img.shields.io/packagist/dt/nowo-tech/wiki-bundle.svg)](https://packagist.org/packages/nowo-tech/wiki-bundle) [![License](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE) [![PHP](https://img.shields.io/badge/PHP-8.2%2B-777BB4?logo=php)](https://php.net) [![Symfony](https://img.shields.io/badge/Symfony-7.4%20%7C%208.0%20%7C%208.1%2B-000000?logo=symfony)](https://symfony.com) [![GitHub stars](https://img.shields.io/github/stars/nowo-tech/WikiBundle.svg?style=social&label=Star)](https://github.com/nowo-tech/WikiBundle) [![Coverage](https://img.shields.io/badge/Coverage-100%25-brightgreen)](#tests-and-coverage)

> ⭐ **Found this useful?** Give it a **star** on [GitHub](https://github.com/nowo-tech/WikiBundle) so more developers can find it.

Symfony bundle for a **versionable team wiki**: spaces, page trees, immutable revisions, diff, search, and Tiptap rich-text editing or the Milkdown Markdown editor.

**FrankenPHP demos:** runtime is selected with **`FRANKENPHP_MODE`** (`worker` default, or `classic` for per-request PHP / hot-reload). See [docs/DEMO-FRANKENPHP.md](docs/DEMO-FRANKENPHP.md).

![FrankenPHP Friendly Worker Mode](docs/images/frankenphp-friendly.png)

This bundle is **FrankenPHP worker mode friendly**, including kernel reset false (`FRANKENPHP_RESET_KERNEL=false`) and setups where the services resetter does not run (a host that removes or bypasses it, `messenger:consume --no-reset`, long-running commands): its request memos are emptied at every request, console and Messenger boundary, not only by `kernel.reset` (see [docs/FRANKENPHP-WORKER-AUDIT.md](docs/FRANKENPHP-WORKER-AUDIT.md)).

| Page view | Space home | Version history |
| --- | --- | --- |
| ![Wiki page view: UiKit page header with Edit, History and Archive, the nested page tree of the space next to the rendered page](docs/images/demo/wiki-page.webp) | ![Space home: New page and exports in the header, page tree, in-space search and the archived pages with Restore](docs/images/demo/wiki-space.webp) | ![Version history: revisions with Compare and Restore, the restore confirmation open as a native dialog](docs/images/demo/wiki-history.webp) |

| Tree menu and previous / next (1.39) | Icon / emoji picker (1.39) | Edit view (1.39) |
| --- | --- | --- |
| ![Page tree context menu open on a row (Rename, Change icon / emoji, Add child page, Add sibling page, Copy link), emoji page icons and the previous / next page links](docs/images/demo/wiki-tree-menu.webp) | ![Change icon dialog with the IconSelector picker on its Emoji tab](docs/images/demo/wiki-icon-picker.webp) | ![Edit view: the title field at heading size above the icon picker](docs/images/demo/wiki-edit.webp) |

## Features

- Wiki **spaces** scoped per team or user
- **Pages** with slug, parent/child tree, archive (revisions kept)
- **Page tree menu, icon / emoji picker, previous / next** (1.39, opt-in) — right click / Shift+F10 / «…» on a tree row: Rename, Change icon / emoji, Add child / sibling page, Copy link (permission-aware); optional visual picker and emoji icons with **[IconSelectorBundle](https://github.com/nowo-tech/IconSelectorBundle)** ^1.6; `web_ui.page_nav` links in reading order ([Usage](docs/USAGE.md#icon-picker-emoji-icons-and-the-tree-menu-139))
- **Immutable revisions** on every save
- **Revision diff** between any two versions; 1.45 (`history.rendered_diff`, Milkdown): the rendered block and word diff, rendered for the viewer and sanitized
- **Favourites, recently viewed and backlinks (1.45, opt-in)** — star pages and find them above the tree with the pages opened last; "Linked from" after the page body from the bundle's own reference index; every list filtered for the viewer before it is cut ([Usage](docs/USAGE.md#favourites-recents-and-backlinks-145))
- Full-text **search** in title and current revision body (per space or all accessible spaces), with contextual excerpts
- **Import / export** — Outline and Notion Markdown trees (UI + `wiki:import` / `wiki:export` commands)
- **Symfony AI (optional)** — ask questions about wiki content with RAG context (`symfony/ai-bundle`)
- `WikiAccessPolicyInterface` + `WikiTeamMembershipSourceInterface` for app ACL (framework-free ports)
- **Standard Symfony and DDD / hexagonal hosts (1.36)** — attribute mapping, a Doctrine user and the 1.x ports by default; opt-in framework-free port twins, operations by id, XML mapping, users stored by id and a private entity manager for DDD hosts ([Architecture](docs/ARCHITECTURE.md), [Usage › DDD host](docs/USAGE.md#using-it-from-a-ddd--hexagonal-application))
- Pages on the **[UiKitBundle](https://github.com/nowo-tech/UiKitBundle) page contract** (list / show / form scaffolds, value-free view models, `<dialog>` confirm for Archive / Restore): the host themes them once with `nowo_ui_kit` — see [Templates](docs/TEMPLATES.md)
- CSRF on every POST action (the container refuses to compile without form CSRF protection)
- Integrates **[TiptapEditorBundle](https://github.com/nowo-tech/TiptapEditorBundle)** (`variant: notion` by default)
- **Markdown pages (optional)** — `editor.type: markdown` stores the Markdown source with a sanitized HTML cache, an extensible league/commonmark + GFM renderer and `wiki:convert-markdown` for existing pages ([Usage](docs/USAGE.md#markdown-pages-111))
- **Milkdown editor (optional)** — `editor.type: milkdown` with **[MilkdownEditorBundle](https://github.com/nowo-tech/MilkdownEditorBundle)**: page links, mentions, Tabler icons, callouts, math and Mermaid rendered per viewer under Milkdown's limits, and `wiki:convert-markdown --report` with a per-page fidelity report ([Usage](docs/USAGE.md#milkdown-editor-113))
- **Section anchors and link picker (1.40, Milkdown >= 1.18)** — stable heading ids (`{#id}`), links to a section (`[[wiki:<uuid>#<id>]]` → `#nowo-h-<id>`, labelled `Title › Section`), a "link to this section" control on every heading, and the Milkdown link picker served by the bundle (`editor.milkdown.link_picker`: same-tenant wikis, permission-filtered, rate-limited) ([Configuration](docs/CONFIGURATION.md#section-anchors-and-the-link-picker-140))
- **Co-editing (optional)** — several people edit one Milkdown page at once over Mercure (`nowo_wiki.collaboration`): edit permission and a rate limiter on every request, a bounded Yjs log, reset only when needed ([Usage](docs/USAGE.md#co-editing-113))
- **Comments (optional, 1.16)** — inline and page comments in a right-side panel toggled from the page tabs (UiKit side panel, Milkdown 1.6 thread component), default-deny rights, live updates with co-editing, `nowo_wiki.comment.*` events ([Usage](docs/USAGE.md#comments-116))
- **Avatars (1.16)** — authors' pictures from a host resolver, only beside real names ([Configuration](docs/CONFIGURATION.md#avatars-116))
- **REST API (optional, 1.24)** — `nowo_wiki.api`: a JSON API for scripts and agents with the host's tokens: wikis, pages (Markdown in, the reader's Markdown out), saves from a known revision (409 on a stale one), revisions, search, comments and files, level ∩ access ∩ *where* on every request ([API](docs/API.md))
- **Creator-only spaces and access events (2.7, opt-in)** — a space only its creator can open (managers, administrators, API / MCP / console callers meet a space that does not exist), a host voter, an audited operator recovery command and `nowo_wiki.space.access_changed` for every access-affecting change ([Contract](docs/SPACE-ACCESS-CONTRACT.md))
- **Plain-text search (1.16)** — the `content_text` column, so Markdown punctuation and directive attributes are never hits ([Configuration](docs/CONFIGURATION.md#search-text-116))
- Web UI options under `nowo_wiki.web_ui` (`enabled`, `path_prefix`, `layout_template`, `templates.<page>`) and roles per action under `nowo_wiki.security.roles`

## Installation

```bash
composer require nowo-tech/wiki-bundle nowo-tech/tiptap-editor-bundle
```

```yaml
# config/packages/nowo_wiki.yaml
nowo_wiki:
    user_class: App\Entity\User
```

See [Installation](docs/INSTALLATION.md).

## Demo

```bash
make -C demo/symfony8 up
# Demo started at: http://localhost:8025  →  /tools/wiki
make demo-smoke
```

The screenshots at the top of this README come from this demo; refresh them with `make -C demo/symfony8 demo-screenshots` (`make -C demo/symfony8 test-e2e` runs the Playwright happy path).

## Documentation

- [Installation](docs/INSTALLATION.md)
- [Configuration](docs/CONFIGURATION.md)
- [Usage](docs/USAGE.md)
- [Contributing](docs/CONTRIBUTING.md)
- [Code of Conduct](CODE_OF_CONDUCT.md)
- [Changelog](docs/CHANGELOG.md)
- [Upgrading](docs/UPGRADING.md)
- [Release](docs/RELEASE.md)
- [Security](docs/SECURITY.md)
- [Engram](docs/ENGRAM.md)
- [Spec-driven development](docs/SPEC-DRIVEN-DEVELOPMENT.md)
- [GitHub Spec Kit](docs/SPEC-KIT.md)
- [Roadmap](docs/ROADMAP.md)

### Additional documentation

- [High load (transactions, locks, 409 + Retry-After)](docs/HIGH-LOAD.md)
- [Architecture: standard Symfony and DDD hosts](docs/ARCHITECTURE.md)
- [Templates (UiKit page contract)](docs/TEMPLATES.md)
- [REST API](docs/API.md) ([OpenAPI](docs/openapi.yaml))
- [PSR evaluation (REQ-CS-007)](docs/PSR.md)
- [GitHub Actions CI requirements](docs/GITHUB_CI.md)
- [Demo with FrankenPHP](docs/DEMO-FRANKENPHP.md)
- [Coverage gates and exclusions (REQ-TEST-003)](docs/COVERAGE.md)

## Tests and coverage

| Language | Coverage |
|----------|----------|
| PHP | **100%** — `make test-coverage` |
| TypeScript | **100%** — `make test-ts` (wiki assets) |

PHPUnit: **3440 tests** (CI on `main`). PHP coverage is enforced at 100% via `make test-coverage-100` / `composer test-coverage-100`; TypeScript coverage is enforced by the `vitest.config.ts` thresholds (100%). The few defensive `@codeCoverageIgnore` blocks are listed in [docs/COVERAGE.md](docs/COVERAGE.md).

## License

MIT — see [LICENSE](LICENSE).
