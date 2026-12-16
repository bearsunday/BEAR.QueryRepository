# BEAR.QueryRepository 1.21 アップグレードガイド

このガイドは `1.21` でアプリ開発者が最初に使う機能 — 環境変数ベースのストレージ選択、3 属性による宣言的依存（`#[Embed]`・`#[Link(rel: 'collection')]`・`#[DependsOn]`）、`AppSurrogateKeyModule` + `#[PurgeAll]` — から先にまとめ、挙動変更と低レイヤーの互換詳細は後半に置いています。

## 1. 依存の更新

```bash
composer require bear/query-repository:^1.21 --with-all-dependencies
```

必要要件：PHP `^8.2`、`ext-zlib`、`ray/di ^2.25`、`bear/resource ^1.36`、`bear/sunday ^1.10`、`ray/compiler ^1.17`（コンパイル利用時）、`symfony/cache ^6.4.12 || ^7.3 || ^8.0`（`StoragePdoModule` 利用時は `^8.2`）。

<details>
<summary><code>1.21.0</code> タグ作成前に <code>1.x</code> を先行検証する場合</summary>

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

エイリアスは `dev-1.x` ではなく `1.x-dev` を指定し、`composer update bear/query-repository --with-all-dependencies` を実行してください。

</details>

---

## 2. 環境変数で共有ストレージを選ぶ

`StorageRedisDsnModule` と `StorageMemcachedModule` は認証情報がコンパイル済み DI に埋め込まれるため非推奨になりました。`ProdModule` ではプロセス環境変数からランタイム解決するモジュールで既定のストレージ束縛を上書きしてください（Ray.Di の `install()` は先勝ちのため、`QueryRepositoryModule` と同一モジュールに書く場合は必ず `override()` を使います）：

```php
// Redis: 実行時に getenv('REDIS_DSN') を遅延接続で読む
$this->override(new StorageRedisEnvModule('REDIS_DSN'));

// Memcached: 実行時に getenv('MEMCACHED_SERVERS') を読む（例: "host1:11211,host2:11211"）
$this->override(new StorageMemcachedEnvModule('MEMCACHED_SERVERS'));

// PDO（symfony/cache ^8.2 必須）: 単一 SELECT 読み取り・物理タグ削除
$this->override(new StoragePdoModule('CACHE_PDO_DSN', 'CACHE_PDO_USER', 'CACHE_PDO_PASS'));
```

押さえておく点：

- **プロセス環境変数（`getenv()`）を使う**：`Ray\Di\EnvProvider` は `$_ENV` ではなく `getenv()` で読むため、サーバ環境変数または `putenv()` で設定してください。
- **`StoragePdoModule` の `$usernameEnv` / `$passwordEnv`**：`null` 以外の環境変数名を渡すと実行時に必須になります（未設定だとコンパイル時ではなく実行時に `EnvNotFound`）。SQLite やパスワード不要構成では `null` を渡してください。
- **ドライバ選択と資格情報の値**：DSN・パスワードの**値**は生成スクリプトに埋め込まれず実行時に差し替えられます。一方、`ProdModule` 内で `getenv()` を見て `StoragePdoModule` と `StorageRedisEnvModule` を分岐している場合、どのドライバを使うかはコンパイル時に決まるため、ドライバ切替時は再コンパイルしてください。
- **PDO テーブルと `prune()`**：`PdoTagAwareAdapter` は初回アクセス時に `cache_items` / `cache_tags` テーブルを遅延作成する（権限付与または事前作成が必要）ほか、期限切れ行と孤立タグ行を回収するため定期的に `prune()` を実行してください。

---

## 3. 3 つの属性でキャッシュ依存を宣言する

以下の属性は、リソースへのリクエストで働きます。あるリソースに依存するキャッシュは、そのリソースへの書き込みリクエスト（例：`PUT app://self/product?productCode=...`）で無効化されます。ドメインサービスが自分でデータベースに書き込む場合は、書き込みをそのリソース経由にするか、サービスを呼ぶ書き込みメソッドに `#[Purge]` を宣言してください。

### 3.1 `#[Embed]` — 子から親への依存伝播

キャッシュされた親リソースの構築中に実行された `#[Embed]` の子のうち、`body` が非 `null` または `ETag` / `Surrogate-Key` ヘッダを持つ子は、キャッシュ属性の有無にかかわらず自身の URI タグ・グループタグを親へ伝播し、子をパージすると親も無効化されます。`body` が `null` かつ `ETag`・`Surrogate-Key` のいずれもない 200 応答の子はスキップ（ログ上 `dependency_skipped`）され、親には伝播しません：

```php
#[Cacheable(expirySecond: 30)]
class Product extends ResourceObject
{
    #[Embed(rel: 'stock', src: 'app://self/product/stock{?productCode}')]
    public function onGet(string $productCode): static
    {
        // app://self/product/stock?productCode=... をパージすると、この Product も落ちる
        return $this;
    }
}
```

### 3.2 `#[Link(rel: 'collection', href: ...)]` — 行の書き込みで一覧を自動パージ

リソースの `onGet()` に `#[Link(rel: 'collection', href: ...)]` を付けると、そのリソースの書き込み（`onPut` / `onPost` / `onPatch` / `onDelete`）時に一覧 URI と、デフォルト値付き `onGet()` 引数だけが異なるクエリバリエーションが自動パージされます（各書き込みメソッドに `#[Purge]` を書く必要はありません）。必須 `onGet()` 引数でキーが分かれる一覧には素の `href` は届かないため、`href` テンプレートに必須引数を含めて（例：`app://self/products{?tenantId}`）書き込みリクエスト側からも渡してください：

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
        // app://self/products（デフォルト引数違いのバリエーション含む）を自動パージ
        return $this;
    }
}
```

- パスのみの `href`（例：`'/articles'`）にはコンテキストスキーム（`#[ContextScheme]`）が補完されます。
- テンプレート変数は、書き込みのレスポンスの body のトップレベルから先に読まれ、なければリクエストから読まれます。行を別の一覧へ移す書き込みでは、body が指す一覧だけがパージされます。移す前の値を body に返し、元の一覧に `#[Purge]` を付けてください（例：`#[Purge(uri: 'app://self/products?tenantId={old_tenant_id}')]`）。
- `#[Link(rel: 'collection', ...)]` は HAL の `_links` にも出力されます。リンク監査・ALPS 検証を回しているプロジェクトでは `rel="collection"` を許可対象として扱ってください。

### 3.3 `#[DependsOn(uri: ..., key: ...)]` — 一覧から各行への依存宣言

一覧リソースの `onGet()` で、行配列を持つトップレベル `$this->body` キーを `key` に指定します。各行から展開された URI タグが一覧キャッシュに付与され、1 行をパージするとその行を含む一覧だけが落ちます：

```php
#[Cacheable(expiry: 'short')]
class Products extends ResourceObject
{
    #[DependsOn(uri: 'app://self/product?productCode={productCode}', key: 'products')]
    public function onGet(string|null $nameKeyword = null, int $limit = 500): static
    {
        $this->body = ['products' => $rows]; // 各行が ['productCode' => ...] を持つ

        return $this;
    }
}
```

- **`1.20.0` の行クラス `#[DependsOn]` からの移行**：行クラス上に書いた `#[DependsOn]` は読まれなくなりました。一覧の `onGet()` へ移し `key: ...` を指定してください（そのまま残すと行更新時に一覧が古いままになります）。
- `#[DependsOn]` は `onGet()` メソッド属性です。戻り値 `$this->body` を優先して展開し、無い変数だけ `onGet()` 引数へフォールバックします。配列展開変数（`{?id*}` / `?id={ids*}`）にも対応しています。

---

## 4. アプリ全体の一括無効化（`AppSurrogateKeyModule` + `#[PurgeAll]`）

サイト基本情報・レイアウト・CSS/JS・税率・管理画面キャッシュクリアなど、全体に影響する書き込みを宣言的に一括パージします：

```php
// AppModule または ProdModule（QueryRepositoryModule の前後どちらに install しても可）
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

- `AppSurrogateKeyModule` 未インストール時は、書き込み実行前に `AppSurrogateKeyNotBound` を投げます。
- **初回導入時の注意**：`AppSurrogateKeyModule` を導入する前に保存済みのエントリにはアプリキーが付いていないため、`#[PurgeAll]` では消えません。初回デプロイ時に、サーバのキャッシュをクリアし（または `CacheVersionModule` のバージョンを上げ）、CDN のキャッシュもクリアしてください。バージョンを上げても CDN のキャッシュは消えません。
- サーバ側キャッシュは自動無効化されますが、CDN パージには `PurgerInterface` の束縛（`FastlyModule` 等）が必要です（デフォルトの `NullPurger` は CDN パージをスキップします）。
- `#[Cacheable]` / `#[CacheableResponse]` / `#[NoHttpCache]` / `#[Purge]` / `#[PurgeAll]` / `#[DependsOn]` を付けるリソースクラスは、Ray.Aop が織れるよう **`final` を付けないでください**。
- ユーザー別・認証済み・CSRF トークンを含むリソースには絶対に `#[Cacheable]` / `#[CacheableResponse]` を付けず、`#[NoHttpCache]` を付けてください。

---

## 5. デプロイ前に確認すべき挙動変更

1. **`ProdQueryRepositoryModule` 配下の Memcached**：`StorageMemcachedModule` がローカルキャッシュ（APCu/ファイル）を上書きして正しく Memcached を使うようになり、**バイナリプロトコル**で通信します。`CacheVersionModule` のバージョン分離も有効になりました（`{}()/\@:` は不可）。到達性・バイナリプロトコル対応・メモリ容量を確認してください。
2. **Redis（`StorageRedisDsnModule` / `StorageRedisEnvModule`）**：初回利用時の遅延接続（コンパイル時 Redis 不要、即時接続に戻すには `['lazy' => false]`）、デフォルト deflate 圧縮（無効化は `['enabled' => false]`）、全キーへの有限 TTL 付与（`maxmemory-policy volatile-lru` または `allkeys-lru` 推奨）に変わりました。
3. **到達不能時の挙動差**：PDO は GET を縮退（`cache_error` + `E_USER_WARNING`）しつつ直接書き込み・`invalidateTags()` で `CacheStoreException` を投げますが、Redis は `invalidateTags()` でも例外を投げず `pool_error` を記録して `false` を返します。
4. **書き込みメソッド限定と自動パージ**：`#[Purge]` / `#[Refresh]` / `#[RefreshCache]` は HTTP 書き込みハンドラ（`onPost` / `onPut` / `onPatch` / `onDelete`、大文字小文字不問）でのみ動作します（`onPostProcess()` 等は無視）。非キャッシュリソースへの書き込みも自身の URI キーを自動パージし、`ResourceObject` を返す必要があります（必須 `onGet()` 引数が欠けている場合は `purge_skipped` を記録）。
5. **`#[NoHttpCache]` の全ステータス適用**：200 だけでなくリダイレクトや 404 を含む全ステータスに `Cache-Control: private, no-store, no-cache, must-revalidate` が付きます（応答構築前に例外を投げた場合はエラーハンドラ側で制御されます）。
6. **ドーナツと JSON/HAL ページ**：テンプレート描画中の `CacheDependencyInterface::depends()` はドーナツテンプレートにタグ付けされなくなりました（依存は `body` トップレベルに埋め込んでください）。JSON/HAL 配下の `#[CacheableResponse]` / `#[DonutCache]` は `body` をシリアライズ保存するため、シリアライズ不能オブジェクトを含めないでください。
7. **セマンティックログスキーマ**：`command` から `source` が削除（`method` と `annotations` のみ）、`save_etag` と `invalidate.etagPool` が削除されました。
8. **`#[DependsOn]` の連鎖と `no-store`**：エントリは、依存先がさらに依存するもののタグも持ち（`#[ResourceParam]` で読んだリソースを含む）、そのどれへの書き込みでも無効化されます。それを読めないとき、たとえば依存先の `onGet()` が `#[CookieParam]` のような Web コンテキストの引数を取るときは、レスポンスに `Cache-Control: no-store` が付き、保存されません。キャッシュされるはずのページの `Cache-Control` を確かめてください。
9. **URI テンプレートの必須パラメータ**：`#[DependsOn]` / `#[Purge]` / `#[Refresh]` のテンプレートに、指定するリソースの必須 `onGet()` 引数が欠けていると、宣言を最初に読んだときに `TemplateLacksRequiredParameter` が投げられます。`#[DependsOn]` では宣言したリソースの GET で、`#[Purge]` / `#[Refresh]` では書き込みの実行前です。既定値のないクラス型の引数と、`#[Input]` オブジェクトの必須フィールドも必須に含まれます。`{?id*}` や `{+path}` のようにキーがリクエストごとに決まるテンプレートと、`app://self/{target}` のようにパスの変数がリソースを決めるテンプレートは検査されません。欠けている引数をテンプレートに足してください。

---

## 6. 詳細な内部互換情報（該当する場合のみ）

通常のアプリコードではほぼ触れない項目です。独自ストレージ・独自ログ・リフレクションテストがある場合のみ確認してください。

<details>
<summary>ETag プール削除・独自 <code>ResourceStorageInterface</code>・旧ログ API・内部名前空間</summary>

- **非推奨 ETag プール**：ETag はキャッシュ本体に保持されるようになりました。`StorageMemcachedEtagModule`、独自の `#[EtagPool]` 束縛、`ResourceStorageInterface::saveEtag()` 呼び出しを削除してください（代替不要）。`deleteEtag()` は URI タグでの `invalidateTags()` に置き換えてください。
- **独自 `ResourceStorageInterface` 実装**：`saveDonut()` は `bool` を返す必要があります（旧 `void`）。`hasEtag()` / `validatedEntry()` も保存済みエントリ自身から回答してください。
- **非推奨ログ API（`SafeSemanticLogger` / `LogSinkInterface` / `Log\Session`）**：プロセス単位のロガーに記録し `BEAR\QueryRepository\Log\LogFlush` で書き出す方式に変わりました。
  - PHP-FPM / CLI：`DevQueryRepositoryLogModule` / `ProdQueryRepositoryLogModule` はそのままシャットダウン時に書き出されます。
  - Swoole / RoadRunner：`#[CacheLog]` 付きで独自の `SemanticLoggerInterface` を束縛し、Injector から `LogFlush` を取ってリクエスト末尾で `$logFlush->flush($logger)` を呼んでください。
  - テストで `SafeSemanticLogger` を使っていた箇所：`new ProdQueryRepositoryLogModule('php://memory')`（または独自の `SemanticLoggerInterface`）に置き換えてください（`RR_MODE` 設定時や Swoole コルーチン内では `ProdQueryRepositoryLogModule` が `NullSemanticLogger` を返すため独自ロガーを束縛）。
  - `LogSinkInterface` / `#[EtagPool]` を検査する旧観測ハーネス：`LogFlush` 検査へ変更し `EtagPool` を削除してください。
- **名前空間・ディレクトリ整理**：Public API とトップレベルモジュールは `BEAR\QueryRepository\*` の FQCN を 100% 維持しています（トップレベルモジュールは `src/Module/` 配置、CDN モジュールの `FastlyModule` / `AkamaiModule` は引き続き `BEAR\QueryRepository\Cdn`）。AOP インターセプタは `BEAR\QueryRepository\Interceptor\*`（リフレクションテスト等は `'BEAR\QueryRepository\Interceptor\\'` へ更新）、`@internal` クラスは `BEAR\QueryRepository\Internal\*` へ移動し、`MatchQueryInterface` は `src-deprecated/` で非推奨化されました（1.x BC 維持）。
- **直接 `new` の回避**：`HttpCache` / `CliHttpCache` / `UriTag` / `EtagSetter` は直接 `new` せず Injector から取得してください。

</details>
