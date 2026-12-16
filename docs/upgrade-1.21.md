# Upgrading to BEAR.QueryRepository 1.21

This guide starts with what application developers adopt first in `1.21` — runtime-configured storage modules, declarative cache dependencies (`#[Embed]`, `#[Link(rel: 'collection')]`, `#[DependsOn]`), and `AppSurrogateKeyModule` + `#[PurgeAll]` — followed by behaviour changes and low-level migration details at the end.

## 1. Update Dependencies

```bash
composer require bear/query-repository:^1.21 --with-all-dependencies
```

Minimum requirements: PHP `^8.2`, `ext-zlib`, `ray/di ^2.25`, `bear/resource ^1.36`, `bear/sunday ^1.10`, `ray/compiler ^1.17` (for compiled apps), `symfony/cache ^6.4.12 || ^7.3 || ^8.0` (`^8.2` for `StoragePdoModule`).

<details>
<summary>Testing <code>1.x</code> before <code>1.21.0</code> is tagged</summary>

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

Use `1.x-dev` (not `dev-1.x`), then run `composer update bear/query-repository --with-all-dependencies`.

</details>

---

## 2. Configure Shared Storage via Environment Variables

`StorageRedisDsnModule` and `StorageMemcachedModule` are deprecated because they compile credentials into DI scripts. Override the default storage binding with one of the runtime env-var modules in your `ProdModule` (use `override()` whenever `QueryRepositoryModule` is already installed in the same module, since Ray.Di `install()` is first-wins):

```php
// Redis: reads getenv('REDIS_DSN') lazily at runtime
$this->override(new StorageRedisEnvModule('REDIS_DSN'));

// Memcached: reads getenv('MEMCACHED_SERVERS') at runtime (e.g. "host1:11211,host2:11211")
$this->override(new StorageMemcachedEnvModule('MEMCACHED_SERVERS'));

// PDO (requires symfony/cache ^8.2): single-SELECT reads, physical tag deletion
$this->override(new StoragePdoModule('CACHE_PDO_DSN', 'CACHE_PDO_USER', 'CACHE_PDO_PASS'));
```

Key points:

- **Process environment (`getenv()`)**: `Ray\Di\EnvProvider` reads via `getenv()`, not `$_ENV`. Set variables in the process environment (server env or `putenv()`).
- **`StoragePdoModule` credentials**: passing a non-null `$usernameEnv` / `$passwordEnv` makes `EnvProvider` require that variable at runtime (`EnvNotFound` if unset; not caught at compile time). Pass `null` when separate user/password env vars are not used (e.g. SQLite or embedded credentials).
- **Driver selection vs. credential values**: credential values are read at runtime and never embedded in compiled DI scripts. If your `ProdModule` branches on `getenv()` to pick between `StoragePdoModule` and `StorageRedisEnvModule`, that driver choice is fixed when DI is compiled — recompile when switching drivers.
- **PDO tables & pruning**: `PdoTagAwareAdapter` creates `cache_items` / `cache_tags` lazily on first use (ensure `CREATE TABLE` privileges or pre-create them) and needs a scheduled `prune()` job to reclaim expired rows and orphaned tag rows.

---

## 3. Declare Dependencies with the Three Attributes

The attributes below act on resource requests: a write invalidates what depends on a resource when it is a request to that resource, such as `PUT app://self/product?productCode=...`. When a domain service writes to the database itself, send the write through the resource, or declare `#[Purge]` on the write method that calls the service.

### 3.1 `#[Embed]` — child-to-parent dependency

An embedded child that runs while building a cached parent and returns a non-null body (or an `ETag` / `Surrogate-Key` header) automatically propagates its URI and group tags to the parent, even if the child itself has no cache attribute, so purging the child invalidates the parent. A 200 child with a `null` body and neither `ETag` nor `Surrogate-Key` is skipped (`dependency_skipped` in the cache log) and does not invalidate the parent:

```php
#[Cacheable(expirySecond: 30)]
class Product extends ResourceObject
{
    #[Embed(rel: 'stock', src: 'app://self/product/stock{?productCode}')]
    public function onGet(string $productCode): static
    {
        // Purging app://self/product/stock?productCode=... also invalidates this Product entry
        return $this;
    }
}
```

### 3.2 `#[Link(rel: 'collection', href: ...)]` — row write auto-purges its list

Place `#[Link(rel: 'collection', href: ...)]` on a resource's `onGet()`. Any write (`onPut`, `onPost`, `onPatch`, `onDelete`) on that resource automatically purges the collection URI and the query variants that differ only in defaulted `onGet()` arguments — no `#[Purge]` needed on each write method. A bare `href` does not purge variants keyed by a required `onGet()` parameter; include required parameters in the `href` template (e.g. `app://self/products{?tenantId}`) and supply them in the write request:

```php
class AdminProduct extends ResourceObject
{
    #[Link(rel: 'collection', href: 'app://self/products')]
    public function onGet(string $productCode): static
    {
        return $this;
    }

    public function onPut(string $productCode, string $productName): static
    {
        // Automatically purges app://self/products (and variants differing in default arguments)
        return $this;
    }
}
```

- A path-only `href` (e.g. `'/articles'`) inherits the resource's context scheme (`#[ContextScheme]`).
- A template variable is read from the top level of the write's response body first, then from the request. A write that moves a row to another list purges the list its body names; return the previous value in the body and add a `#[Purge]` for the list it left, e.g. `#[Purge(uri: 'app://self/products?tenantId={old_tenant_id}')]`.
- `#[Link(rel: 'collection', ...)]` also appears in HAL `_links`; if your project audits HAL links or ALPS profiles, classify `rel="collection"` accordingly.

### 3.3 `#[DependsOn(uri: ..., key: ...)]` — list depends on its rows

On a list resource's `onGet()`, point `key` at the top-level `$this->body` key holding the row list. Each row expands the URI template and adds that row's tag to the list entry, so purging a single row invalidates only the list entries that contain it:

```php
#[Cacheable(expiry: 'short')]
class Products extends ResourceObject
{
    #[DependsOn(uri: 'app://self/product?productCode={productCode}', key: 'products')]
    public function onGet(string|null $nameKeyword = null, int $limit = 500): static
    {
        $this->body = ['products' => $rows]; // each row has ['productCode' => ...]

        return $this;
    }
}
```

- **`1.20.0` row-class `#[DependsOn]` migration**: `#[DependsOn]` declared on a row class is no longer read — move it to the list resource's `onGet()` with `key: ...`, otherwise row writes will leave the list stale.
- `#[DependsOn]` is a method attribute on `onGet()`; it expands from `$this->body` first, falling back to `onGet()` arguments, and supports exploded query variables (`{?id*}`, `?id={ids*}`).

---

## 4. Application-Wide Invalidation (`AppSurrogateKeyModule` + `#[PurgeAll]`)

Tag every stored entry and CDN `Surrogate-Key` with a single application key, and purge the entire cache declaratively on global-settings writes (site settings, layouts, CSS/JS, tax rules, admin cache clear):

```php
// In AppModule or ProdModule (before or after QueryRepositoryModule)
$this->install(new AppSurrogateKeyModule('my-app'));
```

```php
use BEAR\RepositoryModule\Annotation\PurgeAll;

class BaseInfo extends ResourceObject
{
    #[PurgeAll]
    public function onPut(string $siteName): static
    {
        return $this;
    }
}
```

- Calling a `#[PurgeAll]` method without `AppSurrogateKeyModule` throws `AppSurrogateKeyNotBound` before the write runs.
- **First rollout**: entries stored *before* `AppSurrogateKeyModule` is deployed do not carry the application key and will survive `#[PurgeAll]` until they expire. On the initial deploy, clear the server cache (or bump `CacheVersionModule`) and clear the CDN cache; a version bump does not reach the CDN.
- Server-side invalidation runs automatically; CDN purging requires a bound `PurgerInterface` (e.g. `FastlyModule`), as the default `NullPurger` skips CDN calls.
- Make sure resources carrying `#[Cacheable]`, `#[CacheableResponse]`, `#[NoHttpCache]`, `#[Purge]`, `#[PurgeAll]`, or `#[DependsOn]` are **not `final`** so Ray.Aop can weave them.
- Never apply `#[Cacheable]` or `#[CacheableResponse]` to per-user, authenticated, or CSRF-bearing resources — mark those with `#[NoHttpCache]` instead.

---

## 5. Behaviour Changes to Check Before Deploy

1. **Memcached under `ProdQueryRepositoryModule`**: `StorageMemcachedModule` now takes precedence over local cache (APCu/files), uses the **binary protocol**, and isolates versions via `CacheVersionModule` (no `{}()/\@:`). Verify reachability, binary protocol support, and memory capacity before deploy.
2. **Redis (`StorageRedisDsnModule` / `StorageRedisEnvModule`)**: connects lazily on first use (no Redis needed at compile time; pass `['lazy' => false]` for eager connection), compresses values with deflate by default (`['enabled' => false]` to disable), and sets a finite TTL on every key (`maxmemory-policy volatile-lru` or `allkeys-lru` recommended).
3. **Unreachable store behaviour**: `StoragePdoModule` degrades GETs (`cache_error` + `E_USER_WARNING`) and throws `CacheStoreException` on direct writes / `invalidateTags()`; `StorageRedisEnvModule` logs `pool_error` and returns `false` on `invalidateTags()`.
4. **Write-method-only interception & auto-purge**: `#[Purge]`, `#[Refresh]`, and `#[RefreshCache]` act only on HTTP write handlers (`onPost`, `onPut`, `onPatch`, `onDelete`, case-insensitive) — not `onPostProcess()` etc. Writes on non-cacheable resources auto-purge their own URI key and must return a `ResourceObject` (missing required `onGet()` params log `purge_skipped`).
5. **`#[NoHttpCache]` on all statuses**: now sets `Cache-Control: private, no-store, no-cache, must-revalidate` on redirects and 404s as well as 200s (exceptions thrown before a response is built remain handled by your error handler).
6. **Donut & JSON/HAL pages**: `CacheDependencyInterface::depends()` called inside a template render no longer tags the stored donut template (embed at top level of the body instead). JSON/HAL `#[CacheableResponse]` / `#[DonutCache]` pages store their body, which must be serializable.
7. **Semantic log schema changes**: `command` dropped `source` (keeps `method` and `annotations`); `save_etag` and `invalidate.etagPool` were removed.
8. **Transitive `#[DependsOn]` and `no-store`**: an entry also carries the tags of what its dependencies depend on, including a resource read through `#[ResourceParam]`, so a write to any of them invalidates it. When that cannot be read, as with a dependency whose `onGet()` takes a web context parameter such as `#[CookieParam]`, the response is sent with `Cache-Control: no-store` and is not stored. Check the `Cache-Control` of the pages you expect to be cached.
9. **Required parameters in URI templates**: a `#[DependsOn]`, `#[Purge]`, or `#[Refresh]` template that lacks a required `onGet()` parameter of the resource it names throws `TemplateLacksRequiredParameter` when the declaration is first read: for `#[DependsOn]`, on a GET of the resource that declares it; for `#[Purge]`/`#[Refresh]`, before the write runs. A class parameter without a default and a required field of an `#[Input]` object count as required. A template whose keys come with each request, such as `{?id*}` or `{+path}`, and a template whose path variable picks the resource, such as `app://self/{target}`, are not checked. Add the missing parameter to the template.

---

## 6. Low-Level & Internal Compatibility Details

Most applications do not touch these; check only if you customize storage, logging, or reflection tests.

<details>
<summary>ETag pool removal, custom <code>ResourceStorageInterface</code>, deprecated log APIs, and internal namespaces</summary>

- **Deprecated ETag pool**: stored entries now hold their own ETag. Remove `StorageMemcachedEtagModule`, custom `#[EtagPool]` bindings, and `ResourceStorageInterface::saveEtag()` calls (no replacement needed). Replace `deleteEtag()` calls with `invalidateTags()` using the URI tag.
- **Custom `ResourceStorageInterface` implementations**: `saveDonut()` must now return `bool` (was `void`), and `hasEtag()` / `validatedEntry()` must answer from the stored entries themselves.
- **Deprecated logging APIs (`SafeSemanticLogger`, `LogSinkInterface`, `Log\Session`)**: log modules now record with one logger per process and flush via `BEAR\QueryRepository\Log\LogFlush`.
  - PHP-FPM / CLI: `DevQueryRepositoryLogModule` / `ProdQueryRepositoryLogModule` flush automatically at shutdown.
  - Swoole / RoadRunner: bind your own `SemanticLoggerInterface` (`#[CacheLog]`), obtain `LogFlush` from the injector, and call `$logFlush->flush($logger)` at the end of each request.
  - Tests replacing `SafeSemanticLogger`: install `new ProdQueryRepositoryLogModule('php://memory')` (or bind a custom `SemanticLoggerInterface`; when `RR_MODE` is set or inside a Swoole coroutine, `ProdQueryRepositoryLogModule` provides `NullSemanticLogger`, so bind a custom logger there).
  - Older observability harnesses checking `LogSinkInterface` / `#[EtagPool]`: switch to `LogFlush` and remove `EtagPool` checks.
- **Namespace reorganization**: public API classes and top-level modules keep their `BEAR\QueryRepository\*` FQCNs (top-level modules live in `src/Module/` with unchanged namespace; `FastlyModule` and `AkamaiModule` remain in `BEAR\QueryRepository\Cdn`). AOP interceptors moved to `BEAR\QueryRepository\Interceptor\*` (update reflection tests using `'BEAR\QueryRepository\Interceptor\\'`), `@internal` classes moved to `BEAR\QueryRepository\Internal\*`, and `MatchQueryInterface` is deprecated in `src-deprecated/` (1.x BC retained).
- **Direct `new` calls**: obtain `HttpCache`, `CliHttpCache`, `UriTag`, and `EtagSetter` from the injector rather than calling `new` directly.

</details>
