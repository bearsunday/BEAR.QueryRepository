# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Added
- `RequestStateInterface` holds what the package keeps while it serves one request. A host that serves several requests at once in one process, such as a Swoole coroutine server, binds its own implementation.

### Fixed
- A host that binds `RequestStateInterface` keeps the dependencies `#[DependsOn]` reads apart for requests served at the same time in one process; sharing them left a parent stored after a write to its dependency. PHP-FPM is not affected.

## [1.22.0] - 2026-12-17

### Changed
- Requires PHP 8.3 or later.
- Requires `koriym/semantic-logger` 0.12 (`^0.12`); custom loggers opt into manual-call scope rooting with `Koriym\SemanticLogger\TopLevelAwareInterface`. `Log\TopLevelAwareInterface` extends it and is deprecated, so a logger implementing it works as before. `LogJson::$records` is private in 0.12; a custom `RetentionPolicyInterface` or `LogWriterInterface` reads `isEmpty()` or `toArray()`.
- **Behaviour change**: a `#[Purge]` or `#[Refresh]` variable in `{x}` or `{+x}` that has no value in the body or the request throws `PurgeNotExpandable` after the write and the other purges, where it expanded to an empty string. Set the value in the body, or write the parameter as `{?key}`, which is left out of the URI without a value.

## [1.21.0] - 2026-12-17

### Added
- `#[PurgeAll]` on a write method invalidates the application key of `AppSurrogateKeyModule` after a response below 400 on the server, and is recorded in the `command` log scope. The CDN purge needs a bound `PurgerInterface`, such as the one from `FastlyModule`; the default `NullPurger` skips it. Without `AppSurrogateKeyModule` the write throws `AppSurrogateKeyNotBound` before it runs.
- `StoragePdoModule($dsnEnv, $usernameEnv, $passwordEnv, $options, $defaultLifetime, $marshallingOptions)` backed by Symfony 8.2's `PdoTagAwareAdapter`: reads are a single primary-key `SELECT`, invalidations physically delete rows via `cache_tags`, credentials are read from environment variables at runtime via `Ray\Di\EnvProvider`, and `$defaultLifetime` defaults to 8,640,000 seconds (100 days; pass `0` explicitly for no expiry). Schedule periodic `prune()` calls to reclaim orphaned `cache_tags` rows. An unreachable PDO store degrades cached GETs and throws `CacheStoreException` on direct writes.
- `StorageRedisEnvModule($dsnEnv, $options, $defaultLifetime, $marshallingOptions)`: same Redis pool setup as `StorageRedisDsnModule`, but resolves the DSN from an environment variable at runtime via `Ray\Di\EnvProvider` so credentials are never compiled into DI bindings. Unlike `StoragePdoModule`, `$defaultLifetime` `0` or below still uses 8,640,000 seconds so every Redis key stays evictable.
- `StorageMemcachedEnvModule($serversEnv)`: same Memcached pool setup as `StorageMemcachedModule`, resolving the server list from an environment variable at runtime via `Ray\Di\EnvProvider`.
- `#[Link(rel: 'collection', href: ...)]` on a row's `onGet()` names the list it belongs to: a write to the row purges the list's URI and the variants that differ only in default-valued parameters, so the list needs no `#[DependsOn]` for its rows. A path-only href (`/posts`) takes the context scheme (`#[ContextScheme]`).
- The `purge_skipped` log entry (fields `uri`, the write's URI without its query, and `reason`, `unmatched_query`), recorded when a write on a resource without a cache attribute cannot address its own key because its query lacks a required `onGet()` parameter.
- `AppSurrogateKeyModule($key)` adds the key to every entry this package stores and, as the first key, to the `Surrogate-Key` of each response it stores or writes as a donut, so invalidating the key on the server and at the CDN clears the whole application; a CDN that ignores the keys past a length limit (Fastly: 16,384 bytes) still reads it. Install it before or after `QueryRepositoryModule`.
- `#[DependsOn(uri: ..., key: ...)]`: `key` names the rows in the body `onGet()` returns, so `#[DependsOn(uri: 'app://self/article?id={id}', key: 'articles')]` with `$this->body['articles'] = [['id' => 1, ...], ['id' => 2, ...]]` depends on `?id=1` and `?id=2`; a row that lacks the variable is skipped, an empty list names no URI, a variable no row holds is read from the body's top level, then from the arguments, and rows that hold none of the template's variables throw `DependsOnNotExpandable`. A body or row list that can be read only once, such as a `Generator`, is left in the body as an `ArrayIterator` with every row, under the keys it yielded unless a key repeats, as with `yield from`, which leaves a list.
- A response sent with `no-store` because what a `#[DependsOn]`, `#[ResourceParam]` or `#[Embed]` target depends on cannot be read records `dependency_not_read` with that target and the reason, such as the class and message of the exception raised while creating it. `KeepMutationsAndFailures` keeps it.

### Changed
- Reorganized `src/` so public API types remain at the top level, top-level public `*Module` classes live in `src/Module/` (keeping the `BEAR\QueryRepository` namespace via PSR-4 for full BC; CDN modules `FastlyModule` and `AkamaiModule` remain in `src/Cdn/` under `BEAR\QueryRepository\Cdn`), `@internal` AOP interceptors moved to `BEAR\QueryRepository\Interceptor\*`, and `@internal` implementation classes moved to `BEAR\QueryRepository\Internal\*`.
- Requires `ray/di` 2.25 or later (`EnvProvider`).
- When `save()` returns `false` or throws on a native tag-aware adapter (such as `PdoTagAwareAdapter`), `ResourceStorage` attempts `deleteItem()` so a partial write does not leave an untagged entry behind.
- `ResourceDonut`, `ResourceBodyEvaluator` and `RefreshAnnotatedCommand` are `@internal`: depend on the interfaces they implement and the modules that bind them. `RefreshAnnotatedCommand`'s constructor and `ResourceDonut::create()`/`refresh()` take new arguments, so code that builds them with `new` has to take them from the injector instead.
- `ResourceStorageInterface::saveDonut()` now returns `bool` (whether the template entry was saved) instead of `void`; custom `ResourceStorageInterface` implementations must return `bool`.
- `HttpCache` and `CliHttpCache` take only the `ConditionalRequest` they answer with, and `UriTag`, `EtagSetter` and `Log\Session` require their dependency. Code that builds them with `new` has to pass it, or take them from the injector.
- `#[Cacheable]`'s `expirySecond` is documented as `non-negative-int`, so PHPStan and Psalm report a negative literal; a negative value is stored as no lifetime.
- The classes in `src-deprecated/` and `src-annotation-deprecated/` are kept as they were in 1.20.2 and are no longer maintained; `StorageRedisCacheProvider`, `StorageMemcachedCacheProvider`, `NamespacedCacheProvider` and `ResourceStorageCacheableTrait` no longer work, as the qualifiers and classes they use are removed. `RepositoryLoggerInterface` is still bound to `RepositoryLogger` and receives no cache event; read the log from `SemanticLoggerInterface` with `#[CacheLog]`.
- **Behaviour change**: the log modules record with one logger per process and flush it at shutdown with the new `Log\LogFlush`, so bindings of `Log\LogSinkInterface`, `Log\SessionStoreInterface` and `Log\ConcurrentRuntimeInterface` are no longer read. Those interfaces, `Log\ShutdownFlush`, `Log\HostRuntime`, `Log\ProcessSession`, `Log\Session`, `Log\SafeSemanticLogger` and their providers are deprecated, kept in `src-deprecated/Log/` and no longer bound; a host that keeps its process across requests binds its own `SemanticLoggerInterface` with `#[CacheLog]`, takes `LogFlush` from the injector and calls `flush()` at the end of each request. In tests that need an active `#[CacheLog]` binding without disk I/O, install `new ProdQueryRepositoryLogModule('php://memory')` or bind a custom `SemanticLoggerInterface` (note: when `RR_MODE` is set or a Swoole coroutine is active, `ProdQueryRepositoryLogModule` provides `NullSemanticLogger`, so bind a custom `SemanticLoggerInterface` in those environments).
- A compiled application needs `ray/compiler` 1.17 or later; the package conflicts with earlier versions.
- Requires `bear/resource` 1.36 or later: a donut hole's links are carried in its `toUri()` fragment.
- `ServerContextInterface` extends BEAR.Sunday's `ServerContextInterface`. Requires `bear/sunday` 1.10 or later.
- **Behaviour change**: on a `#[CacheableResponse]` or `#[DonutCache]` page, `CacheDependencyInterface::depends()` called from a template while it renders no longer tags the stored template (as before 1.20.0), so purging that child leaves the page's old content in the template. Embed such a part at the top level of the page body instead, with `#[Embed]` or an interceptor that puts the request there.
- **Behaviour change**: an embedded child that ran with a body is a dependency of its parent even without a cache attribute, an ETag or a `Surrogate-Key`: its URI tag and group tag go into the parent's stored tags and `Surrogate-Key`, so a write to it invalidates the parent. A hole on a `#[CacheableResponse]`/`#[DonutCache]` page still has no body when the page is stored and does not reach the stored template.
- **Behaviour change**: a write (`onPut`/`onPost`/`onPatch`/`onDelete`) on a resource with neither `#[Cacheable]` nor `#[CacheableResponse]` invalidates its own key, as `#[Purge]` of itself would, together with what its `#[Purge]`/`#[Refresh]` name; a write method marked `#[CacheableResponse]` or `#[RefreshCache]` leaves its own key to the refresh that attribute makes. A write whose query lacks a parameter its `onGet()` requires, other than one `#[ResourceParam]` binds, skips its own key and logs `purge_skipped`. Its own key is that of the URI the write was sent to. Such a write must return a resource object; one that returns another value now throws `ReturnValueIsNotResourceObjectException` after it has run.
- **Behaviour change**: a write is intercepted only on the handler BEAR.Resource dispatches to, `onPut`, `onPost`, `onPatch` or `onDelete` in any letter case; a method that only begins with one of those names, such as `onPostProcess()`, is no longer intercepted as a write. A POST handler spelled in another case, such as `onPOST()`, whose query lacks a parameter its `onGet()` requires skips the refresh and logs `cache_error`, as `onPost()` does.
- **Behaviour change**: `#[DependsOn]` on `onGet()` expands its template from the body `onGet()` returns, as `#[Link]` expands its href, and from the arguments only for a variable the body lacks; a variable that is both a body key and an `onGet()` parameter now expands from the body, unless the body holds a value there that cannot expand, such as an array or an object that is not `Stringable`, which leaves it to the argument as before. A list given to an exploded query variable (`{?id*}`, `?id={ids*}`) names one URI per element, as `#[Purge]` does, so a list put in the body as `['id' => [1, 2, 3, 5]]` depends on `?id=1`, `?id=2`, `?id=3` and `?id=5`.
- **Behaviour change**: `#[DependsOn]` is transitive: an entry also carries the tags of what its dependencies depend on, so a write to any of them invalidates it. A dependency that is not stored is run when its `#[DependsOn]` needs its body to name a URI, and an exception it throws fails the GET that stores the entry; a `CacheStoreException` degrades it, so the response is served and not stored.
- **Behaviour change**: what a resource read through `#[ResourceParam]` depends on is carried too. When what a dependency depends on cannot be read, such as a `_self` `#[Embed]` whose `src` uses a `#[ResourceParam]` value, a dependency whose `onGet()` takes a web context parameter such as `#[CookieParam]`, or a dependency whose constructor throws, such as one that needs a signed-in user, the response is sent with `Cache-Control: no-store` and is not stored.
- **Behaviour change**: every write runs in one order: its own key and each URI its `#[Purge]`/`#[Refresh]` name are purged, each once, then its own URI is read again where its GET is stored, then each `#[Refresh]` URI is read. A stored resource whose write names itself with `#[Purge]` keeps the entry that read rebuilt.
- **Behaviour change**: `#[Purge]`, `#[Refresh]` and `#[RefreshCache]` act only on `onPost()`, `onPut()`, `onPatch()` and `onDelete()`. Move one declared on another method to the write method.
- **Behaviour change**: when the GET that rebuilds a stored write's entry makes a write whose query cannot address its own key, a POST logs `cache_error` and answers, and a PUT, PATCH or DELETE throws `UnmatchedQuery` after every purge has run.
- **Behaviour change**: a write opens one `command` log scope, whose entry carries `method` and `annotations` only; a reader of the log that reads `source` has to drop it.
- **Behaviour change**: `#[NoHttpCache]` sets `Cache-Control: private, no-store, no-cache, must-revalidate` on a response of any status, so a CDN does not store a redirect or a 404 it answers; it was set on a 200 only. `#[HttpCache]` still sets a 200 only.
- **Behaviour change**: `StorageRedisDsnModule` compresses stored values with deflate when `$marshallingOptions` is empty; pass `['enabled' => false]` to store them uncompressed. The package now requires `ext-zlib`.
- **Behaviour change**: `StorageRedisDsnModule` connects to Redis on first use, so building the application, as a compile does, needs no Redis, and a store that is down is logged as `pool_error` per request instead of failing the boot. Pass `['lazy' => false]` to connect when the pool is built. The package now requires `symfony/cache` 6.4.12 or later: earlier lazy connections fail to load with ext-redis 6.3.
- **Behaviour change**: `StorageRedisDsnModule` saves every key, tags included, with a lifetime, on a `TagAwareAdapter` over a `RedisAdapter`: Redis frees each key by expiry or eviction, no `prune()` is needed, and reading an entry takes two round trips to Redis. Set `maxmemory` with `maxmemory-policy volatile-lru` or `allkeys-lru`.
- **Behaviour change**: binding `AdapterInterface`-`ResourceObjectPool`, in a test context for example, no longer replaces the Memcached store of `StorageMemcachedModule`; bind `TagAwareAdapterInterface`-`ResourceObjectPool` instead.
- **Behaviour change**: a `#[DependsOn]` template that lacks a required `onGet()` parameter of the resource it names throws `TemplateLacksRequiredParameter` when the declaration is first read; a `#[Purge]` or `#[Refresh]` template also throws it when it lacks a class parameter without a default or a required `#[Input]` field. Add the parameter to the template.

### Deprecated
- `StorageRedisDsnModule`: use `StorageRedisEnvModule` so DSN credentials are read from the environment at runtime instead of being bound with `toInstance()`.
- `StorageMemcachedModule`: use `StorageMemcachedEnvModule` so server addresses are read from the environment at runtime instead of being bound with `toInstance()`.
- `ResourceStorageInterface::hasEtag()`: call `validatedEntry()`. A storage of your own still has to implement it.
- `#[EtagPool]`: nothing reads the qualifier. Remove a binding of your own.
- `MatchQueryInterface`: internal query matching is not a public extension point; moved to `src-deprecated/` with its FQCN and DI binding retained for 1.x BC.

### Removed
- The deprecated `HttpCacheInject`, `StorageMemcachedEtagModule`, the qualifiers `#[CacheEngine]`, `#[Memcache]` and `#[Redis]`, and the exceptions `RedisConnectionException` and `ResourceStorageUnserializeException`. Use constructor injection and `StorageMemcachedModule`.
- `ResourceStorageInterface::saveEtag()` and `deleteEtag()`, and `ScopedValidatorInterface`: a storage answers a conditional request with `validatedEntry()`, which a storage of your own must now implement. Purge with `invalidateTags()`.
- The binding of `#[EtagPool]`, `#[KnownTagTtl]`, and `Cacheable::$update`, which nothing read. Remove an `update:` argument of your own.
- `DonutRepositoryInterface::purge()`: call `QueryRepositoryInterface::purge()`.
- `DependencySkippedContext::NO_ETAG_OR_SURROGATE_KEY` and the `dependency_skipped` schema value `no_etag_or_surrogate_key`, which nothing emits.
- `#[DependsOn]` on a row class, added in 1.20.0: declare it on `onGet()` with `key` naming the top-level body key that holds the rows; rows nested deeper are not read. A declaration left on a class is not read; PHPStan and Psalm report it.
- `UnsupportedLogStream`: `ProdQueryRepositoryLogModule` opens the stream it is given, so a target other than a path or `php://stdout`/`php://stderr`/`php://output` is no longer refused. Only a plain path gets its directory created and its file restricted to 0600.
- `SurrogateKeys`, which only the donut write used; nothing replaces it outside the package.
- `CommandInterface` and the `#[Commands]` binding of the commands a write runs, with `CommandsProvider`: a write runs the package's own purge and refresh. Move a command of your own into the write method or an interceptor of your own.
- The `BaseUriTagInterface` binding: the group tag of an entry is always the one a purge of its bare URI reaches.

### Fixed
- `#[HttpCache]` and `#[NoHttpCache]` on a resource class that inherits `onGet()` from a parent class now apply.
- Direct top-level `DonutRepositoryInterface::putStatic()` and `putDonut()` calls now close their `manual_store` scope with `failed` when the response is unstorable or when saving the view or template is refused by the pool; they previously closed with `stored`.
- `DonutRendererInterface` is now resolved per donut write from DI, so the default transient binding creates a fresh renderer per write instead of retaining rendered hole views across requests in long-running processes; a singleton or `toInstance()` binding remains shared as configured.
- A resource stored by `#[Cacheable]`, `#[CacheableResponse]` or `#[DonutCache]` that declares `private` or `no-store`, with `#[HttpCache(isPrivate: true)]`, `#[HttpCache(noStore: true)]` or `#[NoHttpCache]`, throws `UnstorableDeclaration` and stores nothing; it was stored in the shared pool, served to every visitor, and given a CDN lifetime. Remove the cache attribute or the declaration.
- A `#[Cacheable(expiryAt: ...)]` response whose time has already passed is not stored and answers `Cache-Control: no-store`, logging `put_skipped` with the reason `expired`; it was stored without expiry and served until a write invalidated it.
- A conditional request whose ETag, set by an `EtagSetterInterface` of your own, holds a character PSR-6 reserves in a cache key, such as the `/` of base64, is answered with 304; it was answered in full.
- A `#[Cacheable]` write that changed its own `$this->uri` purged the changed URI and left the entry of the URI it was sent to stale. It purges and reads again the URI it was sent to.
- A page stored by `DonutRepositoryInterface::putStatic()` with an `$sMaxAge` gave browsers that lifetime as `max-age` on a cache hit and after a refresh, so a browser kept the page as long as the CDN did, out of reach of a purge. It now gets `max-age=0` and revalidates, unless its `Cache-Control` already has a `max-age`.
- A page that declares `#[HttpCache]` and calls `putStatic()` in its own `onGet()` is stored with the declared `Cache-Control`, so a cache hit and a recomposed page carry it too. Declare `Cache-Control` with the attribute rather than setting the header.
- A `#[Cacheable]` resource or a stored page that declares `#[HttpCache]` with only `etag` sent a `Cache-Control` that began with a comma, such as `, max-age=0`; the comma is gone.
- The `Cache-Control` a resource declares with `#[HttpCache]` or `#[NoHttpCache]` replaces one the resource set itself under another casing, such as `cache-control`; both were sent.
- A `#[Cacheable]` page that embeds a `#[CacheableResponse]` or `#[DonutCache]` page which itself embeds a resource is now stored; since 1.17.0 the GET failed with `AbstractRequest::__serialize not supported`, and before that the page was silently not stored. The page carries the tags of the part and of the resource the part embeds, so purging either drops the page.
- A write to a `#[Cacheable]` resource whose `onGet()` reads an argument through `#[ResourceParam]` no longer fails with `UnmatchedQuery` when its query lacks that argument, which is not in the URI a GET is stored under; its entry is purged and read again.
- A POST that cannot address its own key no longer writes the values it was sent into the cache log: `cache_error` records its URI without the query, and the `UnmatchedQuery` message names the missing `onGet()` parameter instead of quoting the query.
- A write whose query carries `null` for an `onGet()` parameter that allows null now addresses its own key, as BEAR.Resource binds that parameter; the key was taken as missing, so the write threw `UnmatchedQuery` or skipped its own key.
- A PUT, PATCH or DELETE handler with both `#[RefreshCache]` and `#[Purge]`/`#[Refresh]`, on a class that is neither `#[Cacheable]` nor `#[CacheableResponse]`, whose query lacks a parameter its `onGet()` requires now throws `UnmatchedQuery` before the URIs it names are purged, as on a `#[CacheableResponse]` class.
- A write whose purge fails, such as a CDN purge, still runs its other purges and its reads of its own URI and its `#[Refresh]` URIs, then throws the first failure as `CacheStoreException`; it stopped at the first failure and left the other entries stale in the local pool. To report such a write as done while the CDN is down, bind a `PurgerInterface` of your own that records the failure instead of throwing.
- `StorageMemcachedModule` keeps the entries of each `CacheVersionModule` version apart, so a deploy with a new version no longer serves the entries the previous one stored. The version must not contain any of `{}()/\@:`.
- `StorageMemcachedModule` serves the resources it stored in earlier requests; they all missed. It talks to Memcached over the binary protocol, so the server and any proxy in front of it must accept that protocol.
- `StorageMemcachedModule` stores resources in Memcached under `ProdQueryRepositoryModule`, which BEAR.Package's `prod` context installs; unless the module was overridden in the application's prod module, they went to the local cache (APCu or files) of each server. Before upgrading, check that each server can reach Memcached and that Memcached has room for these resources.
- `pool_error` names the key of every failed read the adapter reports, several keys joined by `, `, with control characters percent-encoded.
- On a concurrent runtime (RoadRunner, a Swoole coroutine) the log modules record nothing; a second logger and one restored from a compiled application recorded sessions that nothing flushed.
- `ResourceDonut::create()` puts the embedded requests back in `$ro->body` once a `#[CacheableResponse]` or `#[DonutCache]` page is rendered; a page stored as a template kept the internal `DonutRequest` wrappers there, which hid its holes from a later `putStatic()`/`putDonut()` of that page.
- A direct `ResourceStorage::invalidateTags()` opens its `manual_invalidate` scope before it invalidates the pool and purges the CDN: a `pool_error` logged meanwhile is inside the scope that names the tags, and a pool that throws closes it as `failed`.
- A write whose resource holds `$code` as a string, such as `'500'`, closes its `command` scope with the integer code; it threw a `TypeError`.
- A write to a stored resource whose `onGet()` takes an `#[Input]` object reads the GET query from that object's `#[Input]` fields, so the write replaces the stored entry; it threw `UnmatchedQuery`.

## [1.20.2] - 2026-11-13

### Changed
- Requires `koriym/semantic-logger` 0.11.1 or later: the demos render their logs with `RenderConfig`'s `schemaDir`, which needs that version.
- Requires `bear/resource` 1.34.2 or later: a `#[ResourceParam]` source is tracked as 1.27 binds it, a cache hit is rendered as HAL the way 1.32 renders an embedded request, and 1.34.2 renders HAL without rewriting the body the page stores.
- **Behaviour change**: the ETag of a stored response is `"<locator>.<hash>"`, where the locator is made from the URI. An ETag issued by an earlier version is not answered `304`, so each client revalidates once with a `200`.
- **Behaviour change**: storing a response invalidates its URI tag and purges it at the CDN only when it replaces a stored entry. A GET that misses stores where nothing is stored, so it no longer purges the CDN, drops the entries that embed the resource, or records `pre_write_cleanup` and `invalidate`; a write or a purge does, as before.
- **Behaviour change**: the ETag of a `#[Cacheable]` value follows the string its renderer produces, and a miss renders the response when it stores the entry, so the response already holds its `view`. A body changed after that GET returns is not in the response.
- **Behaviour change**: a `#[DependsOn]` on `onGet()` whose template uses a parameter bound by `#[ResourceParam]` now fails the GET with `DependsOnNotExpandable`. Tag that dependency by hand with `UriTagInterface`.
- **Behaviour change**: `#[Refresh]` stores only what the GET it makes stores. A destination that declares no cache is no longer stored, and a store that throws on the write is reported as a warning, as on any GET, instead of failing the command.
- **Behaviour change**: under a renderer that encodes the body as JSON, such as the JSON and HAL renderers, a `#[CacheableResponse]` or `#[DonutCache]` page is stored as its body, so a body that does not serialize fails the request, as a `#[Cacheable]` body does; it was answered from the stored view. Keep closures, connections and requests nested in an array out of such a body.

### Deprecated
- `StorageMemcachedEtagModule` and `ResourceStorageInterface::saveEtag()`: the stored entry holds its own ETag, so the ETag pool is no longer read or written. Remove the module and the calls; an `EtagPool` binding of your own is no longer used.
- `ResourceStorageInterface::deleteEtag()`: call `invalidateTags()` with the URI's tag instead. The library no longer calls it or `saveEtag()`, so a `ResourceStorageInterface` implementation of your own has to answer `hasEtag()` from the entries it saves.

### Removed
- The `save_etag` log entry with its schema `save_etag.json`, and the `etagPool` field of `invalidate`.

### Fixed
- A `#[Cacheable]` entry that embeds a child keeps its ETag when the child is rebuilt with the same content (#287). The ETag of each such entry changes once, the first time the entry is rebuilt after the upgrade; a client revalidating with the old one gets a `200` that time.
- `isNotModified()`/`isNotModifiedFor()` no longer answer `304` for the ETag of an entry a later write replaced, left behind when an invalidation failed in the ETag pool alone; the ETag must now be the one the stored entry carries.
- Responses of one URI stored for different `X_VARY` values no longer drop each other on a miss. The key also holds the name of each varying value, so a request with `X_LANG=x` and one with `X_DEVICE=x` no longer share an entry.
- A `304` from `HttpCache::transfer()`/`CliHttpCache::transfer()` now carries the `ETag`, `Cache-Control`, `Vary` and the other headers a `304` repeats, taken from the stored entry, and no longer PHP's default `Content-Type`. With a `ResourceStorageInterface` implementation of your own it carries none of them.
- A stored resource whose `onGet()` takes an argument through `#[ResourceParam]` is now invalidated when the resource that argument was read from is, as with an `#[Embed]` child; it used to keep the value it was stored with. Nothing needs to change in the application.
- Under a HAL renderer, a cache hit of a `#[Cacheable]` resource keeps `_embedded` and the embedded children's `_links`; it answered the same ETag without them.
- `#[Refresh]` no longer stores an error the destination answers, and no longer breaks a `#[DonutCache]` page it names.
- A page that embeds a resource through resources that are not cached now takes that resource's tags: a write to it, or to a URI declared below it, invalidates the page. The page's `Surrogate-Key` grows by those tags.
- A child embedded in a `#[Cacheable]` resource whose `onGet()` throws now fails the GET with that exception; it ended the script with a fatal error.
- Under a renderer that encodes the body as JSON, such as the JSON and HAL renderers, a `#[CacheableResponse]` or `#[DonutCache]` page shows its embedded resources as it does without the attribute and takes their tags; each was rendered as `{}`.
- On a `#[CacheableResponse]` or `#[DonutCache]` page, an embedded request that follows a link (`linkSelf()`, `linkNew()`, `linkCrawl()`) shows the linked resource on a hit as it does on the miss; a hit read it without its links.
- A cache hit of a `#[CacheableResponse]` or `#[DonutCache]` page that fails while answering the page again, or while storing it again, now runs the page on the resource as it came in; a failure in rebuilding an embedded request or in storing the rebuilt view could fail the request or run `onGet()` on the stored body.
- A `#[CacheableResponse]` or `#[DonutCache]` page whose embedded resource is not cached but embeds a cached one is invalidated when that cached resource is; when the embedded resource's class gave it a body before it ran, the page kept the old content.

## [1.20.1] - 2026-11-11

### Fixed
- A write now invalidates a `#[Cacheable]`/`#[CacheableResponse]` entry a GET stored with an `onGet()` parameter's snake_case query key (`?user_id=1` for `$userId`), not only the parameter's own spelling (`?userId=1`); it was left stale. A GET that mixes both spellings across its required keys (`?userId=1&post_id=2`) is still not reached (#275).
- `isNotModified()`/`isNotModifiedFor()` no longer answer `304` for an ETag whose entry a pre-write cleanup failure, a write-time race, or a shorter entry TTL already dropped from the pool; both now confirm the entry before trusting the ETag (#266). An ETag with no entry in the resource pool (a `NullAdapter` resource pool beside a real ETag pool, or `saveEtag()` called without a saved entry) is no longer answered `304` either.
- `#[DependsOn]` on a row class no longer raises PHP 8.5's `SplObjectStorage::contains()`/`attach()` deprecations.

## [1.20.0] - 2026-11-11

### Added
- `#[DependsOn(uri: ...)]` tags a stored resource with the URI it names, expanded from the `onGet()` arguments when on `onGet()` or from the public properties of each instance in the body when on a row class, so invalidating that URI also invalidates the resource and every page that embeds it. Tag array rows with `UriTagInterface::fromAssoc()`; a declaration that cannot expand fails the GET with `BEAR\QueryRepository\Exception\DependsOnNotExpandable`.
- The log sink passes each flushed session to every `LogWriterInterface` an application adds with `MultiBinder::newInstance($this, LogWriterInterface::class)->addBinding()`. Bind the added class as well (ray-di/Ray.Compiler#148).
- The context schemas mark the values that differ on every run (`durationMs` of `cache_hit`, `cache_miss` and `invalidate`; the `etag` of `save_etag`) with `"x-volatile": true`, so `stree --snapshot --schema-dir=docs/schemas/context` renders them as `[volatile]` (semantic-logger 0.11.1 or later).

### Changed
- Requires `ray/di` 2.23 or later.
- **Behaviour change**: a `#[Cacheable]` body that does not serialize fails the request in every environment (`cache_error{operation: write}`), unless the response sets `Cache-Control: no-store` or `private` itself and so is not stored; a write whose refresh builds such a body fails after the write has run, and a `#[CacheableResponse]` page under the deprecated `MobileEtagModule` fails the same way. Request each `#[Cacheable]` resource once in development before deploying.
- **Behaviour change**: a `#[Cacheable]` response without a lifetime, and a class-level `#[CacheableResponse]` response, carry `Cache-Control: max-age=0` instead of `max-age=31536000` unless they declare a `max-age` or `no-store`; a CDN still follows `s-maxage`. Declare a lifetime for data that changes without a write.
- **Behaviour change**: a `#[Purge]`/`#[Refresh]` whose URI template leaves out a required `onGet()` parameter now throws `TemplateLacksRequiredParameter` before the write runs. Add the parameter, or its snake_case name, to the template.
- **Behaviour change**: a list given to an exploded query variable (`{?id*}`, `?id={ids*}`) of a `#[Purge]`/`#[Refresh]` invalidates one URI per element, and an empty list invalidates nothing. To keep the old URI, drop the `*` from `?id={ids*}`, and give `{?id*}` the last element instead of the list.
- Deploy with a new `CacheVersionModule` version (or clear your pools) and a rebuilt injector. A browser that holds a response sent with `max-age=31536000` keeps using it until it expires.

### Removed
- `BodySerializationErrorHandlerInterface`, `ThrowSerializationError`, `SkipSerializationError` and `Exception\BodySerializationNotAllowedException`, added in 1.19.0. Remove a binding of the interface, and catch the exception `serialize()` throws instead.
- The `put_skipped` reason `unserializable` and its `class` field.

### Fixed
- A `#[Cacheable(type: 'view')]` entry or a partial ETag whose body does not serialize no longer runs the pre-write cleanup and its CDN purge on every request (#264).
- A dependency declared while a `#[CacheableResponse]` or `#[DonutCache]` page renders also invalidates the stored template, so its purge rebuilds the page.
- A write whose query spells an `onGet()` parameter in snake_case (`user_id` for `$userId`) refreshes the cache instead of throwing `UnmatchedQuery` or skipping the refresh (#275).
- `StorageMemcachedEtagModule` keeps ETags in the Memcached servers it is given and no longer changes the servers of `StorageMemcachedModule`. Check that those servers are reachable before deploying; ETags, and depending on install order cached resources, start empty there.
- A `Stringable` query value, such as a ULID object, is part of the cache key and URI tag, so different values no longer share one entry and a `#[Purge]`/`#[Refresh]` written with the string reaches it.
- A `#[Purge]`/`#[Refresh]` on a write of a resource that is not `#[Cacheable]`, called directly on an object taken from the injector, builds its URIs from the body and arguments instead of throwing a `TypeError`.
- With an application's own `UriTagInterface`, a `#[CacheableResponse]` or `#[DonutCache]` page now carries its own URI tag and its holes' tags in that format, the one a purge sends; they were in the default format, so a purge could miss the page.

## [1.19.1] - 2026-11-07

### Changed
- **Behaviour change**: the refresh after a write (`RefreshSameCommand`/`DonutCommandInterceptor`) is a GET on a new resource instance, no longer `onGet()` re-run on the written object. The write's response keeps its own code, headers, body and query; a client that read the refreshed representation from it must GET it. A `#[Refresh]`/`#[Purge]` URI template expands from the write's own body and query. State a write leaves on the resource object is not seen by the refresh; keep written data in storage.
- Deploy with a new `CacheVersionModule` version, or clear your own pools: entries refreshed by an earlier version can hold the write's state.

### Fixed
- A `201` or `204` write now refreshes its `#[Cacheable]` entry; it was left empty (`put_skipped{error-code}`).
- A `#[CacheableResponse]` page written with a `201` no longer stores and serves the write's code, `Location` header and body.
- A successful DELETE whose refresh GET answers 404 keeps its own code.
- A write response no longer carries the refreshed GET's validators (`ETag`/`Last-Modified`/`Cache-Control`), and a refreshed entry no longer carries write-only body keys or the write's URI method.

## [1.19.0] - 2026-11-06

### Added
- A put whose body holds a value `serialize()` refuses (a closure, a PDO connection, an HTTP client, a DOM node) - a `#[Cacheable]` entry, or under `MobileEtagModule` also a `#[CacheableResponse]` page - now runs through `BodySerializationErrorHandlerInterface` instead of failing every request from `EtagSetter`/`MobileEtagSetter`: `QueryRepositoryModule` binds the default `ThrowSerializationError`, which fails the request with a `BEAR\QueryRepository\Exception\BodySerializationNotAllowedException` whose message is the URI, `serialize()`'s own exception chained; `ProdQueryRepositoryModule` binds `SkipSerializationError` instead, so the response goes out uncached (CDN-facing headers stripped, `Cache-Control` loses `s-maxage`/`public` and gains `private`, nothing stored, no pre-write purge unless an entry was stored before) and a `put_skipped{reason: unserializable}` event records the URI and the failing class. An application can bind its own handler, e.g. one that reports and returns (#259).
- `BodySerializationErrorHandlerInterface` only runs where the ETag computation itself serializes the body: `EtagSetter`'s value path, and `MobileEtagSetter` for a `#[Cacheable]` entry or a `#[CacheableResponse]` page. A `#[DonutCache]` page stores its template without computing an ETag. Under `EtagSetter` a `#[Cacheable(type: 'view')]` entry (the rendered view is hashed instead) and a partial ETag (`#[HttpCache(etag: [...])]`) never reach it, nor does anything under `DevEtagModule` (URI-derived ETag); there the pool's marshaller still refuses the entry (`saved: false`), and no ETag is kept for it (see Fixed, #261), but the pre-write cleanup still runs on every such request (#264).
- A cached parent's write (a `#[Cacheable]` put or a donut page write) logs `dependency_skipped` for each top-level embedded child it leaves out of its dependencies, so a parent with no `depends_on` says why; `docs/reading-the-log.md` explains the `reason`. A child moved into a nested array, replaced or unset is not seen and not logged.

### Changed
- Deploy this version with a new `CacheVersionModule` version (an app that binds its own cache adapter rather than this package's `Storage*Module`s must clear its pools instead): entries stored by an earlier version carry no group tag (see Fixed), and a page recomposed from an earlier version's donut template can still lack it in its CDN `Surrogate-Key` header and its If-None-Match validator, so a bare purge would not reach those.
- Rebuild the injector when deploying this version. `QueryRepository`, `DonutRepository`, `ResourceStorage` and `CacheInterceptor` take new required constructor dependencies (`CacheDependency` an optional one), so neither the scripts compiled with 1.18.0 (BEAR.Package reuses them while its compile marker matches the app and context) nor an injector serialized with it (BEAR.Package 1.23 and earlier cache one) fits the new constructors.
- The automatic purge after a write (`RefreshSameCommand`/`DonutCommandInterceptor`) drops default-valued `onGet()` parameters from the URI it purges, so it reaches every variant even when the write request supplies one: a write to `app://self/articles` purges every page of the list, and with `onGet(int $id, string $lang = 'ja')` a write to `?id=1` purges the entries of every language for that id and the pages that embed them.
- `purge()` now hands the `PurgerInterface` two tags in one call, the URI's own tag and its group tag, separated by a space, as `invalidateTags()` with several tags already did. A custom purger has to split the string on spaces, as the bundled Fastly purger does; one that sends the whole string as a single key matches no response's key.
- To reach the variants that differ only in default-valued parameters or in queries `onGet()` does not declare, purging the bare or required-only URI now suffices in the server-side pools and, for `#[CacheableResponse]`/`#[DonutCache]` pages, at the CDN; a shared `Surrogate-Key` added to each such variant only for that purpose is no longer needed there. Variants that differ in a required parameter, and the CDN copies of `#[Cacheable]` resources, still need one.
- **Behaviour change**: a `#[Cacheable]` parent takes a top-level embedded child that carries a `Surrogate-Key` but no ETag as a dependency, as a donut page already did. A `#[DonutCache]` child (which never gets an ETag) or a non-cached child naming its data with its own `Surrogate-Key` now invalidates the parent; before, a change to it left the parent stale until the parent's TTL. The parent's `Surrogate-Key` carries those tags, so the parent is invalidated more often.
- `Exception\CacheStoreFailure` is renamed to `Exception\CacheStoreException`. It no longer copies its cause's message; the cause is the previous exception, and the degrade warning names the cause.

### Deprecated
- `MobileEtagModule`: it varies only the ETag, and a cached state keeps the ETag of the device that stored it. To cache per device, use `X_VARY`.

### Fixed
- A purge aimed at a GET's bare or required-only URI now also reaches its query variants (`?page=2`, or a query `onGet()` does not declare at all), which it used to leave stale (#255). Each cache entry is additionally tagged with a group tag - its URI with every default-valued `onGet()` parameter dropped - and `purge()` invalidates that tag too. This covers `#[Cacheable]` value entries and `#[CacheableResponse]`/`#[DonutCache]` pages, their If-None-Match validators and, for the donut pages, the CDN `Surrogate-Key` header, including after `ResourceDonut::refresh()`.
- A parent that embeds a query variant carries the child's group tag as well, in its CDN `Surrogate-Key` header too, so a bare purge of the child reaches the parent (#257): a `#[Cacheable]` parent or a data dependency of a donut page drops the parent's entry, and a hole recomposes the page.
- What a purge URI reaches depends on how it is spelled. One that spells out a default-valued parameter (`#[Purge(uri: 'app://self/articles?page=1')]`) is not coarsened and invalidates only that exact URI's tag; write it without the parameter to reach every variant. A required key keeps the spelling the request used (`?user_id=1`, which BEAR.Resource binds to `$userId`), so a purge URI aimed at a GET reaches its entries only when it spells each required key the way that GET did: `purge('?user_id=1')` reaches entries stored by `?user_id=1&page=2`, `purge('?userId=1')` does not. The automatic purge after a write names the key as the parameter does (`userId`), so it does not reach entries a GET stored with the snake_case key.
- A non-200 response from a `#[Cacheable]` GET still invalidates only its own URI's tag, so an error on the bare URI leaves the cached query variants in place.
- A recomposed donut page kept the tags only of its holes that carry a `Surrogate-Key` header, so a hole cached by its ETag alone, such as a plain `#[Cacheable]` child, could be purged once but not again. A recomposed page now keeps every hole's tags, as the first write does.
- A `#[Cacheable(type: 'view')]` response whose rendering sets `Cache-Control` to `private` or `no-store` was stored, because the check ran before rendering; it is now checked on the rendered response and not stored.
- An ETag was stored even when the entry it validates was not - a pool that refused the write, or a body its marshaller refused - so a conditional request was answered 304 for a response the pool did not hold (#261). The entry (`save_value`, `save_view` or a donut page's `save_donut_view`) is now saved first and its ETag only once it is stored, so in the log `save_etag` follows the entry's save and is absent after a `saved: false`.
- A `Surrogate-Key` with a doubled, leading or trailing space split into an empty tag, which the pool rejects, so the entry, its ETag or a donut page's template was not stored: a direct write threw, and under an interceptor the write degraded to a warning. Empty keys are now dropped, and each is stored under the remaining keys.

## [1.18.0] - 2026-10-29

### Changed
- Deploy this version with a new `CacheVersionModule` version (an app that binds its own cache adapter rather than this package's `Storage*Module`s must clear its pools instead): entries written by earlier versions may hold per-user content, and an earlier version reading this version's donut cache shows raw `[le2:...]` placeholders during a rolling deploy.
- A `#[Cacheable]`/`#[CacheableResponse]`/`#[DonutCache]` response whose own code, including a `$headers` property default, sets `Cache-Control` to `private` or `no-store` is not stored server-side. To keep server-side caching with a client-facing `no-store`, declare `#[HttpCache(noStore: true)]` instead.
- Writing such an unstorable response invalidates the pools and purges the CDN only when an earlier write left an entry for its URI, not on every GET.
- `ResourceDonut::FORMAT` is no longer public; use `ResourceDonut::placeholder()`.
- Requires `koriym/semantic-logger` `^0.11`. Written logs use its `log` document shape, and diagnostic `kind` is now `code`.
- Requires `bear/resource` `^1.22.4`.
- Requires `psr/log` `^2.0 || ^3.0`: 1.17.0 declared `psr/log` 1.x but `PoolErrorLogger` failed to load under it. Applications on `psr/log` 1.x stay on 1.17.1, which fixes that.
- Allows `symfony/cache` 8 (PHP 8.4 or later), and requires `ray/psr-cache-module` `^1.6`, which supports it.
- `ResourceDonut::refresh()`: a hole that throws while an already-cached `#[DonutCache]` page is recomposed now degrades to a fresh render instead of failing the request directly from the refresh, the same way a cache-store failure already does. A hole that keeps throwing still fails the request, now from the fresh render instead of the refresh.
- `CacheDependency::depends()` no longer unsets the child's own `Surrogate-Key` header after copying it into the parent: a child that is both read by the parent and later rendered as a hole keeps its own key for its own independent cache entry.
- `KeepMutationsAndFailures` no longer keeps a session only because it contains a `semantic_logger_error` diagnostic; a session is kept for a mutation, a failed effect or the sample.
- Interceptors and other implementation classes that applications do not construct are now marked `@internal`; reference the attributes, interfaces and modules instead.

### Fixed
- A cached response whose `Cache-Control` contains `no-store` (e.g. `#[HttpCache(noStore: true)]` or `#[NoHttpCache]`) no longer gets a `max-age` appended, so the client header is not a contradictory `no-store, max-age=…` (#243).
- `LogFileWriter`: two sessions flushed in the same microsecond no longer overwrite each other. The timestamped filename now carries a random suffix, so both survive (#221).
- A `#[DonutCache]` page embedding an `#[Embed]` hole whose URI carried two or more query parameters leaked a raw `[le:...]` placeholder to the client and could throw `ParameterException` on the next request - fixed by moving new placeholders to a `[le2:...]` marker (#232).
- An exception while rendering a `#[DonutCache]`/`#[CacheableResponse]` page - a hole's own resource or the page's own template - no longer stores an empty template that is served to every later visitor; the failure now surfaces to the caller instead of being swallowed into an empty page.
- A degraded cache read (a down cache pool, or - see above - a hole failing while a cached page is refreshed) now actually renders its fresh-render fallback instead of returning the un-rendered result of running `onGet()` alone: previously such a request answered 200 with an unresolved `#[Embed]` hole still in its body and no view, rather than the composed page.
- An embedded child of a `#[DonutCache]`/`#[CacheableResponse]` page that `onGet()` already read into the body is no longer re-executed when the page renders it as a hole; both now come from the same single execution (#226).
- `ResourceBodyEvaluator` no longer crashes materializing an embedded child whose `jsonSerialize()` does not answer the memoized `ResourceObject` (the shape `BEAR\Async\AsyncRequest` overrides it to): such a child is now left unmaterialized instead of asserting. Async support itself remains out of scope.
- A `#[DonutCache]`/`#[CacheableResponse]` page whose `onGet()` reads an embedded child's value now carries that child's tags, so purging the child also drops the page's stored template instead of leaving it stale. A hole the page only renders still just recomposes on purge.
- `DonutRenderer`: a second cache MISS of the same page in one long-running container (Swoole, RoadRunner) now renders that hole's fresh content; it previously could replay the first MISS's stale view.

## [1.17.1] - 2026-10-29

### Fixed
- `PoolErrorLogger`, which `StorageRedisDsnModule` and `StorageMemcachedModule` bind, no longer fails to load with a fatal error under `psr/log` 1.x, which 1.17.0 declares as supported.

## [1.17.0] - 2026-09-17

### Added
- **Cache observability rebuilt on [Koriym.SemanticLogger](https://github.com/koriym/Koriym.SemanticLogger)** (#178): typed, schema-validated open/event/close log tree replaces free-text `RepositoryLoggerInterface` messages. Off by default - install `DevQueryRepositoryLogModule` (dev) or `ProdQueryRepositoryLogModule` (prod) to record. See `docs/reading-the-log.md`, `docs/why-the-log-records-everything.md`, `docs/what-the-log-proves.md` (Japanese translations included).
- New log contexts: `cache_policy` (#186), `cache_error`, `pool_error`, `put_skipped`, `pre_write_cleanup`, `cdn_headers`, `conditional_request`, `invalidate` (tri-state `cdn`, plus `durationMs`), `command` (`source` field), `semantic_logger_error` (core). Schemas in `docs/schemas/context/`.
- New fields on existing save contexts: `saved`, `tags`, `requestedTtl` (`save_etag`), `durationMs` on the `cache_hit`/`cache_miss` close.
- `#[CacheLog]` qualifier resolves the cache logger. `SafeSemanticLogger`/`SessionStoreInterface`/`ProcessSession` keep it safe across a serialized injector (#179). `TopLevelAwareInterface` lets a custom logger opt into manual-call scope rooting.
- Direct (non-AOP) `put()`/`putStatic()`/`putDonut()`/`purge()`/`invalidateTags()` calls now open `manual_store`/`manual_purge`/`manual_invalidate` scopes.
- `LogSinkInterface`/`ShutdownFlush`, `LogWriterInterface` (`LogFileWriter`/`LogStreamWriter`/`PsrLogWriter`), `ConcurrentRuntimeInterface`/`HostRuntime` (refuses to arm under RoadRunner/a Swoole coroutine). Detection is not exhaustive: FrankenPHP worker mode, ReactPHP, Amp, a long-lived CLI consumer, and a Swoole worker whose logger is built outside a coroutine must bind their own `ConcurrentRuntimeInterface`/`SessionStoreInterface`/`LogSinkInterface`.
- `ProdQueryRepositoryLogModule`: buffers a session and applies `RetentionPolicyInterface`/`KeepMutationsAndFailures` at flush.
- `DevQueryRepositoryLogModule`: writes one file per request plus `latest.json` for `vendor/bin/stree`.
- `demo/run-degraded.php` and `DemoLogCoverageTest`: the demos now cover every context, schema enum value and command source, and self-validate against `docs/schemas/context`.
- `UriScopedHttpCacheInterface::isNotModifiedFor()` / `ScopedValidatorInterface::hasEtagFor()`: opt-in ETag scoped to the requested URI (#197, #201). Entries written before this version cannot be scoped: each client pays one full (non-304) response after the upgrade, once.
- Negative TTL is clamped to 0 at the `QueryRepository`/`ResourceStorage` boundary.
- Dependency evidence in `docs/reading-the-log.md` is now stated per parent declaration (#188).

### Deprecated
- `RepositoryLogger`, `RepositoryLoggerInterface`, `StructuredRepositoryLoggerInterface`, `NullRepositoryLogger`: bound for BC but receive no internal events.
- The `update` parameter of `#[Cacheable]`: it has no effect.

### Removed
- `docs/schemas/repository-log.json` (superseded by per-context schemas in `docs/schemas/context/`).
- `BEAR\QueryRepository\Log\NullSemanticLogger` (koriym/semantic-logger 0.9 ships its own).
- `skills/bear-cache-log/`: folded into [bear-observe](https://github.com/bearsunday/BEAR.EventSourcing/blob/1.x/skills/bear-observe/SKILL.md).

### Changed
- Cache logging call sites now emit typed contexts through `SemanticLoggerInterface`/`#[CacheLog]` instead of `RepositoryLoggerInterface::log()`.
- `SaveDonutContext`/`SaveDonutViewContext`: `sMaxAge` field renamed to `requestedTtl`.
- `SaveEtagContext`/`SaveDonutViewContext`: `surrogateKeys` field renamed to `tags`.
- A failed command write (4xx) now closes `command_result` instead of vanishing from the log.
- Removed the post-save `assert()` in `ResourceStorage::saveDonut()` (it threw after `saved: false` was already logged).
- Pre-write cleanup is recorded at the source (`pre_write_cleanup` marker) instead of inferred from tag correlation.
- A donut refresh no longer appends an `r` marker to the ETag, so an unchanged recomposition still revalidates via `If-None-Match`.
- New runtime dependency: `koriym/semantic-logger`.
- **Breaking**: recording is off by default - `#[CacheLog]` binds to `NullSemanticLogger` unless a log module is installed.
- **Breaking** (#190): `Exception\CacheStoreFailure` now marks the cache-failure boundary. An unreadable ETag pool answers the conditional request in full instead of failing it, and a donut write the store refuses now serves the rendered page instead of a 500.
- **Breaking** (#208): a CDN purge failure now fails closed. Local pools invalidate first, the outcome is logged as `invalidate.cdn: failed`, then the purge exception propagates instead of being swallowed - a CDN outage can no longer look like a successful purge.
- `#[Refresh]` no longer double-writes its own `#[Cacheable]` destination after a regenerating GET.
- **Breaking**: renamed `ResourceDonut::FOMRAT` → `FORMAT`, `EtagSetter::getEtagByEitireView()` → `getEtagByEntireView()`, and the misspelled parameters `$httpCacche` → `$httpCache` (`EtagSetter::getEtagByPartialBody()`), `$concheControlMaxAge` → `$cacheControlMaxAge` (`HeaderSetter::__invoke()`) - a named-argument caller has to follow.

### Fixed
- Donut caching could not handle a non-200 response: `saveView()` required a 200-only validator, and `DonutRepository`/`ResourceDonut` did not restore the stored status code (#206, #207). Behaviour change: a `#[CacheableResponse]`/`#[DonutCache]` page answering 2xx or 3xx is now served with that status instead of crashing or degrading to 200 - a redirect that was reachable only once now persists until its cache entry is invalidated, so such a page needs the surrogate keys that invalidate it.
- `onPost` on a `#[Cacheable]` class ran with no interceptor at all, silently dropping `#[Refresh]`/`#[Purge]` (#212, #214).
- `onPost` on a `#[Cacheable]`/donut class missing an `onGet`-required parameter threw `UnmatchedQuery` uncaught - a regression from #214 above (#219, #220).
- A write could be answered from cache without running, when a command method carried `#[RefreshCache]` or a method-level `#[CacheableResponse]`; both now bind `DonutCommandInterceptor`. `DonutCacheModule` also missed `onPost` in its write matcher.
- `DevEtagSetter`/`MobileEtagSetter` set a validator on a non-200 response, where `EtagSetter` always skipped it; `CdnCacheControlHeaderSetterInterface` likewise now applies to 200 only.
- A client `If-None-Match` token containing a PSR-6 reserved character reached the ETag pool as a cache key and threw a 500; such tokens (and `*`) are now dropped and the request answered in full.
- An embedded child was rendered twice per parent store instead of reusing the execution the renderer already paid for.
- A donut refresh advanced `Last-Modified` even for byte-identical content; `Age` is now derived from `storedAt` instead of `Last-Modified`.
- `putStatic()`/`putDonut()` logged a negative lifetime verbatim while storage clamped what it stored.
- A donut write failure on the AOP path (pool outage, renderer error) is now recorded as `cache_error{operation: write}`.
- **Behaviour change for 1.16.x installations**: fixed a 1.16.0 regression where a resource declaring its own `Surrogate-Key` lost embed dependency tracking and kept serving purged children.
- Deduplicated the `Surrogate-Key` header when a resource is written twice in one request.
- `ResourceStorage::saveEtag()` used a hard-coded `new UriTag()` instead of the injected `UriTagInterface`.
- **Behaviour change for existing installations** (#185): a donut template with no `Surrogate-Key` was untagged and unreachable by `purge()`; it now rebuilds on its first purge. Entries written before this version need a rewrite or a cache clear to become reachable.
- A `#[Cacheable]` value entry with no renderer previously degraded every store to a warning and left the cache empty; it is now stored without rendering. The ETag validator falls back from the view to the body, a stored value entry no longer carries the renderer's `Content-Type`, and a custom `EtagSetterInterface` now receives `$ro->view === null` on the value path and must read the body instead.
- A value-entry body PHP cannot `serialize()` (a `Closure`, for instance) is a separate, known limitation: the write's `serialize()` `Exception` propagates uncaught rather than degrading to `CacheStoreFailure` (#208's rule: only the store's own failure is swallowed). Keep such values out of a value entry's body, or catch `Exception` at the call site.
- `CliHttpCache::isNotModifiedFor()` ignored the CLI request form's `If-None-Match` argument.
- `MatchQuery` threw for an `onGet` parameter with a default value that a write's query omitted.
- Two donut placeholders on one template line were captured as a single URI by a greedy pattern.
- `CDN-Cache-Control` directives are now comma-separated per RFC 9213 (were space-separated).
- Under `AkamaiModule`, a `#[CacheableResponse]` page lost its embedded children's invalidation tags (`ResourceStorageInterface::saveDonutView()` gained an optional `$tags` parameter).
- `MobileEtagSetter` serialized the raw body and threw on any `#[Embed]`; it now hashes the materialized copy the way `EtagSetter` does.

## [1.16.2] - 2026-06-29

### Fixed
- Remove unused ETag from invalidation tags: ETag was unnecessarily registered as a cache invalidation tag. No code path invalidates by ETag (only by URI tag and surrogate keys), so each content version produced a new, non-volatile tag Set that was never read or reclaimed. Under `volatile-*` eviction policies these Sets leaked memory indefinitely. (#180)

## [1.16.1] - 2026-06-01

### Fixed
- Fix multi-embed cache dependency: a `#[Cacheable]` resource embedding more than one child kept only the last child's dependency, so purging an earlier child failed to invalidate the parent (stale cache). `CacheDependency::depends()` now accumulates child tags instead of overwriting, and the erroneous assertion that a parent had no prior tags has been removed.

## [1.16.0] - 2026-05-16

### Fixed
- Resolve embed cache dependencies before HAL rendering: child resources' ETag headers are now collected before `HalRenderer` strips `Request` instances from the body, so the parent's `Surrogate-Key` reliably includes all embedded children (#174)
- Include async embed children in dependency resolution: walk by `AbstractRequest` instead of the concrete `Request`, so `AsyncRequest` (and other `AbstractRequest` subclasses) are no longer silently skipped

### Changed
- Cache dependency resolution moved from `EtagSetter` / `DevEtagSetter` into `QueryRepository::put()` (runs on HTTP 200 only, before persistence)
- `QueryRepository::__construct()` now requires `CacheDependencyInterface`
- `EtagSetter::__construct()` and `DevEtagSetter::__construct()` no longer accept `CacheDependencyInterface`
- DI users via `QueryRepositoryModule` are unaffected; only callers that directly `new` these classes need to update their constructor calls

### Added
- HAL embed cache dependency test (`tests/CacheDependencyTest.php`)
- Non-Cacheable embed child test fixtures and `continue` path coverage

## [1.15.0] - 2026-02-03

### Added
- Add `ServerContextInterface` for coroutine-safe request handling in Swoole/RoadRunner environments
- Add `GlobalServerContext` as default implementation using `$_SERVER` superglobal
- Add `RepositoryLoggerInterface` with `reset()` method for long-running process support

### Changed
- Bind `ServerContextInterface` to `GlobalServerContext` in `QueryRepositoryModule`
- Use `ServerContextInterface` in `ResourceStorage` instead of direct `$_SERVER` access

## [1.14.0] - 2025-01-24

### Added
- Add LLM documentation (`docs/llms.txt`, `docs/llms-full.txt`) for AI-assisted development
- Add JSON schema for RepositoryLogger output (`docs/schemas/repository-log.json`)
- Add cache dependency demos for AI log analysis (`demo/run-dependency.php`, `demo/run-donut.php`)
- Add cache dependency test coverage documentation (`tests/CACHE_DEPENDENCY_TESTS.md`)
- Add test resources for cache dependency patterns (ParentA, ParentB, ChildC)

### Changed
- Change RepositoryLogger output to JSON format for structured logging
- Update `.gitattributes` to exclude development files from release
- Require `ray/aop` ^2.19.1 and `ray/di` ^2.20 for PHP 8.5 compatibility
- Update copyright year to 2026

### Fixed
- Fix UriTagTest typo in documentation

## [1.13.0] - 2024-11-11

### Added
- **Migration Tools**: Added `rector-migrate.php` for automated annotation-to-attribute migration
- **Migration Guide**: Added `ANNOTATION_TO_ATTRIBUTE.md` with comprehensive migration instructions
- Add CLAUDE.md with comprehensive codebase architecture and development guide
- Add marshaller configuration support for Redis with compression options (deflate)
- Add `MarshallerType` enum for type-safe marshaller selection
- Add support for `RelayCluster` in `RedisDsnProvider`
- Add Japanese README (README.ja.md)
- Add `#[Override]` PHP attribute across all applicable methods and classes
- Add Memcached EtagPool module with TagAwareAdapter support
- Add Redis DSN module (`StorageRedisDsnModule`) with provider implementation
- Add TagsPool annotation and binding to QueryRepositoryModule
- Add validation to ensure FastlyPurgeModule is installed when used
- Add Dependabot configuration
- Add PHP 8.4 support to CI workflow
- Add PHP 8.5 support to CI workflow

### Changed
- **PHP 8 Attributes Migration**: Removed `doctrine/annotations` and `doctrine/cache` dependencies, migrated to native PHP 8 attributes
- **Minimum PHP Version**: Updated requirement from PHP 8.1 to PHP 8.2
- Update development tools: PHP_CodeSniffer to 4.0, Doctrine Coding Standard to 14.0, Slevomat Coding Standard to 8.24, PHPUnit to 11.5
- Optimize readonly class declarations for PHP 8.2 (class-level modifier)
- Improve cache attribute and interceptor documentation with usage examples
- Improve `rector-migrate.php` to support vendor installation by removing hardcoded paths
- Update `ANNOTATION_TO_ATTRIBUTE.md` migration guide following Ray.AuraSqlModule pattern
- Improve marshaller provider error handling with better exception messages
- Enhance Memcached module with TagAwareAdapter support
- Update Symfony Cache to support version ^7.3
- Update `symfony/polyfill-php83` dependency to `^v1.32.0`
- Update `mobiledetect/mobiledetectlib` to support version ^4.8
- Update composer dependencies (`madapaja/twig-module`, `phpunit/phpunit`, `predis/predis`, `twig/twig`, `symfony/process`)
- Update `vimeo/psalm` to version 6.12
- Update `ray/aop` dependency to ^2.16
- Update `ray/di` dependency to ^2.17.2
- Set `ResourceStorage` to singleton scope for better performance
- Refactor `ResourceStorage` with `ProviderInterface` for serialization support
- Improve UriTag test coverage for consistent key generation across parameter order
- Normalize URI separators in generated cache keys for cross-platform compatibility
- Simplify ETag and surrogate key generation logic
- Handle both forward slashes and backslashes in surrogate key generation
- Sanitize ETags to replace reserved characters
- Replace symlink with actual file for cross-platform compatibility
- Enable package sorting in composer.json
- Refactor CI workflow for expanded PHP version and OS coverage
- Update copyright year to 2025

### Removed
- Remove Sodium marshaller related code
- Remove `bear/fastly-module` from production dependencies (moved to dev dependencies)
- Remove unnecessary singleton scopes from bindings
- Remove unused PSR cache annotations and RedisAdapter binding
- Remove unused MemcachedAdapter bindings
- Remove redundant `assert` statements from codebase
- Remove unused dependencies from composer.json

### Deprecated
- Deprecate `StorageApcModuleTest`
- Deprecate `StorageRedisModuleTest` (use `StorageRedisDsnModule` instead)
- Deprecate `StorageRedisMemcachedModule`
- Deprecate `BcModule`
- Deprecate `NamespacedCacheProvider` class
- Deprecate `ResourceStorageCacheableTrait`

### Fixed
- Fix type casting in headers
- Fix path separator replacement for cross-platform compatibility (Windows/macOS/Linux)
- Fix typo in deprecated notice
- Fix README file extension issue

## [1.9.9] - 2024-XX-XX
(Previous releases not documented yet)