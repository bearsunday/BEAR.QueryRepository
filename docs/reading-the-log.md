# Reading the Log

Every word the cache log can contain, and how to read a session. It assumes you run a
BEAR.Sunday application with this package installed: the cache model itself — `#[Cacheable]`,
donut caching, event-driven invalidation — is the
[cache manual](https://bearsunday.github.io/manuals/1.0/en/cache.html), not this page. The per-context JSON Schemas
under [docs/schemas/context/](schemas/context/) are the contract; this page is the reader's
guide to them. `docs/llms.txt` and `docs/llms-full.txt` carry the same vocabulary as a lookup
table for an agent — update both when a context changes.

Recording is off by default. To produce a session, install a log module
([why](why-the-log-records-everything.md)):

```php
$this->install(new DevQueryRepositoryLogModule($appDir . '/var/log/query-repository', module: new QueryRepositoryModule()));
```

```bash
vendor/bin/stree var/log/query-repository/latest.json   # the request that just ran, as a tree
```

## Terminology

The concepts — conditional requests, ETag, donut caching, surrogate keys — are the
[cache manual's Terminology](https://bearsunday.github.io/manuals/1.0/en/cache.html). This table
is narrower: it expands the names this log uses for its own moving parts, so an identifier you
meet in an entry can be traced to the thing it names in your application.

| In the log | Is | Where you meet it in your app |
|---|---|---|
| `roPool` | the **R**esource **O**bject pool: the store holding cached bodies, views and donut templates | the adapter you bind with `#[ResourceObjectPool]` |
| `tags` | the invalidation namespace an entry is stored under — surrogate keys | `Header::SURROGATE_KEY`, and `UriTagInterface` for a URI turned into a tag |
| a URI tag | one resource's URI as a tag, which is also the surrogate key its parents carry | `($this->uriTag)(new Uri('app://self/foo'))` |
| `etag` | the entity-tag of a representation: a validator, not a key | the `ETag` response header |
| `layer` | which store answered a lookup, not which pool was written | — (a log-only axis) |
| donut / donut-view | the donut template: the cacheable shell with holes / the view: the recomposed page | `#[CacheableResponse]`, `#[DonutCache]` |
| child | a resource another resource takes in with `#[Embed]`; its request sits at the top level of the parent's body | `#[Embed(rel: …, src: …)]` |
| hole | a child the donut template only prints: rendered into the view, never stored in the template | a child `onGet()` does not read |
| data dependency | a child whose value `onGet()` reads; the value is written into the template, so the child's tags must reach the parent | `$this['rel']->body` in `onGet()` |
| `sMaxAge` | the shared-cache lifetime a write asked the CDN for | `DonutRepositoryInterface::putStatic($ro, ttl: …, sMaxAge: …)` |
| a scope, an event, a close | the three node kinds of the tree, described next | — (a log-only distinction) |

`roPool` names **a pool**; `layer` names **the store that answered a lookup**. A
`get` closing `cache_hit{layer: resource}` says the resource store answered; an `invalidate`
reporting `roPool: invalidated` says that store dropped the tags. One is a target of invalidation,
the other an outcome of a lookup.

## The shape

A session is one tree per request. Nesting is not chronology — it is the structure of the work:

```text
get page://self/html/blog-posting          ← a scope: opened, then closed
  get page://self/html/comment             ← an embedded child, nested inside its parent
    save_value {tags, requestedTtl, saved} ← an event: something that happened in this scope
    cache_miss {layer: resource}           ← the close: how the scope ended
  put_donut {requestedTtl, sMaxAge}
  cache_hit {layer: donut-view}
```

Three node kinds, and the distinction is the whole grammar:

| Kind | Meaning | Read it as |
|---|---|---|
| **open** | a scope that was entered | "this work started" — its children are what happened inside |
| **event** | a fact recorded inside the active scope | "this happened, with this outcome" |
| **close** | how a scope ended | the scope's verdict — one word |

One type can appear at either position, and the `layer` tells you which: a `cache_hit`/`cache_miss`
**event** is an inner lookup (`donut` — the donut template, probed by `DonutRepository`), while a
`cache_hit`/`cache_miss` **close** is the scope's own answer (`resource` from the `#[Cacheable]`
path, `donut-view` for a donut page, `etag` for a conditional request). So a scope can hold a miss
and still close with one, at a different layer.

## Scopes (open/close)

| Type | Opened by | Closes with |
|---|---|---|
| `get` (`uri`) | a resource GET through the cache | `cache_hit` / `cache_miss` |
| `command` (`method`, `annotations`) | a write (`onPost`/`onPut`/`onPatch`/`onDelete`) | `command_result` (`code`) |
| `conditional_request` (`ifNoneMatch`) | the transfer boundary checking `If-None-Match` | `cache_hit` / `cache_miss` at `layer: etag` |
| `manual_store` (`uri`) | a direct `put()` / `putStatic()` / `putDonut()` | `manual_store_result` (`stored` \| `failed`) |
| `manual_purge` (`uri`) | a direct `purge()` | `manual_purge_result` (`purged` \| `failed`) |
| `manual_invalidate` (`tags`) | a direct `invalidateTags()` | `manual_invalidate_result` (`invalidated` \| `failed`) |

`manual_*` means **application-initiated**: the call had no framework scope around it. The same
operation inside a GET or a command is an ordinary event there instead.

## Events

| Type | Fields | What it tells you |
|---|---|---|
| `cache_policy` | `uri`, `expiry`, `expirySecond`, `expiryAt`, `resolvedTtl` | what the resource declared about its lifetime, and what that resolved to |
| `save_value` | `uri`, `tags`, `requestedTtl`, `saved` | the body was offered to the pool |
| `save_view` | `uri`, `tags`, `requestedTtl`, `saved` | body + rendered view were offered |
| `save_donut` | `uri`, `tags`, `requestedTtl`, `saved` | the donut template was offered |
| `save_donut_view` | `uri`, `tags`, `requestedTtl`, `saved` | the recomposed donut view was offered |
| `put_donut` | `uri`, `requestedTtl`, `sMaxAge` | a donut write was requested, with the lifetime asked for |
| `refresh_donut` | `uri` | a cached donut was recomposed rather than served as-is |
| `cdn_headers` | `uri`, `headers`, `surrogateKeys` | the CDN-facing headers the response actually carried |
| `depends_on` | `parent`, `child`, `childTags` | one dependency edge: the child's tags were added to the parent. A `#[Cacheable]` put records one for each child that ran with a body, cached or not, and so does a donut page write for a data dependency (a child the page's `onGet()` reads); `childTags` holds the child's URI tag and group tag with the tags it carries. A hole has not run yet and records `dependency_skipped` instead. A child that ran and declares `#[DependsOn]`, or embeds a request that ran and carries tags, records one whatever its code, so its own URI tag reaches the parent; the declared tags and the tags of that request appear in `childTags` and in the `tags` of the parent's `save_*` events. When the resource being stored reads an `onGet()` argument with `#[ResourceParam]`, it records one with the resource it read from as the `child`; a reader embedded without a cache of its own records none, and that resource's tags appear in the reader's `childTags` instead |
| `dependency_skipped` | `parent`, `child`, `reason` | a cached parent's write (a `#[Cacheable]` put or a donut page write) left an embedded request at the top level of the body out of its dependencies because the child had no body: the child's tags are not added to the stored value or donut template. A hole's tags still reach a `#[CacheableResponse]` view when the hole renders. A request in a nested array is not seen and records nothing |
| `dependency_not_read` | `parent`, `dependency`, `reason` | **the response of `parent` was sent with `no-store` and not stored**, because what `dependency` depends on cannot be read, so a write to it could not purge `parent`. The status is left as it is. `dependency` is where the chain could not be read, which may lie beyond what `parent` declares. `reason` is the class and message, as thrown, of the exception raised while creating the dependency (its constructor or an unbound DI argument), or what was found: its `onGet()` reads the web context, it is being run, only its `onGet()` can name what an `#[Embed]` requests, its query lacks a required parameter, or it answered a 5xx. Point the declaration at a resource that can be read. `KeepMutationsAndFailures` keeps it |
| `pre_write_cleanup` | `uri` | the writer found a stored entry where it writes and is about to clear it; a write into an empty slot records none |
| `invalidate` | `tags`, `roPool`, `cdn`, `durationMs` | tags were invalidated, with a result per target |
| `purge` | `uri` | a URI-targeted bust was requested |
| `purge_skipped` | `uri`, `reason` | a write on a resource with neither `#[Cacheable]` nor `#[CacheableResponse]` did not invalidate its own key, and why. `uri` is the write's URI without its query, which holds the values the write was sent. Its `#[Purge]`/`#[Refresh]` still run |
| `put_skipped` | `uri`, `reason`, `code` | a miss was **not** followed by a write, and why |
| `cache_hit` / `cache_miss` | `layer`, `durationMs` | an inner lookup, always `layer: donut` — whether the donut template was there. `durationMs` is null here: an event has no scope to measure |
| `cache_error` | `uri`, `operation`, `error`, `exceptionClass` | the cache path threw |
| `pool_error` | `key`, `operation`, `error`, `exceptionClass` | the backend refused an operation and the adapter swallowed it |
| `semantic_logger_error` | `code`, `message`, … | the logger itself was misused (core diagnostic, not this package's vocabulary) |

## Outcome fields

Every outcome is a self-describing word, never a bare boolean — except `saved`, which is one:

| Field | Values | Reading |
|---|---|---|
| `layer` | `resource` \| `donut` \| `donut-view` \| `etag` | which store was asked. `resource` = the `#[Cacheable]` value/view store; `donut` = the donut template (only ever an event); `donut-view` = the recomposed donut page; `etag` = the stored entry the validator of a conditional request names |
| `saved` | `true` \| `false` | **`false` = the pool refused the write.** Nothing else in the system records this. `true` = the pool accepted it, not that it is kept: `NullAdapter`, the store when none is bound, accepts every write and keeps nothing, so every read is a miss |
| `roPool` | `invalidated` \| `failed` | the pool's invalidation result |
| `cdn` | `purged` \| `failed` \| `skipped` | `skipped` = no purger configured (`NullPurger`), not "nothing to do" |
| `operation` | `read` \| `write` | which side of the cache threw |
| `reason` (`put_skipped`) | `etag-present` \| `error-code` \| `not-cacheable` \| `unstorable` \| `expired` | why no write happened. `etag-present` = the resource already carried an ETag, so the donut layer left it alone; `not-cacheable` = a donut page re-rendered from its template, which is never stored as a page; `error-code` carries the response `code`, and the threshold differs by path: `#[Cacheable]` skips any non-200 (a `203` appears here), a donut skips 4xx and above; `unstorable` = a producer marked the response during this request, or its `Cache-Control` says `no-store`/`private` — the write is refused even though the code and type would otherwise allow it; `expired` = the `#[Cacheable]` `expiryAt` has already passed, so the response answers `no-store` |
| `reason` (`dependency_skipped`) | `no_body` | what the child's body showed at write time. A child that has a body is a dependency, tagged or not. `no_body` = the body was null: on a donut page usually a hole the renderer runs later, the healthy shape (a 204 that ran reads the same). A `#[Cacheable]` put runs every top-level embedded request first, so there the child is always stored with the parent. |
| `reason` (`purge_skipped`) | `unmatched_query` | why the write left its own key alone. `unmatched_query` = its query lacks a parameter its `onGet()` requires (a creating POST has no id yet) |
| `result` (`manual_*`) | `stored`/`purged`/`invalidated` \| `failed` | the direct call's outcome |
| `requestedTtl` | seconds | what this package asked the store to keep. `31536000` is the `never` convention; `0`/`null` = it asked for no expiry, which a backend may override (see the rule below) |
| `sMaxAge` (`put_donut`) | seconds | the shared-cache (CDN) lifetime the write asked for — the same argument as `DonutRepositoryInterface::putStatic($ro, ttl: …, sMaxAge: …)`, and not the entry's own `requestedTtl`. `null` = none requested, and `putDonut` always records `null` |
| `code` (`put_skipped`) | HTTP status | present only when `reason` is `error-code`; `null` for the other reasons |

## Reading rules

These are the ones you cannot guess from a field name.

**When a miss is not followed by a write, `put_skipped` says why.** A rule forbade storing: a
response code that path will not cache, a validator already present, a donut page served from its
template, a response marked `unstorable` for this request, or an `expiryAt` already past (`expired`)
— the event names which one.

**A donut write of a non-200 stores no validator, and its `cdn_headers` carries no lifetime.**
The donut threshold lets 2xx and 3xx through, and a validator is issued for 200 only, so a stored
`204` or `301` answers without an `ETag` - `save_donut_view` and `save_donut` appear as they do
for a 200. The same rule holds the CDN lifetime back: only a 200 is given one, so a `cdn_headers`
for a stored non-200 lists the purge keys and no `CDN-Cache-Control`. Neither absence is a failed
write.

**`cache_miss` reports that the lookup produced no entry, and four different things produce it.**
The miss itself does not say which:

- **nothing had been stored** — cold, which is normal and self-healing: the next request hits.
- **the entry had expired or been evicted** — indistinguishable from cold in the log: the store
  does not say why it had nothing to return. A lone `cache_miss` therefore means "not there now",
  not "never stored".
- **the store could not be read** — a `cache_error{operation: read}` in the same scope says so.
  The read threw and the framework ran the resource to build the response instead, which is what
  *degraded* means here: it behaved as if there were no cache.
- **the write failed** — a `cache_error{operation: write}` in the same scope. The resource ran
  and the fill attempt threw.
- **the write was skipped by rule** — `put_skipped` says why (an error code, an existing ETag,
  a not-cacheable response, a response marked unstorable for this request, an `expiryAt` already
  past).

`durationMs` includes the write only for the lone miss and the write-failed miss; read-degraded
misses measure the resource run, and put-skipped misses the resource run plus the purge a non-200
triggers.

Cold and degraded behave in opposite ways, which is why they are worth separating: a cold miss
fixes itself, while an unreadable store makes **every** request pay origin cost for as long as
the pool is broken — and the response is correct throughout, so nothing shows but latency.

**The separation is available in development.** In production the retention policy drops read-only
sessions, cold and failed alike, so a production log is not where you count degraded misses — read
failures reach the application's warning channel (`trigger_error`), and that is where to count
them. A miss nested inside a session kept for another reason — a command, a failed effect — stays
visible in production.

**A `cache_error` next to a served response is a degrade; one next to no response is a failure.**
Interceptors swallow exactly one thing: what the cache path itself raised. A pool that cannot be
read or written costs latency, so the resource runs and the response is served - recorded, and
raised on the application's warning channel. Anything else the write touches keeps travelling: a
template that fails to render is not a slow page, it is a page that does not exist. A command or a
direct `put()`/`purge()`/`invalidateTags()` has no interceptor to degrade it, so a CDN purge that
fails reaches the caller and the write is never reported as done.
What the degraded half costs is a cache that can stay empty quietly: every request pays origin
work while responses stay correct. That is a `cache_error` rate to watch, not a per-request
exception.

**An `invalidate` is pre-write cleanup iff a `pre_write_cleanup` marker sits immediately before
it in the same scope.** A writer that finds a stored entry where it writes clears it first, which
looks identical to a real bust. The marker is recorded at the source, so nothing is inferred from
tag correlation. Any `invalidate` without the marker is a real invalidation.

**A write into an empty slot clears nothing and records neither.** That is the write after a miss,
so the other variants of the URI and the parents that embed it stay stored. The marker shows only
where a write lands on a stored entry: a direct `put()`/`putStatic()`/`putDonut()` over one, or the
later of two requests that missed together. That cleanup invalidates the entry's URI tag, so the
parents that embed it are dropped with it.

**Dependency correctness is a set intersection.** Correlate the `tags` of a `save_*` with the
`tags` of a later `invalidate`. Tags that do not meet mean the write left that entry standing —
which is what serving stale looks like from the inside.

**Which entry carries a child's tags is decided by how the parent uses the child.** A `#[Cacheable]`
parent records a `depends_on` edge and puts the child's tags on its `save_value`/`save_view`,
so purging the child takes the parent's entry with it and the next read closes `cache_miss`. A donut parent (`#[CacheableResponse]` or `#[DonutCache]`) tells two uses of a child
apart. A *data dependency* — one the page's `onGet()` already read, cached or not — records the edge and puts its tags on
the template and the view, so purging it drops both and the next read closes `cache_miss`. A *hole*
— run by the template, not before the write — records no edge and puts its tags on the view only,
so purging it drops the view and the next read closes `cache_hit{layer: donut-view}` with a
`refresh_donut` inside and a fresh `save_donut_view` beside it. That is the healthy shape; stale is
a `cache_hit` with no `refresh_donut` in it.

The hole is tracked only while it is an embedded request the renderer runs. A page that fetches and
inlines a child by other means writes nothing for it, so purging that child leaves the stored page
serving the composition it holds. Embed such a child at the top level of the page body instead, with
`#[Embed]` or an interceptor that puts the request there as `#[Embed]` does. A dependency the
template declares while rendering, with `CacheDependencyInterface::depends()` for example, is not
supported. It still logs `depends_on`, but its `childTags` are missing from `save_donut`, so purging
the child refreshes the page from the old template: the healthy shape above, serving stale content.

**Read `cache_policy.expiry`, not a TTL, to learn whether an entry is meant to expire.**
`expiry: "never"` means until invalidation; the number it resolves to is a backstop and depends on
how the application bound `Expiry` — a default install turns `never` into 31536000 seconds, which
reads exactly like a deliberate 1-year TTL. `expirySecond` or `expiryAt` being the non-null one
means the entry expires, and says who decided.

**`requestedTtl` is what was asked for, not what the store did.** `0`/`null` means this package set no
expiry, so the entry is meant to live until an invalidation reaches it — but the backend decides
whether that is possible. `StorageRedisEnvModule` (and the deprecated `StorageRedisDsnModule`) gives an entry saved without a lifetime its
`$defaultLifetime`, 8640000 seconds (100 days) by default, so that a `volatile-*` Redis can evict
it, and each tag 31536000 seconds (a year) from the save that created it; a later save does not
extend a tag, and an entry reads as a miss once one of its tags has expired. The effective lifetime
is a property of the deployment, and the store is where to read it: on Redis, it is at most the
shortest `TTL` of the entry's key and its tags' keys (each tag followed by the bytes `\x01tags\x01`).
An invalidation ends it sooner, and the entry stays a miss after a later save recreates the tag.

**A command annotation reaches a URI, not a tag.** `#[Refresh]` and `#[Purge]` carry a URI, so a
resource whose entries share one invalidation handle - a corpus tag across every query string that
produced an entry - is invalidated by calling `invalidateTags()`, which appears as
`manual_invalidate` rather than inside a `command` scope. A write outside a resource method has no
interceptor at all: in that shape the direct call is the only path, and the manual scope is what
keeps its events visible.

**`durationMs` on a close is what the answer cost, and the pair is the only thing that says the
cache is worth having.** A hit close measures serving from the pool; a miss close measures the
resource run and the write it triggered. So `miss - hit` is not "what was saved" - it includes the
fill - but the sign is the invariant that matters: a hit that is not faster than a miss is a cache
costing money for nothing, which is what a compressed marshaller on a large entry, a slow tag
lookup or a pool across the network looks like from the inside. It is a measurement, not a
contract: it moves with the machine, the pool and the payload, and a bare event carries null
because it has no scope to measure.

**A `pool_error` is the store itself; a `cache_error` is an exception this package caught.**
`symfony/cache` adapters never throw at the application: an unreachable store answers a read as a
miss and a write as `false`, so nothing reaches the `catch` that produces a `cache_error`. The
adapter reports the failure to a PSR-3 logger instead, and the pools are given the cache log - so
a store that is down is a run of `pool_error` beside the misses, not silence. Only the pool key is
known there, not the resource URI.

**`cdn_headers` shows what the response really carried**, including a CDN module's silent
default. A map with no lifetime header is a response that gave the CDN no lifetime directive.
Correlate its `surrogateKeys` with an `invalidate`'s `tags` to see whether a purge could reach
what the edge holds.

**A `conditional_request` closing `cache_hit{layer: etag}` is a 304** — the whole request
answered by the stored entry the validator names, without running the resource. It is the only
place a 304 appears. A request with a method other than GET or HEAD is not asked: it runs and
records no `conditional_request`.
Which question was asked depends on where the application put the check: `isNotModified($server)`
runs before routing and can only ask whether the validator is alive somewhere, so a validator a
client obtained for another URI satisfies it. `isNotModifiedFor($uri, $server)` asks whether the
validator was issued for the resource that was requested, which is the question RFC 9110 §13.1.2
poses; an application gets it by routing first, which costs a path match and not a resource run.

**A donut `cache_hit` reports the final layer.** Whether the page came from the cache or was
recomposed on the way out is inside the scope: a `refresh_donut` event means recomposed. A
`#[CacheableResponse]` page read after its child was purged is exactly that shape — the template it
kept makes the read a hit, and the recomposition is what makes the page fresh.

## Worked example

From `demo/run-dependency.php`, with durations and null fields left out — a PUT on a resource two
other resources embed:

```text
command {"method": "onPut", "annotations": []}
  purge {"uri": "page://self/dep/level-three"}
  invalidate {"tags": ["_dep_level-three_", "grp-_dep_level-three_"], "roPool": "invalidated", "cdn": "skipped"}
  get {"uri": "page://self/dep/level-three"}
    cache_policy {"uri": "page://self/dep/level-three", "expiry": "never", "resolvedTtl": 31536000}
    save_value {"uri": "page://self/dep/level-three", "tags": ["_dep_level-three_", "grp-_dep_level-three_"], "requestedTtl": 31536000, "saved": true}
    cache_miss {"layer": "resource"}
  command_result {"code": 200}
```

Read it in order:

1. A write ran: `onPut`, driven by `CommandInterceptor`. `annotations` is empty, so no
   `#[Refresh]`/`#[Purge]` attribute chose the target — the command refreshed its own URI. When an
   attribute does choose one, each entry is `{"class": "…\\Annotation\\Refresh", "uri": "app://self/refresh-dest{?id}"}`:
   the class says which attribute, the uri says its target, and `{?id}` is the URI template whose
   parameters come from the command's own arguments.
2. The `invalidate` follows a `purge` and has no marker before it, so it is a real invalidation.
   Its first tag is the child's URI tag, which is also the surrogate key its two parents were
   stored under - this single event is what makes the embedding resources stale.
3. The nested `get` is the refresh, and it is a scope of its own: the resource really ran
   (`cache_miss{layer: resource}`) and was stored (`saved: true`). The purge had emptied the slot,
   so the write records no `pre_write_cleanup` and no second `invalidate`.
4. `cdn: skipped`: no purger is configured here. On a CDN-backed app it would read `purged`, and a
   `failed` would mean the local pool was cleared while the edge was not.
5. `command_result{code: 200}` closes it. A 4xx here with no `invalidate` above would be the
   record of a failed write correctly busting nothing.

## Finding the session

A session carries **no clock and no request id**. `LogJson`'s JSON is `$schema`, `log`
and `links` — nothing else. So correlating a session with one customer request is the host's job,
not the log's:

| | What identifies a session |
|---|---|
| `DevQueryRepositoryLogModule` | the file name, UTC to the microsecond (`20260816-120000-123456.json`), and `latest.json` for the request that just ran |
| `ProdQueryRepositoryLogModule` | nothing inside the line. The collector's own line timestamp is the only clock, and there is no request id to join on |
| Need a request id? | decorate `LogWriterInterface` and add it to the line — the same seam used for scrubbing and rate-limiting |

**A production log holds only what the retention policy kept.** Healthy reads and read-side outages
are dropped, so a session that is not there may have been dropped rather than never have happened.
What it supports are positive statements about the categories it keeps: "we invalidated these tags"
is supportable, "no invalidation ran" is not. In development, where every session is written,
absence does mean the code decided not to act — that is where the "no silent paths" property holds.

## Where it goes

| | Destination | Policy |
|---|---|---|
| `DevQueryRepositoryLogModule` | one file per session + `latest.json` | everything |
| `ProdQueryRepositoryLogModule` | one JSON line per session to `php://stdout` or a file | mutations, effects that did not happen, an optional sample |
| | `sampleRate: N` keeps 1 healthy session in N (`0` = none). A retained session measured 3.9 KB median, 21 KB worst case across the demos, against 698 B for a pure hit | |
| | Under PHP-FPM `php://stdout` reaches the pool's output only with `catch_workers_output = yes`; in a container it goes to the collector. Transport, rotation and retention are the host's | |
| `PsrLogWriter` | the app's PSR-3 logger, tree in `context['log']` | whatever writer it wraps |

A session carries request URIs **with their query strings** (a write that cannot address its own key is recorded without its query), the client's `If-None-Match`, cache
tags, CDN header values and raw exception text. Treat a written session as an application log:
`LogFileWriter` creates 0700 directories and 0600 files. To scrub or rate-limit, decorate
`LogWriterInterface` — that is the seam, and it is also the answer to a pool outage, during which
every request emits `cache_error` and retention rises to 100%.

Decorating changes what the bound writer gets. To hand each session to one more destination, add a
writer to the `LogWriterInterface` set instead: the log module flushes once and passes the same session to
the bound writer, then to each added writer in the order added; a writer that throws is reported to
`error_log()` and the rest still get the session. An added writer gets every session unfiltered —
the retention policy and any decorator apply to the bound writer only — so it scrubs and samples for
itself.

```php
MultiBinder::newInstance($this, LogWriterInterface::class)->addBinding()->to(EventStoreWriter::class);
$this->bind(EventStoreWriter::class); // a compiled injector builds only bound classes (ray-di/Ray.Compiler#148)
```

## Pointers

- Guarantees and boundaries: [what-the-log-proves.md](what-the-log-proves.md)
- Why it records everything, and what it costs: [why-the-log-records-everything.md](why-the-log-records-everything.md)
- Per-context schemas: [schemas/context/](schemas/context/)
- Self-verifying demos: `demo/run.php`, `demo/run-donut.php`, `demo/run-dependency.php`, `demo/run-degraded.php`
