# Changelog — siro-mcp-server

## [Unreleased]

## [0.4.6] - 2027-01-01

### Fixed
- `sirosoft/core` requirement raised `^1.6.3` → `^1.6.7` and the lock refreshed: 1.6.3 predates the 2026-12-24 security patch, so a fresh MCP install could pull a vulnerable core.
- `siro://debug/traces/latest` never found real traces: it read the
  flat `storage/framework/traces/*.json` layout, but core's Logger
  writes date/hash-partitioned
  `storage/logs/traces/YYYY/MM/DD/<hash>/trace-*.json` with an int
  `status`, `time_ms`, and `exception {class, message}`. The resource
  now reads the core layout (bounded-memory newest-file scan, secrets
  still redacted) and keeps the legacy flat layout as a fallback.
- `siro://debug/errors/latest` likewise missed core's
  `storage/logs/main/error.log` and month-partitioned
  `storage/logs/daily/YYYY-MM/error-*.log`; it now reads both (newest
  wins, legacy flat logs as fallback) and reads only the file tail
  instead of loading a whole rotated log.

### Changed
- `serverInfo.version` and the startup banner now report 0.4.6.
- Public contact metadata synced: `support.email` is
  `founder@sirophp.com` (with issues/source links) and Packagist
  keywords added for discoverability.
- Dependabot added (Composer + GitHub Actions, weekly).

## [0.4.5] - 2026-12-11

### Fixed
- `serverInfo.version` and the startup banner reported **0.4.3** on the
  0.4.4 package; they now report the package version (0.4.5).
- Dropped the unreadable `siro://app/schema` resource listing (#10,
  merged to main 11 Dec 2026 as `fb206c1`, cherry-picked onto this
  release branch with the version kept at 0.4.5): listed resources are
  now all readable.
- Docs drift vs code corrected (#9).

### Changed
- `.gitattributes` export-ignore (#11): Packagist dist no longer ships
  tests/docs/dev tooling — effective from this release.

## [0.4.4] - 2026-12-05

### Dependencies
- `sirosoft/core` constraint tightened from `^1.0.14` to `^1.6.3` and
  `composer.lock` refreshed from core v1.6.2 to **v1.6.3**. The old floor
  allowed core versions the server is not actually compatible with:
  `ONBOARDING.md` (quickstart docs) only exists since core 1.6.2, and the
  scaffolds rely on 1.6.2 behaviour fixes (Validator strictness, Model
  array/object casts, `make:*` traversal rejection). Technical minimum is
  core 1.6.2; the constraint is set to the dogfooded 1.6.3 patch.

### Fixed
- `siro://app/middleware` never listed core middleware: `AppResource`
  looked in `vendor/sirosoft/core/src/Middleware`, but `sirosoft/core`
  maps PSR-4 to the package root, so the classes live in
  `vendor/sirosoft/core/Middleware`. Path corrected; regression test added.

## [0.4.3] - 2026-12-03

### Fixed
- `scaffold_migration` emits `$table->bigint()` / `$table->datetime()` — the
  previously generated `bigInteger()` / `dateTime()` do not exist on core
  1.6.2's `Blueprint` and fatalled generated migrations (C1).
- Approval bypass via `execute_cli make:*`: all 20 file-generating `make:*`
  commands now require the operator approval token, like the native
  `scaffold_*` tools (S1).
- `read_documentation quickstart` and `siro://docs/quickstart` now resolve
  to core's root `ONBOARDING.md` (the old `docs/guides/QUICKSTART.md` never
  existed) (C2).
- `DocsResource` prefers `vendor/sirosoft/core/docs` and falls back to
  project `docs/`; `model` / `migration` / `queue` / `deployment` now map
  to real files, and `siro://docs/migration` is listed (C3).
- `siro://app/config` redacts secrets by secret-name pattern instead of a
  6-key allowlist, and now requires the approval token to read (S3).
- Debug traces and error logs are secret-redacted like audit records (S4).
- `config:clear` / `env:cache` are no longer classified read-only and
  require approval (S7).
- Scaffold inputs are validated (identifier regex, allowlisted column/cast/
  relation types, foreign-key actions) before interpolation into generated
  PHP; `ScaffoldModel` validates its destination before `mkdir` (S8, S11).
- `.env*` files, `.git/`, and `vendor/` are denied by `PathValidator` (S2).
- Internal errors return generic text on the wire (details to STDERR only);
  stdio lines are capped at 1 MiB; non-object `tools/call` arguments are
  rejected with `-32602`; protocol `2025-11-25` is accepted (C6, S9).
- Audit log is pruned to the newest 500 runs (S10).
- `RouteGraph` also parses `Route::` facade calls and `#[Route]` /
  `#[RouteAttribute]` controller attributes, across all `routes/*.php` (C5).
- `execute_cli` no longer claims "sandboxed execution" (S6); README and
  `docs/OPERATIONS.md` document the real approval workflow, including
  `make:*` approval.

### Dependencies
- PHP floor raised to `>=8.4.1` (matches core 1.6.2); `composer.lock`
  refreshed from core v1.3.0 to **v1.6.2**; README core support 1.3 → 1.6.2 (C4).

## [0.4.2] - 2026-10-07

### Fixed
- `patch_file` tolerates CRLF line endings: matching runs on LF-normalized
  lines and the file's own endings are restored on write — LF diffs now apply
  to CRLF-checked-out files (Windows) and vice versa.

## [0.4.1] - 2026-10-07

### Fixed
- `read_documentation` topics carrying a `#section` fragment (`model`,
  `migration`) no longer report "file not found" — the fragment is stripped
  for file lookup and the section is extracted after reading.

## [0.4.0] - 2026-10-07

### Added
- `scaffold_resource` now generates the full layered stack: model + migration
  + repository + service + controller + API resource + routes + feature test
  (previously model + migration + controller + routes only).
- Scaffolded controllers follow the current core conventions (`Siro\Core\Request`,
  `Siro\Core\Response`, `Response::paginated/success/created/error`,
  `Model::query()->paginate()`) and support service-layer delegation.
- Strict input validation for scaffold names, columns, relations, and route
  prefixes with fail-closed error messages.

### Fixed
- Model scaffolding emits the real core namespaces
  (`Siro\Core\DB\SoftDeletes`, `Siro\Core\DB\Relations\*`) instead of
  non-existent `Siro\Core\Model\SoftDeletes` / `Siro\Core\ModelRelations\*`.
- Relation methods are generated inside the model class body (previously
  appended after the closing brace).
- Generated services use core's `getAll`/`getById` naming over the repository's
  `findAll`/`findById`; generated API resources implement `toArray(): array`
  over `$this->data` per `Siro\Core\Resource`.

### Dependencies
- `sirosoft/core` lockfile aligned to v1.3.0 (`^1.0.14` constraint covers 1.x).

## [0.3.0] - 2026-09-16

### Added
- Redacted JSONL audit records for every MCP tool execution.
- `siro://mcp/runs/*` resources for reading recent execution results.
- Operator approval token gate for mutations and destructive CLI commands.
- Run IDs in tool response metadata.

### Security
- Mutation tools fail closed when `SIRO_MCP_APPROVAL_TOKEN` is not configured.
- Audit output truncates large values and redacts secrets, passwords, tokens, and API keys.

## [0.2.0] - 2026-09-15

### Added
- MCP protocol negotiation for supported 2024-11-05 and 2025.x clients.
- JSON-RPC parse and invalid-request error responses.

### Fixed
- Path validation now enforces the project-root boundary correctly.
- Patch application validates context exactly and handles end-of-file additions.
- Server and package versions are aligned.

## [0.1.1] - 2026-06-15

### Fixed
- Minor bug fixes and stability improvements

## [0.1.0] - 2026-06-01

### Added
- Initial release of Siro MCP Server
- 9 tools: analyze_project, read_documentation, execute_cli, write_file, patch_file, scaffold_model, scaffold_controller, scaffold_migration, scaffold_resource
- 3 resource providers: App, Debug, Docs
- Context analyzers: ModelGraph, RouteGraph, ProjectAnalyzer
- Path traversal protection, CLI command whitelist
- JSON-RPC 2.0 over stdio
