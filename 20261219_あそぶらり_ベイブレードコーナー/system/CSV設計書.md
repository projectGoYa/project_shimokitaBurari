# BEYBLADE X イベント管理アプリ CSV設計書

- 版：第8版（v8実装反映版）
- 更新日：2026年12月14日
- 保存方式：CSV（およびイベント別補助JSON：`exact_targets.json`、`activity_version.json`）
- 実行環境：Windows PC（サーバー兼メイン端末） / MAMP（Apache・PHP） / 入力用サブ端末（別IP）
- 画面構成：HTML / CSS / JavaScript / PHP API

---

## 1. 目的と基本方針

BEYBLADE Xのイベントで、参加者・シュートパワー・連勝バトルの記録を管理し、ランキングおよびピッタリ賞・測定中状態をサイネージへ表示するWebアプリを構築する。

- データベースは使用せず、CSVファイルを基本保存先とする。
- ブラウザからCSVを直接操作せず、PHP API（`api/*.php`）を経由して読み書きする。
- イベントごとにデータを分離する。
- 画面は役割ごとに分離する（ポータル／総合管理画面・シュートパワー入力画面・連勝バトル入力画面・サイネージ）。
- **総合管理画面**は単一ロック（`admin` キー）で重複起動を制御する。また、イベント作成後の**イベント名変更**および登録済み参加者の**参加者名（ブレーダー名）変更（既存競技記録との連動更新）**に対応する。
- **シュートパワー入力画面・連勝バトル入力画面**は独立した画面とし、**異なるIPアドレス（別端末）からのアクセスであれば複数同時起動を許可**する（同一IP・同一画面種別の重複起動はセッションロックで制御し、必要に応じて引き継ぎ操作も選択可能とする）。
- 受付時の参加者登録は**参加者名（ブレーダー名）のみ**を入力し、**エントリーNo.はサーバー側で自動採番**する。
- サイネージは**`BEYBLADE_APP`（アプリ側）の更新検知（`activity_version.json` のバージョン／`event_id` 変化、`1500ms` 間隔の `mode=watch` 監視）**をベースに自動更新し、手動更新ボタンは廃止する。また、ヘッダー右上の**「詳細内訳をすべて開く」チェックボックス**により、同率順位の詳細内訳の一括開閉を切り替えられる（状態はブラウザの `localStorage` に保存し、リアルタイム更新時も維持する）。あわせてシュートパワー測定中の状態・数値表示枠（固定高レイアウト）を設け、**複数同時測定を許可したうえで最も新しく更新された（`updated_at` / `started_at` 最新・同率時は `entry_id` 降順）1件のみ**を表示・更新する。
- シュートパワーの指定数値一致判定（**ピッタリ賞**）に対応し、ターゲット数値（`exact_targets.json`）の設定および確定済み（`status='completed'`）記録からの該当者抽出・テロップ表示を行う（未設定時は未設定の旨を表示し、測定中のネタバレを防止する）。
- 記録の追加・変更時はCSVへ保存する。
- イベント終了時に、そのイベントのCSV一式（および `exact_targets.json`）をバックアップする。

## 2. フォルダ構成

```text
BEYBLADE_APP_v8_5/
├─ index.html
├─ admin/          # 総合管理画面（イベント・参加者・名前変更・全体統制）
├─ shoot_power/    # シュートパワー入力画面（別IP複数起動可）
├─ win_streak/     # 連勝バトル入力画面（別IP複数起動可）
├─ signage/        # サイネージ画面（表示専用・自動更新・詳細一括開閉設定）
├─ api/            # PHP API
│  ├─ csv_helper.php
│  ├─ session_lock.php
│  ├─ events.php
│  ├─ participants.php
│  ├─ shoot_power.php
│  ├─ win_streak.php
│  └─ signage.php
├─ assets/         # 共通JS（app.js 等）
└─ data/
   ├─ events.csv
   ├─ locks/
   │  └─ active_screens.json
   ├─ events/
   │  ├─ evt_20261219/
   │  │  ├─ participants.csv
   │  │  ├─ shoot_power.csv
   │  │  ├─ win_streak.csv
   │  │  ├─ exact_targets.json
   │  │  └─ activity_version.json
   │  └─ evt_20270110/
   │     ├─ participants.csv
   │     ├─ shoot_power.csv
   │     ├─ win_streak.csv
   │     ├─ exact_targets.json
   │     └─ activity_version.json
   └─ backups/
      └─ evt_20261219/
         ├─ participants.csv
         ├─ shoot_power.csv
         ├─ win_streak.csv
         └─ exact_targets.json
```

`events.csv` は全イベントの台帳。`events/` 配下にはイベントごとの記録およびイベント補助JSON（`exact_targets.json`、`activity_version.json`）を保存する。`backups/` にはイベント終了時点のCSV一式（および `exact_targets.json`）を保存する。

## 3. CSV共通仕様

| 項目 | 仕様 |
|---|---|
| 文字コード | UTF-8 BOM付き（読み込み時はBOMを除去してパース） |
| 区切り文字 | カンマ（`,`） |
| ヘッダー | 1行目に列名を記載し、読み込み時に完全一致を検証 |
| 改行 | CRLF（`
`）を基本 |
| 日時 | ISO 8601形式（`Asia/Tokyo` タイムゾーン、`format('c')`） |
| 真偽値 | `true` / `false` |
| 未入力 | 空欄（`''`） |
| 数値 | 半角数字（整数項目は `^\d+$` で検証） |
| ID・連番 | 既存最大連番＋1（ゼロ埋め6桁、例：`p_000001`、`sp_000001`、`sess_000001`、`ws_000001`）で採番し、削除後も再利用しない |

CSVの読み書きはPHP側で行う。書き込み時は排他ロック（`acquireLock` / `flock`）、一時ファイル（`.tmp.<pid>.<uniqid>`）への書き込み、書き込んだ一時ファイルの読み込み整合性検証（`readCsvValidated`）、本ファイルへの置換（`rename`）を行い、各読み書きで最大3回の自動リトライを行う。

## 4. events.csv

全イベントの情報（開催場所・説明を含む）と状態を一元管理する。

| 列名 | 内容 |
|---|---|
| `event_id` | イベントID |
| `event_name` | イベント名 |
| `event_date` | 開催日（`YYYY-MM-DD`） |
| `venue` | 開催場所 |
| `description` | 説明・備考 |
| `status` | イベント状態 |
| `is_current` | 現在のイベントか（`true` / `false`） |
| `created_at` | 作成日時 |
| `started_at` | 開始日時 |
| `paused_at` | 一時停止日時 |
| `resumed_at` | 再開日時 |
| `ended_at` | 終了日時 |
| `backup_created` | バックアップ作成済みか（`true` / `false`） |
| `backup_created_at` | バックアップ作成日時 |

### イベントID

開催日を基準に採番する。同じ日に複数イベントを作成する場合は末尾に `_2`、`_3` などの連番を付ける（例：`evt_20261219`、`evt_20261219_2`）。

- `evt_20261219`
- `evt_20261219_2`
- `evt_20261219_3`

翌日は連番をリセットする。

### イベント状態

| 値 | 意味 |
|---|---|
| `scheduled` | 開催前 |
| `active` | 開催中 |
| `paused` | 一時停止 |
| `finished` | 終了 |

### イベント運用ルール

- イベント作成時（`create`）にイベント用フォルダと3種類のCSV（`participants.csv`、`shoot_power.csv`、`win_streak.csv`）および `exact_targets.json`、`activity_version.json` を初期化する。
- イベント名と開催日（`YYYY-MM-DD`）は必須。開催場所（`venue`）と説明（`description`）は任意とし、`events.csv` に集約して保存する。
- 作成後も総合管理画面の「イベント名変更」（`events.php` の `action=rename`）からイベント名を変更でき、`activity_version.json` も更新してサイネージ等へ即座に反映する。
- 同時に `is_current=true` となるイベントは1件だけにする。
- メインイベントの切替（`set_main`）に対応し、指定イベントを `is_current=true`（および必要に応じて `active`）に設定する。
- イベント終了時（`status=finished`）に `is_current=false` とし、`ended_at` を記録する。
- 終了時点で `backups/<event_id>/` が未作成の場合のみ、CSV一式と `exact_targets.json` をバックアップし、`backup_created=true` と `backup_created_at` を記録する。
- 終了後に過去イベントを再編集（`reedit_mode` 指定時）しても、終了時バックアップは上書きしない。
- 終了済みイベントへの更新系API呼び出しは、`reedit_mode=true` が渡されない場合は `403` で拒否する。
- PCやMAMPが突然終了しても、イベントを自動的に終了扱いにしない。再起動後は `events.csv` から開催中イベント（`is_current=true`）を検出して続行できるようにする。

## 5. participants.csv

イベントごとの参加者情報を管理する。

| 列名 | 内容 |
|---|---|
| `participant_id` | 内部参加者ID（`p_000001`〜） |
| `entry_number` | エントリーNo.（自動採番：`001`, `002`...） |
| `name` | 参加者名 |
| `registered_at` | 登録日時 |
| `updated_at` | 更新日時 |
| `is_deleted` | 論理削除フラグ（`true` / `false`） |
| `deleted_at` | 削除日時 |

### 参加者ルール

- 受付画面からの入力項目は**参加者名（`name`）のみ**とする。
- 参加者IDはイベント内で一意とし、既存最大連番＋1の `p_000001` 形式で自動採番する。
- エントリーNo.（`entry_number`）は手入力せず、排他ロック下でイベント内の既存最大連番＋1（ゼロ埋め3桁：`001`, `002`, `003`...）を自動採番する。
- 登録後も総合管理画面の「名前変更」（`participants.php` の `action=rename`）で参加者名（ブレーダー名）を変更できる。変更時は `participants.csv` の `name`・`updated_at` に加え、同一イベント内の `shoot_power.csv` および `win_streak.csv` に記録済みの該当 `participant_id` の `participant_name` も排他ロック下で連動更新し、`activity_version.json` をインクリメントする。
- イベント間で参加者名簿を共有しない。
- 削除は物理削除ではなく論理削除（`is_deleted=true`、`deleted_at` 記録）とする。
- 削除済み参加者のエントリーNo.は別人に再利用せず、次回登録時は既存最大連番＋1で採番する。
- 復元（`restore`）時は元の `participant_id` とエントリーNo.を維持し、`is_deleted=false`、`deleted_at=''` に戻す。
- 通常の参加者一覧には削除済み参加者を表示しない（`include_deleted=1` で取得可能）。
- 競技記録は `participant_id` を参照し、記録時点の名前（および参加者名変更時の連動更新後の名前）とエントリーNo.も保持する。

## 6. shoot_power.csv

シュートパワーの1回の挑戦を1行で記録する。最大3回分の測定値を横並びで保存する。

| 列名 | 内容 |
|---|---|
| `entry_id` | 挑戦記録ID（`sp_000001`〜） |
| `participant_id` | 内部参加者ID |
| `entry_number` | エントリーNo. |
| `participant_name` | 記録時点（および名前変更反映後）の参加者名 |
| `session_id` | 測定セッションID（`sess_000001`〜） |
| `client_ip` | 測定端末IPアドレス |
| `status` | 記録状態 |
| `shot1_value` | 1回目の測定値 |
| `shot1_at` | 1回目の測定日時 |
| `shot2_value` | 2回目の測定値 |
| `shot2_at` | 2回目の測定日時 |
| `shot3_value` | 3回目の測定値 |
| `shot3_at` | 3回目の測定日時 |
| `attempt_count` | 測定回数（`0`〜`3`） |
| `max_value` | 最高測定値 |
| `started_at` | 挑戦開始日時 |
| `completed_at` | 挑戦確定日時 |
| `updated_at` | 更新日時 |
| `is_deleted` | 論理削除フラグ（`true` / `false`） |
| `deleted_at` | 削除日時 |

### IDと状態

- `entry_id` は既存最大連番＋1の `sp_000001` 形式で採番する。
- `session_id` は既存最大連番＋1の `sess_000001` 形式で採番する。
- いずれもファイルロック下で既存レコードの最大連番から採番し、削除・取消後も再利用しない。

| `status` | 意味 |
|---|---|
| `in_progress` | 測定中 |
| `completed` | 確定済み |
| `cancelled` | 取消済み |

### 測定ルール

- 1回の挑戦につき最大3回まで測定できる。測定値は1以上の整数とする。
- 複数端末（別IP）からの同時測定を許可するため、**同一IPにつき同時に許可する未確定（`is_deleted=false` かつ `status=in_progress`）記録は1件まで**とし、自端末に未確定レコードがある状態で新規測定を開始しようとした場合は `409` エラーとする。
- `max_value` は測定値の最大値から自動計算し、画面から直接編集できない。
- 1回以上測定していれば、途中でも記録を確定（`complete`）できる（0回での確定は不可）。
- 測定中記録の取消（`cancel`）により `status=cancelled` とする。また、論理削除（`delete`）および復元（`restore`）に対応する。
- 同じ参加者の再挑戦は新しい行として追加する。
- ランキング対象はイベント内の `is_deleted=false` かつ `status=completed` の記録。
- ランキングルールは「8. ランキング表示の共通仕様」に従う。
- **ピッタリ賞判定:** イベントごとに設定されたターゲット数値（`exact_targets.json`）に対し、論理削除されていない確定済み（`is_deleted=false` かつ `status='completed'`）記録の `shot1_value`〜`shot3_value` が一致するかを判定し、完了日時・ID降順で返却する（測定中データのネタバレ防止のため `completed` のみを対象とする）。

### 保存・復旧ルール

- 測定値を1つ取得（`record_shot`）するたびにCSVへ保存し、イベントの更新バージョン（`touchEventActivity`）を更新する。
- 画面起動・再起動時に自IPの `in_progress` 記録（`my_in_progress`）や全体の `in_progress` 一覧（`in_progress_all`）を取得できる。
- 復旧画面／操作では「測定を再開する」「ここまでの記録で確定する」「取消（`cancelled`）にする」（および削除／復元）を選択できるようにする。起動時にBLE測定を自動再開しない。
- 再開時は担当者がベイバトルパスの接続を確認したうえで、同じ `entry_id` と測定済み値を引き継ぐ。
- 電源断直前の操作が必ず保存されることまでは保証できない。

## 7. win_streak.csv

連勝バトルの1回の記録を1行で保存する。対戦ごとの勝敗ログは保存せず、連勝終了時に連勝数を入力する。

| 列名 | 内容 |
|---|---|
| `record_id` | 連勝記録ID（`ws_000001`〜） |
| `participant_id` | 内部参加者ID |
| `entry_number` | エントリーNo. |
| `participant_name` | 記録時点（および名前変更反映後）の参加者名 |
| `win_count` | 連勝数（1以上の整数） |
| `client_ip` | 入力端末IPアドレス |
| `recorded_at` | 記録日時 |
| `updated_at` | 更新日時 |
| `is_deleted` | 論理削除フラグ（`true` / `false`） |
| `deleted_at` | 削除日時 |

### 連勝記録ルール

- 記録IDは既存最大連番＋1の `ws_000001` 形式で採番する。イベント内で一意とし、再利用しない。
- 異なるIP（別端末）の連勝バトル入力画面から同時に記録を追加できる。
- 連勝終了時に1行追加（`add`）する。
- 同じ参加者の再挑戦は新しい記録として追加する。
- 過去記録は物理削除しない。
- 修正（`edit`）時は既存行を直接更新し、`record_id` は維持する。修正履歴は保持しない。
- 取消時は論理削除（`is_deleted=true`）し、通常一覧・ランキングから除外する。
- 取消済み記録は復元（`restore`）可能とする。
- ランキングルールは「8. ランキング表示の共通仕様」に従う。

## 8. ランキング表示の共通仕様（シュートパワー・連勝バトル共通）

シュートパワー（`completed` かつ非削除記録の `max_value` 降順）および連勝バトル（非削除記録の `win_count` 降順）は、`buildGroupedRanking` およびフロントエンドの `BeyApp.renderRankingGroups` により以下のルールでランキングを計算・表示する。

- **順位算出:** スコアの降順で並べ、同点は同順位とする（例：1位、2位、2位、4位）。同点時に日時による優劣は付けない。
- **複数記録の扱い:** 同一参加者の複数記録もランキング対象とする。
- **表示件数:** サーバー側では5件目（インデックス4）のスコアをカットオフとして同点グループを形成し、サイネージ側では `maxRank: 3` を指定して1〜3位グループを表示する。
- **同点代表表示（最新1名）:** 同点グループ内では日時（`completed_at` / `updated_at` / `started_at` または `recorded_at` / `updated_at`）および連番IDの降順で並べ替え、**順位の横には最も新しく更新された1名（`[No.XXX] 名前`）のみを表示**し、同率バッジ（`同率X位（N名・最新1名表示）`）を付与する。
- **折りたたみ・一括開閉制御:** 複数件ある場合、個別内訳（`items`）は `<details>` 要素に格納し、通常画面の初期状態は閉じた状態（`openOnMultiple: false`）とする。サイネージ画面では `forceOpenDetails` オプション（ヘッダー右上の「詳細内訳をすべて開く」チェックボックスと連動）により、全順位の詳細内訳を一括で開いた状態／閉じた状態に固定して描画できる。
- **計算タイミング:** 順位はCSVに保存せず表示／API応答時に計算し、記録の追加・確定・修正・取消・復元のたびに再計算する。

## 9. 画面構成と同時起動・アクセス制御

### 9.1 総合管理画面（`admin/`）

- **起動制限:** `session_lock.php` により `screen=admin` は単一セッションキー（`admin`）で管理し、他タブ／他端末からのアクセスは `409`（`locked_by_other`）でブロックする（明示的な `force` 引き継ぎに対応）。
- **主な機能:**
  - イベントの作成・イベント名変更（`rename`）・メイン設定（`set_main`）・開始／一時停止／終了（`set_status`）・過去イベントの再編集モード切替。
  - 参加者の登録（参加者名のみ入力・エントリーNo.自動採番）・参加者名変更（`rename`：既存競技記録へも連動反映）・論理削除・復元。
  - 残存している `in_progress` 測定データの確定・取消・削除などの管理者復旧操作。
  - シュートパワーのピッタリ賞ターゲット数値設定（`set_exact_targets`）および該当者確認。

### 9.2 シュートパワー入力画面（`shoot_power/`）・連勝バトル入力画面（`win_streak/`）

- **独立画面と複数端末許可:** 総合管理画面とは別の専用画面として提供する。
- **IPベースの重複制御:** `session_lock.php` では `screen` と `client_ip` を組み合わせたキー（`<screen>:<client_ip>`）で管理し、**異なるIPアドレス（別端末）であれば複数同時起動を許可**する。同一IP・同一画面での重複起動は制限する。
- **通信・保存状態表示:** 保存完了、エラー、手動「再試行」ボタンを画面上に明示する。

### 9.3 サイネージ（`signage/`）

- 別のブラウザタブ・ウィンドウまたは表示専用端末で表示する。
- 現在のイベントのランキング（シュートパワー・連勝バトル TOP3）、測定中数値、ピッタリ賞情報を表示する。
- **自動更新（`BEYBLADE_APP` の更新検知）:** 手動更新ボタンは廃止。`1500ms` 間隔で `signage.php` の `mode=watch`（`since_version`、`since_event_id` 比較）を呼び出し、`activity_version.json` のバージョンまたはイベント変化を検知したときのみ `mode=full` を取得してランキング・ピッタリ賞・ライブ枠を同期再描画する。
- **詳細内訳の一括開閉設定:** ヘッダー右上（「最終更新」の左側）に**「詳細内訳をすべて開く」**チェックボックスを配置する。チェックON時はシュートパワー・連勝バトル双方の同率詳細内訳をすべて展開して表示し、OFF時はすべて折りたたんで表示する。選択状態はブラウザの `localStorage`（`bey_signage_open_all_details`）に保存し、リアルタイム更新やリロード後も維持する。
- **測定中数値の表示:** シュートパワーの測定中（`is_deleted=false` かつ `status=in_progress`）が複数端末で同時に進行している場合でも、**最も新しく更新された（`updated_at` 最新、同率時は `started_at` 最新・`entry_id` 降順）1件のみ**をピックアップして表示し、オフライン時・測定中ともに固定高（枠 `132px`・カード `76px`）を維持する。
- **ピッタリ賞の表示:** ターゲット数値が未設定の場合は未設定の旨を表示し、設定済みかつ達成者（`completed` のみ）がいる場合は横スクロールテロップで表示する。

## 10. 保存安全性・障害対応

- **ファイルロックとセッションロック:**
  - PHP側でタイムアウト付き `acquireLock`（`flock` 排他ロック `LOCK_EX | LOCK_NB`）により、複数端末からの同時書き込みやセッション更新を直列化する。
  - 画面セッションは `data/locks/active_screens.json` で管理し、`LOCK_TTL_SECONDS`（15秒）経過したハートビート切れセッションは自動期限切れとする。
- **アトミック書き込み:** CSVは一時ファイルへ書き込み、`readCsvValidated` で整合性を検証したうえで `rename` により本ファイルへ置き換える。
- **リトライ処理:** CSVの読み込み・書き込み処理で最大3回の自動リトライを行い、失敗時はエラーを返却して手動「再試行」を促す。
- **CSV整合性チェック:** 読み込み時にヘッダー列数・各行の列数・整数フィールド・真偽値フィールドを検証する。
- **バックアップ:** イベント終了時に `data/backups/<event_id>/` へCSV一式と `exact_targets.json` を保存し、終了後の再編集では上書きしない。
- **電源断時の挙動:** 突然の電源断時、保存完了前の最新操作は失われる可能性がある。

---

## 付録：実機検証時の確認メモ

- 本設計書（第8版）は `BEYBLADE_APP_v8` の実装に合わせて更新した版とする。
- ベイバトルパスとのBLE通信パケット仕様は実機接続時に取得データ形式を確認して組み込む。
