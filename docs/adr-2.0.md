# ADR: BEAR.QueryRepository 2.0 — Core Model and Subtractive Redesign

- **Date**: 2026-12-05
- **Status**: Accepted (in progress on `simplify-log-lifecycle` and `Koriym.SemanticLogger#add-is-top-level`)

## Context

`BEAR.QueryRepository` redefines web application caching around a declarative dependency graph and forensic observability:

### The Core Model (What Does Not Change)

1. **Three declarative dependency primitives explain all content dependencies**:
   - `#[Embed]` — structural parent → child containment.
   - `#[Link(rel: 'collection', href: ...)]` — element → collection invalidation.
   - `#[DependsOn]` — implicit / data-driven cross-resource dependency.
   - Together, these form a static + runtime dependency graph whose **blast radius** can be visualized for both humans and AI agents (`#[Purge]` and `#[Refresh]` remain explicit escape hatches).

2. **Three orthogonal caching scopes**:
   - `#[Cacheable]` — resource state (`body`, and `view` when `type: 'view'`).
   - `#[CacheableResponse]` — HTTP representation (`view`, CDN headers, surrogate keys, donut recomposition).
   - `#[DonutCache]` — outer template caching for dynamic responses that cannot carry a whole-page ETag.

3. **Forensic structured logging (`src/Log/Context/*`)**:
   - Distributed cache failures (silent write refusals, missed purge tags, skipped dependencies) are invisible from HTTP responses and metrics alone.
   - Typed `Context/*` DTOs validated against `docs/schemas/context/*.json` are flat, low-maintenance, and stay in `BEAR.QueryRepository`.

### The Problem: Accidental Complexity Outside the Core

Between `1.17.0` and `1.20.2`, 10+ lifecycle classes (~560 lines) accumulated in `src/Log/` to plug operational holes one by one (`LogSinkInterface`, `ShutdownFlush`, `ShutdownFlushProvider`, `ConcurrentRuntimeInterface`, `HostRuntime`, `SafeSemanticLogger`, `SafeSemanticLoggerProvider`, `Session`, `SessionStoreInterface`, `ProcessSession`, `TopLevelAwareInterface`).

Root-cause analysis showed this complexity stemmed from **one design decision**: making the logger own its flush sink and arm it in `__unserialize()`. Both upstream assumptions behind that decision have since disappeared:
1. `ray/compiler` 1.17+ (`CompiledInjector::__sleep()` serializes only `scriptDir`) and `BEAR.Package` 1.24+ no longer serialize singleton logger instances across requests.
2. `koriym/semantic-logger` 0.11+ caps each session at 1,000 open/close pairs (`DEFAULT_MAX_RECORDS`), eliminating unbounded memory growth on unflushed sessions.
3. `SessionStoreInterface` / `Session` / `ProcessSession` had no real concurrent host implementation; `ConcurrentRuntimeInterface` existed only for unit test mocking; `SafeSemanticLogger`'s external `$depth` counter duplicated `SemanticLogger::$openStack` and could drift on LIFO violations.

Meanwhile, `1.x` accumulated 279+ commits and numerous behavior changes since `1.20.2`, making the release boundary between `1.21.0` and `2.0.0` blurry.

## Decisions

### 1. Release Strategy: `1.21.0` (Final `1.x`) → `2.0.0` (Subtractive Release)

- **`1.21.0` (final `1.x` release, from `1.x` at `d5e61bea` via PR #318)**:
  - Delivers all critical bug fixes and new dependency features (`#[Embed]` uncached child dependency, `#[Link(rel: 'collection')]`, `#[DependsOn(key: ...)]`, `AppSurrogateKeyModule`, Redis expiring tags, Memcached prod pool, `ShutdownFlush` refusal/serialization fix, `ResourceDonut` embed restoration) to `^1.0` users with `src-deprecated/` still intact.
- **`2.0.0` (subtractive architecture cleanup)**:
  - Focuses cleanly on removing accumulated legacy/plumbing layers without mixing in unrelated feature churn.

### 2. Invert and Collapse `src/Log/` Lifecycle (11 Files → 2 Files)

Invert ownership: **the flusher knows the logger; the logger knows nothing about flushing or serialization.**

- **`LogFlush` (`src/Log/LogFlush.php`)**: Non-throwing flush handing `LogJson` to the primary `LogWriterInterface` and receivers via `error_log()` on failure. Sequential resident hosts (e.g., RoadRunner workers) can call `LogFlush::flush($logger)` at request end.
- **`CacheLoggerProvider` (`src/Log/CacheLoggerProvider.php`, `@internal`)**: Single provider creating the logger and registering `register_shutdown_function()`. In a RoadRunner worker or Swoole coroutine, logs once via `error_log()` and returns `new NullSemanticLogger()` — replacing `arm(): bool`, `$refused`, `$silent`, `ConcurrentRuntimeInterface`, and `HostRuntime` with 3 lines.
- **Host responsibility for interleaved async runtimes**: Full per-request tree forensics are proven in synchronous single-request/sequential environments. Interleaved async hosts (Swoole coroutines, ReactPHP, Amp) that want request-scoped logging override the `#[CacheLog]` binding in their own host module rather than forcing session-store abstractions into `BEAR.QueryRepository`.
- **Keep `src/Log/Context/*` and writers/policies in `BEAR.QueryRepository`**: Do **not** extract writers/sinks into `koriym/semantic-logger` yet — `Koriym.SemanticLogger` is pre-1.0 (`split-stree` in progress), already has `DevLogger`, and has no second consumer of shutdown/file plumbing yet. Revisit only after `koriym/semantic-logger` reaches `1.0` and a second consumer exists.

### 3. Move Top-Level Detection to `koriym/semantic-logger`

- Add `Koriym\SemanticLogger\TopLevelAwareInterface` (`isTopLevel(): bool`) implemented by `SemanticLogger` (`$openStack->isEmpty() && $unrecordedDepth === 0`) and `DevSemanticLogger`, and **not** implemented by `NullSemanticLogger` (zero hot-path allocations when logging is off; no BC break for existing `SemanticLoggerInterface` implementers).
- Once `koriym/semantic-logger` releases this interface, delete the temporary `BEAR\QueryRepository\Log\TopLevelLogger` and `BEAR\QueryRepository\Log\TopLevelAwareInterface`, leaving `src/Log/` lifecycle at **2 files (~105 lines)**.

### 4. Retire Legacy Public Surface

- Move the 10 legacy `1.17.0`–`1.20.x` lifecycle files from `src/Log/` to `src-deprecated/Log/` on `simplify-log-lifecycle` (keeping autoload BC during transition).
- Drop the dead `RepositoryLoggerInterface` binding from `DonutCacheModule` (unify exclusively on `SemanticLoggerInterface`).
- For `2.0.0`, remove `src-deprecated/`, `src-annotation-deprecated/`, `HttpCache`'s deprecated `BEAR\QueryRepository\HttpCacheInterface` alias, and unused `ServerContextInterface::has()`.

## Roadmap

1. **Ship `1.21.0`**: Update PR #318 (`release-1.21.0`) with `d5e61bea`, merge, and tag `1.21.0`.
2. **Ship `koriym/semantic-logger` (next release)**: Open & merge PR from `add-is-top-level` (`184f49ee`).
3. **Ship `BEAR.QueryRepository` `2.0.0`**:
   - Merge `simplify-log-lifecycle` (already passing `composer tests`, `phpmd`, and 100% PCOV coverage with `-427` net lines in `src/`).
   - Switch `CacheLoggerProvider` to `new SemanticLogger()` directly and remove temporary `TopLevelLogger` + `BEAR\QueryRepository\Log\TopLevelAwareInterface` once `koriym/semantic-logger` is released.
   - Remove `src-deprecated/`, `src-annotation-deprecated/`, deprecated `HttpCacheInterface` alias, and `ServerContextInterface::has()`.
   - Add `conflict: { "ray/compiler": "<1.17" }` in `composer.json` to guarantee compiled injectors do not serialize singleton loggers.
