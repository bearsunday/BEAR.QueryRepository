# BEAR.QueryRepository 1.21 アップグレードガイド

このガイドは `1.20.x` から `1.21.x`（現在の `1.x`）へアップグレードする際の手順をまとめたものです。依存要件、必須の互換性対応、挙動変更の確認ポイント、および新機能の導入方法を順に確認できます。

## 1. 依存要件と Composer 更新

| パッケージ / 拡張 | 必要バージョン | 理由 |
|---|---|---|
| PHP | `^8.2` | — |
| `ext-zlib` | 必須 | Redis ストレージモジュールのデフォルト deflate 圧縮 |
| `ray/di` | `^2.25` | ランタイム環境変数解決用の `EnvProvider` |
| `bear/resource` | `^1.36` | ドーナツホールの `toUri()` フラグメント追跡 |
| `bear/sunday` | `^1.10` | `ServerContextInterface` の継承 |
| `ray/compiler` | `^1.17` | コンパイル済み DI 互換性（`<1.17` と conflict） |
| `symfony/cache` | `^6.4.12 \|\| ^7.3 \|\| ^8.0` | Redis 遅延接続（`StoragePdoModule` 利用時は `^8.2` 必須） |

### 正式リリース後（`1.21.0` タグ作成後）

```bash
composer require bear/query-repository:^1.21 --with-all-dependencies
```

### タグ作成前に `1.x` を先行検証する場合

`composer.json` に VCS リポジトリと `1.x-dev` エイリアスを追加します：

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

> 注意：`1.x` ブランチのエイリアスは `dev-1.x` ではなく **`1.x-dev`** を使います。

---

## 2. 必須の互換性対応

### 2.1 非推奨の ETag プール束縛を削除する

ETag はリソースキャッシュ本体に保存されるようになり、独立した ETag プールは読み書きされなくなりました。

- `StorageMemcachedEtagModule` のインストールを削除してください。
- 独自の `#[EtagPool]` 束縛を削除してください（参照されません）。
- `ResourceStorageInterface::saveEtag()` の呼び出しを削除してください（代替不要 — 保存済みエントリ自体が ETag を保持します）。
- `ResourceStorageInterface::deleteEtag()` の呼び出しは、URI タグによる `invalidateTags()` に置き換えてください。

### 2.2 カスタム `ResourceStorageInterface` 実装の更新

`ResourceStorageInterface::saveDonut()` の戻り値型が `void` から `bool` に変わりました：

```php
public function saveDonut(AbstractUri $uri, ResourceDonut $donut, int|null $ttl, array $headerKeys): bool
```

カスタム実装がある場合は、`hasEtag()` / `validatedEntry()` も保存済みエントリ自身から回答するようにしてください。

### 2.3 非推奨ログ API からの移行（`SafeSemanticLogger`・`LogSinkInterface`・`Log\Session`）

ログモジュールはプロセス単位のロガーに記録し、`BEAR\QueryRepository\Log\LogFlush` がシャットダウン時にフラッシュする方式に変わりました。以下は非推奨（`src-deprecated/Log/` へ移動し、DI 束縛なし）です：

- `Log\LogSinkInterface`, `Log\SessionStoreInterface`, `Log\ConcurrentRuntimeInterface`
- `Log\SafeSemanticLogger`, `Log\Session`, `Log\ProcessSession`, `Log\HostRuntime`, `Log\ShutdownFlush`

対応方法：

- **通常の PHP-FPM / CLI アプリ**：`DevQueryRepositoryLogModule` / `ProdQueryRepositoryLogModule` はそのまま動作し、シャットダウン時に自動で書き出されます。
- **常駐ランタイム（Swoole / RoadRunner）**：`#[CacheLog]` 付きで独自の `SemanticLoggerInterface` を束縛し、Injector から `BEAR\QueryRepository\Log\LogFlush` を取得してリクエスト末尾で `$logFlush->flush($logger)` を呼んでください。
- **テストで `#[CacheLog]` に `SafeSemanticLogger` を束縛していた箇所**：`new ProdQueryRepositoryLogModule('php://memory')`（または独自の `SemanticLoggerInterface` 実装）に置き換えてください（`RR_MODE` 設定時や Swoole コルーチン内では `ProdQueryRepositoryLogModule` が `NullSemanticLogger` を返すため、その環境では独自の `SemanticLoggerInterface` を束縛してください）。
- **観測用ハーネスやスキル**（旧 `bear-observe` の `harness/check.php` 等）：`LogSinkInterface` と `#[EtagPool]` の検査・束縛を削除してください。

### 2.4 名前空間・ディレクトリ整理への追従（`Interceptor\` / `Internal\`）

Public API クラスおよびトップレベルの公開モジュールは `BEAR\QueryRepository\*` の FQCN を 100% 維持しています（トップレベルモジュールは `src/Module/` に配置されていますが名前空間は変わりません。CDN モジュールの `FastlyModule` / `AkamaiModule` は引き続き `src/Cdn/`・`BEAR\QueryRepository\Cdn` 名前空間です）。

- **AOP インターセプタ**は `BEAR\QueryRepository\Interceptor\*` へ移動しました（`CacheInterceptor`, `CommandInterceptor`, `HttpCacheInterceptor`, `DonutCacheInterceptor`, `DonutCacheableResponseInterceptor`）。インターセプタの名前空間を検査するテストがある場合は `'BEAR\QueryRepository\Interceptor\\'` に更新してください。
- **`@internal` クラス**は `BEAR\QueryRepository\Internal\*` へ移動しました。内部クラスを直接参照・`new` していた場合は、公開インターフェース（`QueryRepositoryInterface`, `DonutRepositoryInterface`, `ResourceStorageInterface`, `UriTagInterface`, `EtagSetterInterface` 等）を Injector から取得してください。
- `MatchQueryInterface` は `@deprecated` になりました（`src-deprecated/` へ移動、1.x では BC 維持）。

### 2.5 公開クラスの直接 `new` をやめる

`HttpCache` / `CliHttpCache` は `ConditionalRequest` を受け取り、`UriTag` / `EtagSetter` も依存を引数に要求します。直接 `new` せず、Ray.Di の Injector から取得してください。

---

## 3. デプロイ前に確認すべき挙動変更

1. **`ProdQueryRepositoryModule` 配下の Memcached**
   - `StorageMemcachedModule` が `ProdQueryRepositoryModule` のローカルキャッシュを上書きして正しく Memcached を使うようになりました（以前は prod コンテキストで APCu / ファイルへフォールバックしていた場合があります）。
   - **バイナリプロトコル**で通信し、`CacheVersionModule` ごとにバージョン分離されます（バージョン文字列に `{}()/\@:` は使えません）。
   - デプロイ前に各サーバからの Memcached 到達性・バイナリプロトコル対応・メモリ容量を確認してください。
2. **`StorageRedisDsnModule` / `StorageRedisEnvModule` の Redis 挙動**
   - 初回利用時の**遅延接続**になりました（DI コンパイル時に Redis 不要、障害時は起動失敗ではなく `pool_error` を記録）。即時接続に戻すには `['lazy' => false]` を渡します。
   - デフォルトで **deflate 圧縮**されます（`ext-zlib` 必須）。無効化するには `$marshallingOptions` に `['enabled' => false]` を渡します。
   - タグを含め全キーに有限 TTL が付きます（`maxmemory-policy` は `volatile-lru` または `allkeys-lru` 推奨、`prune()` 不要）。
3. **書き込みメソッドのインターセプトと自動パージ**
   - 対象は HTTP 書き込みハンドラ（`onPost` / `onPut` / `onPatch` / `onDelete`、大文字小文字不問）のみです。`onPostProcess()` などの非書き込みメソッドに付けた `#[Purge]` / `#[Refresh]` / `#[RefreshCache]` は効かなくなるため、書き込みハンドラへ移してください。
   - キャッシュ属性のないリソースへの書き込みでも自身の URI キーが自動パージされ、戻り値は `ResourceObject` である必要があります（それ以外は `ReturnValueIsNotResourceObjectException`）。必須の `onGet()` 引数がクエリにない場合は自身のパージをスキップし、`purge_skipped` を記録します。
4. **`#[NoHttpCache]` の全ステータス適用**
   - 200 だけでなくリダイレクトや 404 を含む全ステータスに `Cache-Control: private, no-store, no-cache, must-revalidate` が付与されます。
5. **ドーナツキャッシュと `#[DependsOn]`**
   - テンプレート描画中に呼んだ `CacheDependencyInterface::depends()` はドーナツテンプレートにタグ付けされなくなりました。依存はページ `body` のトップレベルに埋め込んでください。
   - JSON / HAL レンダラ配下の `#[CacheableResponse]` / `#[DonutCache]` は `body` をシリアライズ保存するため、クロージャ等のシリアライズ不能オブジェクトを `body` に含めないでください。
   - `1.20.0` で追加された行クラス上の `#[DependsOn]` は読まれなくなりました。一覧リソースの `onGet()` へ移し、行配列を保持するトップレベル `body` キーを `key: ...` で指定してください（そのまま残すと行更新時に一覧が古いままになります）。
   - `onGet()` の `#[DependsOn]` は戻り値 `body` のキーを優先参照し、配列展開変数（`{?id*}`）に対応しました。
6. **セマンティックログスキーマ変更**
   - `command` エントリから `source` が削除され、`method` と `annotations` のみになりました。
   - `save_etag` エントリと `invalidate.etagPool` が削除されました。

---

## 4. 新機能（1.21）の導入（任意）

### 4.1 環境変数ベースのストレージモジュール（非推奨モジュールの後継）

`StorageRedisDsnModule` と `StorageMemcachedModule` は認証情報がコンパイル済み DI に埋め込まれるため `@deprecated` になりました。プロセス環境変数からランタイム解決する新モジュールへの移行を推奨します（`Ray\Di\EnvProvider` は `$_ENV` ではなく `getenv()` で読むため、プロセス環境変数または `putenv()` で設定してください）：

```php
// Redis: 実行時に getenv('REDIS_DSN') を読み込む（Ray\Di\EnvProvider）
$this->install(new StorageRedisEnvModule('REDIS_DSN'));

// Memcached: 実行時に getenv('MEMCACHED_SERVERS') を読み込む（例: "host1:11211,host2:11211"）
$this->install(new StorageMemcachedEnvModule('MEMCACHED_SERVERS'));

// PDO（symfony/cache ^8.2 必須）: 単一 SELECT 読み取り・物理タグ削除
// DSN・認証情報は getenv() で取得。孤立した cache_tags 行を回収するため定期的に prune() を実行してください。
$this->install(new StoragePdoModule('CACHE_PDO_DSN', 'CACHE_PDO_USER', 'CACHE_PDO_PASS'));
```

運用上の注意点：

- **`StoragePdoModule` の `$usernameEnv` / `$passwordEnv`**：`null` 以外の環境変数名を渡すと、実行時にその変数が必須になります（未設定だとコンパイル時ではなく実行時に `EnvNotFound`）。SQLite やパスワード不要構成では `null` を渡してください。
- **コンパイル済み DI でのドライバ選択と値変更**：DSN やパスワードの**値**は生成スクリプトに埋め込まれず実行時に差し替え可能ですが、`ProdModule` 内で `getenv()` を見て `StoragePdoModule` と `StorageRedisEnvModule` を分岐している場合、どのモジュールを使うかは**コンパイル時**に固定されます。ドライバを切り替える際は `var/tmp/` を削除して再コンパイルしてください。
- **到達不能時の挙動差と PDO DDL**：`PdoTagAwareAdapter` は初回アクセス時に `cache_items` / `cache_tags` テーブルを遅延作成する（権限付与または事前作成が必要）ほか、定期的な `prune()` 実行が必要です。到達不能時、PDO は GET を縮退（`cache_error` + `E_USER_WARNING`）しつつ直接書き込み・`invalidateTags()` で `CacheStoreException` を投げますが、Redis は `invalidateTags()` でも例外を投げず `pool_error` を記録して `false` を返します。

### 4.2 アプリ全体の一括無効化（`AppSurrogateKeyModule` + `#[PurgeAll]`）

サイト全体の設定変更などでアプリ全体のキャッシュを一括パージしたい場合に使います：

```php
// AppModule / ProdModule（QueryRepositoryModule の前後どちらに install しても可）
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

- `AppSurrogateKeyModule` 未インストール時は書き込み実行前に `AppSurrogateKeyNotBound` を投げます。
- サーバ側キャッシュは自動無効化されますが、CDN パージには `PurgerInterface` の束縛（`FastlyModule` 等）が必要です（デフォルトの `NullPurger` は CDN パージをスキップします）。

### 4.3 コレクション・行リストの宣言的依存

```php
// 行リソース：書き込み時にコレクション URI を自動パージ
#[Link(rel: 'collection', href: 'app://self/articles')]
public function onGet(int $id): static

// 一覧リソース：$this->body['articles'] の各行から依存 URI を展開
#[DependsOn(uri: 'app://self/article?id={id}', key: 'articles')]
public function onGet(): static
```

- 補足：`#[Link(rel: 'collection', ...)]` は HAL の `_links` にも出力されます。リンク監査・ALPS 検証を回しているプロジェクトでは `rel="collection"` を許可対象として扱ってください。

---

## 5. 適用後の確認チェックリスト

1. コンパイル済み DI / AOP キャッシュを削除（`rm -rf var/tmp/*`）。
2. 静的解析（`composer sa` / Psalm / PHPStan）を実行し、非推奨参照や `Internal\` / `Interceptor\` 参照がないか確認。
3. テストスイート全体（`prod` コンパイルコンテキスト含む）を実行。
4. `DevQueryRepositoryLogModule` 有効コンテキストで同一 GET を 2 回実行し、`cache_miss` → `cache_hit` がログファイルに書き出されることを確認。
