# Contributing & Local Setup

`In-Absentia-BYOND` is open source under the **GNU Affero General Public License v3.0 (AGPL-3.0)** ([`LICENSE`](https://github.com/Valgorithms/In-Absentia-BYOND/blob/main/LICENSE)), matching its `civ13-core` engine submodule. The companion Discord bot ([`Valgorithms/DiscordPHP-IA`](https://github.com/Valgorithms/DiscordPHP-IA)) is maintained separately under the **MIT License**.

## Repository & Coding Standards

See [`AGENTS.md`](https://github.com/Valgorithms/In-Absentia-BYOND/blob/main/AGENTS.md) for the complete architectural invariants. Key rules:

- **Never edit `core/` directly** — extend `civ13-core` via `code/hooks/ia_core_hooks.dm` and `activity-plugin/`.
- **BYOND DM (`code/`, `in_absentia.dme`)**: Must compile with `0 errors, 0 warnings` (`-max_errors 0`), avoid eager global list initializers, pass `core/tools/refs/check_refs.py` and `core/tools/storeys/check_storey_lookups.py`, and pass `tools/run_smoke.py`.
- **ReactPHP Sidecar (`sidecar/`)**: PHP `^8.3` with PostgreSQL + SQLite PDO test parity; run PHPUnit (`vendor/bin/phpunit -c phpunit.xml.dist`, or `php vendor\phpunit\phpunit\phpunit -c phpunit.xml.dist` on Windows).
- **Discord Activity Plugin (`activity-plugin/`)**: Strict CSP compliance (zero inline scripts or `on*` handlers); run `node --test activity-plugin/test_ia_panel.mjs`.
- **Issues**: Please use the [GitHub issue tracker](https://github.com/Valgorithms/In-Absentia-BYOND/issues) for bug reports and feature proposals.

## Building & Previewing the Wiki Locally

This wiki is built with [mdBook](https://rust-lang.github.io/mdBook/) and requires **no external preprocessors** — only the standard `mdbook` binary (`v0.5.x`).

### 1. Install mdBook
Download the prebuilt binary for your platform from the [mdBook Releases](https://github.com/rust-lang/mdBook/releases) page, or install via Cargo:

```bash
cargo install mdbook
```

### 2. Build or Serve Live
From the repository root:

```bash
# Build static HTML into wiki/book/
mdbook build wiki

# Start a local dev server with live reload at http://localhost:3000
mdbook serve wiki --open
```

### 3. Wiki Structure

```text
wiki/
├── book.toml                 # mdBook configuration & search settings
├── theme/
│   ├── head.hbs              # Fonts, OpenGraph & theme-color meta tags
│   ├── in-absentia.css       # Custom dark obsidian/brass/teal UI theme
│   └── in-absentia.js        # Breadcrumbs, sidebar search, on-page TOC & section footer
└── src/
    ├── SUMMARY.md            # Navigation hierarchy
    ├── README.md             # Landing page (hero & topic cards)
    ├── world/                # Persistent world, core loop, lore & species
    ├── mechanics/            # Contracts, stats, legacy, research, economy, governance/magic
    └── architecture/         # BYOND + ReactPHP + Discord architecture, status & contributing
```

### Guidelines for Wiki Edits
- **Keep design vs. implementation honest.** Use status badges (`Design Specification`, `WIP`, `Implemented`) whenever documenting features.
- **Verify links locally** with `mdbook build wiki` before pushing. Remember that links inside Markdown use `.md` paths, while links inside raw HTML cards or callouts must use `.html` paths.
