# Upgrading to BEAR.QueryRepository 1.21

This guide covers upgrading an application from `1.20.x` to `1.21.x` (current `1.x`), including dependency updates, required compatibility fixes, behaviour changes to audit, and optional adoption of the new features.

## 1. Requirements & Composer Update

| Dependency | Required Version | Reason |
|---|---|---|
| PHP | `^8.2` | — |
| `ext-zlib` | required | Default deflate compression in Redis storage modules |
| `ray/di` | `^2.25` | `EnvProvider` for runtime storage credentials |
| `bear/resource` | `^1.36` | Donut hole link tracking via `toUri()` fragment |
| `bear/sunday` | `^1.10` | `ServerContextInterface` inheritance |
| `ray/compiler` | `^1.17` | Compiled DI compatibility (conflicts with `<1.17`) |
| `symfony/cache` | `^6.4.12 \|\| ^7.3 \|\| ^8.0` | Lazy Redis connections (`^8.2` required for `StoragePdoModule`) |

### Stable release (once `1.21.0` is tagged)

```bash
composer require bear/query-repository:^1.21 --with-all-dependencies
```

### Testing `1.x` before tagging

Add the repository to `composer.json` and alias `1.x-dev`:

```json
{
    "repositories": [
        {
            "type": "vcs",
            "url": "https://github.com/bearsunday/BEAR.QueryRepository.git"
        }
    ],
    "require": {
        "bear/query-repository": "1.x-dev as 1.21.0",
        "ray/di": "^2.25",
        "bear/sunday": "^1.10"
    }
}
```

```bash
composer update bear/query-repository --with-all-dependencies
```

> Note: use `1.x-dev` (not `dev-1.x`) for Composer branch aliasing on the `1.x` branch.

---

## 2. Required Compatibility Fixes

### 2.1 Remove deprecated ETag pool bindings

Stored entries now hold their own ETag, so the separate ETag pool is no longer read or written.

- Remove `StorageMemcachedEtagModule` installations.
- Remove any custom `#[EtagPool]` bindings (no longer read).
- Remove calls to `ResourceStorageInterface::saveEtag()` (no replacement needed — the stored entry carries its own ETag).
- Replace calls to `ResourceStorageInterface::deleteEtag()` with `invalidateTags()` using the URI tag.

### 2.2 Update custom `ResourceStorageInterface` implementations

`ResourceStorageInterface::saveDonut()` now returns `bool` instead of `void`:

```php
public function saveDonut(AbstractUri $uri, ResourceDonut $donut, int|null $ttl, array $headerKeys): bool
```

Custom implementations must also answer `hasEtag()` / `validatedEntry()` from the stored entries themselves rather than a separate ETag pool.

### 2.3 Migrate deprecated logging APIs (`SafeSemanticLogger`, `LogSinkInterface`, `Log\Session`)

The log modules now record with one logger per process and flush at shutdown via `BEAR\QueryRepository\Log\LogFlush`. The following classes are deprecated (kept in `src-deprecated/Log/` and no longer bound):

- `Log\LogSinkInterface`, `Log\SessionStoreInterface`, `Log\ConcurrentRuntimeInterface`
- `Log\SafeSemanticLogger`, `Log\Session`, `Log\ProcessSession`, `Log\HostRuntime`, `Log\ShutdownFlush`

What to change:

- **Standard PHP-FPM / CLI apps**: `DevQueryRepositoryLogModule` and `ProdQueryRepositoryLogModule` work without changes and flush automatically at shutdown.
- **Long-running runtimes (Swoole / RoadRunner)**: bind your own `SemanticLoggerInterface` annotated with `#[CacheLog]`, obtain `BEAR\QueryRepository\Log\LogFlush` from the injector, and call `$logFlush->flush($logger)` with your request logger at the end of each request.
- **Tests that bound `SafeSemanticLogger` for `#[CacheLog]`**: install `new ProdQueryRepositoryLogModule('php://memory')` (or bind your own `SemanticLoggerInterface` — note that when `RR_MODE` is set or inside a Swoole coroutine, `ProdQueryRepositoryLogModule` provides `NullSemanticLogger`, so bind a custom logger in those runtimes).
- **Custom observability harnesses / checks** (e.g., older `bear-observe` scripts): remove checks for `LogSinkInterface` and `#[EtagPool]`.

### 2.4 Namespace reorganization (`Interceptor\` and `Internal\`)

Public API classes and top-level modules keep their exact `BEAR\QueryRepository\*` FQCNs (top-level modules moved physically to `src/Module/` with unchanged namespace via PSR-4; CDN modules `FastlyModule` and `AkamaiModule` remain in `src/Cdn/` under `BEAR\QueryRepository\Cdn`).

- **AOP interceptors** moved to `BEAR\QueryRepository\Interceptor\*` (`CacheInterceptor`, `CommandInterceptor`, `HttpCacheInterceptor`, `DonutCacheInterceptor`, `DonutCacheableResponseInterceptor`). Update any test or reflection code asserting interceptor namespaces (e.g., `'BEAR\QueryRepository\Interceptor\\'`).
- **`@internal` classes** moved to `BEAR\QueryRepository\Internal\*`. Do not instantiate internal classes directly; inject the public interfaces (`QueryRepositoryInterface`, `DonutRepositoryInterface`, `ResourceStorageInterface`, `UriTagInterface`, `EtagSetterInterface`, etc.) instead.
- `MatchQueryInterface` is `@deprecated` (moved to `src-deprecated/`, kept for 1.x BC).

### 2.5 Stop calling `new` directly on DI-managed classes

`HttpCache` and `CliHttpCache` now take `ConditionalRequest`, and `UriTag` / `EtagSetter` require their dependencies. Take them from the Ray.Di injector instead of constructing them with `new`.

---

## 3. Behaviour Changes to Audit

Review these before deploying to production:

1. **Memcached under `ProdQueryRepositoryModule`**
   - `StorageMemcachedModule` now takes precedence over `ProdQueryRepositoryModule`'s local cache (previously, prod context could silently fall back to APCu/files).
   - It uses the **binary protocol**, and `CacheVersionModule` now isolates entries per version (version strings must not contain `{}()/\@:`).
   - Verify Memcached reachability, binary-protocol support, and memory capacity before deploy.
2. **Redis under `StorageRedisDsnModule` / `StorageRedisEnvModule`**
   - Connects **lazily** on first use (DI compilation no longer requires a live Redis; unreachable Redis logs `pool_error` instead of failing boot). Pass `['lazy' => false]` to restore eager connection.
   - Compresses values with **deflate** by default (`ext-zlib` required); pass `['enabled' => false]` in `$marshallingOptions` to disable.
   - Stores every key (including tags) with a finite TTL (`maxmemory-policy volatile-lru` or `allkeys-lru` recommended; no `prune()` needed).
3. **Write method interception & auto-purge**
   - Only HTTP write handlers (`onPost`, `onPut`, `onPatch`, `onDelete`, case-insensitive) are intercepted. `#[Purge]`, `#[Refresh]`, and `#[RefreshCache]` on non-write methods (such as `onPostProcess()`) are ignored — move them to the write handler.
   - Writes on non-cacheable resources now auto-purge their own URI key and must return a `ResourceObject` (returning anything else throws `ReturnValueIsNotResourceObjectException`). If the write's query lacks a required `onGet()` parameter, its own key is skipped and `purge_skipped` is logged.
4. **`#[NoHttpCache]` on all statuses**
   - `#[NoHttpCache]` now sets `Cache-Control: private, no-store, no-cache, must-revalidate` on any HTTP status (including redirects and 404s), not just 200.
5. **Donut & `#[DependsOn]` semantics**
   - `CacheDependencyInterface::depends()` called from inside a template render no longer tags the stored donut template — embed dependencies at the top level of the page body instead.
   - Under JSON/HAL renderers, `#[CacheableResponse]` / `#[DonutCache]` pages store their body, which must be serializable (no closures or unserializable objects).
   - `#[DependsOn]` on a row class (added in `1.20.0`) is no longer read — move the declaration to the list resource's `onGet()` with `key: ...` naming the top-level body key holding the rows; otherwise row writes will leave the list stale.
   - `#[DependsOn]` on `onGet()` resolves variables from the returned body first, falling back to method arguments, and supports exploded query variables (`{?id*}`).
6. **Semantic log schema changes**
   - `command` entries contain `method` and `annotations` only (`source` was removed).
   - `save_etag` log entries and `invalidate.etagPool` were removed.

---

## 4. Recommended Adoption of New 1.21 Features (Optional)

### 4.1 Environment-variable storage modules (replaces deprecated DSN/server modules)

`StorageRedisDsnModule` and `StorageMemcachedModule` are `@deprecated` because they compile credentials into DI bindings. Migrate to the runtime env-var modules (note: `Ray\Di\EnvProvider` reads from the process environment via `getenv()`, not `$_ENV`, so set variables in the process environment, e.g. via `putenv()` or server env):

```php
// Redis: reads getenv('REDIS_DSN') at runtime via Ray\Di\EnvProvider
$this->install(new StorageRedisEnvModule('REDIS_DSN'));

// Memcached: reads getenv('MEMCACHED_SERVERS') at runtime (e.g. "host1:11211,host2:11211")
$this->install(new StorageMemcachedEnvModule('MEMCACHED_SERVERS'));

// PDO (requires symfony/cache ^8.2): single-SELECT reads, physical tag deletion
// Reads getenv() for DSN/user/password. Schedule periodic prune() calls to reclaim orphaned cache_tags rows.
$this->install(new StoragePdoModule('CACHE_PDO_DSN', 'CACHE_PDO_USER', 'CACHE_PDO_PASS'));
```

Operational notes for the env-var storage modules:

- **Optional `$usernameEnv` / `$passwordEnv` in `StoragePdoModule`**: passing a non-null env var name makes `EnvProvider` require that variable at runtime (`EnvNotFound` if unset; not caught at compile time). Pass `null` when the DSN needs no separate user/password (e.g. SQLite or embedded credentials).
- **Compiled DI driver selection vs. runtime values**: credential values are read at runtime and never embedded in compiled scripts, but if your `ProdModule` branches on `getenv()` to choose between `StoragePdoModule` and `StorageRedisEnvModule`, that **module choice** is fixed at compile time (`var/tmp/`). Clear `var/tmp/` and recompile when switching storage drivers.
- **Unreachable store behaviour & PDO DDL**: `PdoTagAwareAdapter` creates `cache_items` / `cache_tags` lazily on first use (ensure the DB user has `CREATE TABLE` permission or pre-create them) and needs periodic `prune()`. When unreachable, `StoragePdoModule` degrades GETs (`cache_error` + `E_USER_WARNING`) and throws `CacheStoreException` on direct writes / `invalidateTags()`, whereas `StorageRedisEnvModule` logs `pool_error` and returns `false` on `invalidateTags()`.

### 4.2 Application-wide invalidation (`AppSurrogateKeyModule` + `#[PurgeAll]`)

Tag every stored entry and CDN `Surrogate-Key` with a single application key, and invalidate it declaratively on global-settings writes:

```php
// In AppModule / ProdModule (install before or after QueryRepositoryModule)
$this->install(new AppSurrogateKeyModule('my-app'));
```

```php
use BEAR\RepositoryModule\Annotation\PurgeAll;

#[PurgeAll]
public function onPut(string $siteName): static
{
    // ...
}
```

- Without `AppSurrogateKeyModule`, calling a `#[PurgeAll]` method throws `AppSurrogateKeyNotBound` before the write runs.
- Server-side cache invalidation runs automatically; CDN purging requires a bound `PurgerInterface` (e.g., `FastlyModule`), as the default `NullPurger` skips CDN calls.

### 4.3 Declarative collection & row-list invalidation

```php
// Row resource: auto-purges the collection URI whenever this row is written
#[Link(rel: 'collection', href: 'app://self/articles')]
public function onGet(int $id): static

// List resource: depends on every row's URI extracted from $this->body['articles']
#[DependsOn(uri: 'app://self/article?id={id}', key: 'articles')]
public function onGet(): static
```

- Note: `#[Link(rel: 'collection', ...)]` is also rendered in HAL `_links`; if your project runs link/ALPS audits over HAL responses, classify `rel="collection"` accordingly.

---

## 5. Verification Checklist

1. Clear compiled DI / AOP caches (`rm -rf var/tmp/*`).
2. Run static analysis (`composer sa` / Psalm / PHPStan) and fix any deprecation or internal-namespace references.
3. Run the full test suite, including compiled (`prod`) context tests.
4. Trigger two sequential GET requests in an observed context (`DevQueryRepositoryLogModule`) and verify `cache_miss` → `cache_hit` is flushed to disk.
