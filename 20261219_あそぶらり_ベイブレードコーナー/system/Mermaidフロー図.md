# BEYBLADE X イベント管理アプリ Mermaidフロー図（第11版）

- 版：第12版（v1.0.0 運用版）
- 更新日：2026年12月16日
- 対応資料：BEYBLADE X イベント管理アプリ CSV設計書（第12版・v12実装準拠）

このファイルには、アプリ全体・参加者受付・シュートパワー測定（BLE／空撃ち1値制限／復旧）・連勝バトル記録・BLE受信ログ連携・CSVおよび補助JSON保存先のフロー図を収録する。Mermaidに対応したMarkdownエディタやプレビュー環境で表示できる。

## 1. アプリ全体の処理フロー

```mermaid
flowchart TD
    A["アクセス開始"] --> B{"アクセス先画面"}

    B -- "総合管理画面 (admin/)" --> C1{"他で管理画面が起動中？"}
    C1 -- "はい" --> C2["重複起動ブロック表示（force切替可）"]
    C1 -- "いいえ" --> D1["events.csv 整合性検証・読込"]
    D1 --> E1{"現在のイベントはある？"}
    E1 -- "ない" --> F1["新規イベント作成・メイン設定"]
    E1 -- "ある" --> G1["開催中イベント読込"]
    F1 --> H1["総合管理画面メイン（イベント制御・イベント名/場所/説明変更・メイン切替・参加者受付・名前変更連動・ピッタリ賞設定）"]
    G1 --> H1

    B -- "シュートパワー入力 (shoot_power/)" --> D2{"同一IP・同一画面で既に起動中？"}
    D2 -- "はい" --> D2E["同一IP重複起動制御（別IPなら起動可・切替可）"]
    D2 -- "いいえ" --> M["シュートパワー入力画面（最大5賞設定・配置維持・何投目/日時表示）"]

    B -- "連勝バトル入力 (win_streak/)" --> D3{"同一IP・同一画面で既に起動中？"}
    D3 -- "はい" --> D3E["同一IP重複起動制御（別IPなら起動可・切替可）"]
    D3 -- "いいえ" --> O["連勝バトル入力画面"]

    H1 --> P1["participants.csv（名前のみ入力・No.自動採番・名前変更連動） / events.csv / exact_targets.json"]
    M --> P2["shoot_power.csv / exact_targets.json（最大5賞・既定「ピッタリ」）"]
    O --> P3["win_streak.csv"]

    P1 --> Q["PHP API（flock排他制御＋一時ファイル検証置換＋activity_version更新）"]
    P2 --> Q
    P3 --> Q

    Q --> S{"保存成功？（自動リトライ最大3回含む）"}
    S -- "はい" --> T["保存完了応答・画面表示更新"]
    S -- "いいえ" --> U["エラー表示・手動再試行"]
    U --> Q

    T --> V["サイネージ (signage/)"]
    V --> W1["1500ms間隔で変更検知（mode=watch / activity_version.json）し変化時に mode=full 取得"]
    V --> W2["測定中数値取得（updated_at最新1件のみ抽出・固定高レイアウト維持）"]
    W1 --> X["TOP3ランキング再計算（同点時は最新1名＋記録日時表示・右上『詳細内訳をすべて開く』localStorage連動）・完了済みピッタリ賞判定（達成者を讃えよ！・賞名/投目/日時・60s固定テロップ・共通絵文字）"]
    X --> Y["サイネージ画面自動更新（手動更新ボタンなし）"]
    W2 --> Y

    H1 --> AA{"イベント終了？"}
    AA -- "いいえ" --> H1
    AA -- "はい" --> AB["イベント終了処理"]
    AB --> AC["CSV一式と exact_targets.json を backups/ に保存（再編集時は上書き不可）"]
    AC --> AD["events.csv を finished に更新・現在イベント解除"]
```

## 2. 参加者受付・名前変更（エントリーNo.自動採番・記録連動）フロー

```mermaid
flowchart TD
    A["受付スタッフ：参加者名（ブレーダー名）のみ入力"] --> B["登録ボタン押下"]
    B --> C["PHP API (participants.php) で flock 排他ロック取得"]
    C --> D["participants.csv の既存最大連番＋1 を算出"]
    D --> E["participant_id (p_000001) と entry_number (001) を自動採番"]
    E --> F["一時ファイル書込・整合性検証・本ファイル置換・activity_version更新"]
    F --> G{"保存成功？"}
    G -- "いいえ" --> H["エラー表示・手動再試行"]
    H --> B
    G -- "はい" --> I["採番されたNo.を画面通知・参加者一覧更新"]

    I --> J{"登録後に名前変更？"}
    J -- "はい" --> K["participants.php (action=rename) で participants.csv と shoot_power.csv / win_streak.csv の該当名前を連動更新・activity_version更新"]
    K --> I
```

## 3. シュートパワーの測定・BLE受信／空撃ち1値制限・復旧フロー

```mermaid
flowchart TD
    A["シュートパワー入力画面表示（IPセッション検証OK・測定開始/賞設定配置維持）"] --> B{"自IPの未確定（in_progress・非削除）あり？"}
    B -- "はい" --> C["復旧モーダル表示（自動BLE再開なし・新規startは409ブロック）"]
    C --> D{"復旧アクション"}
    D -- "取消" --> E["status=cancelled で保存"]
    D -- "確定" --> F["MAX値計算・status=completed で保存"]
    D -- "再開" --> G["既存 entry_id と測定済み値を引継（settle/cooldownリセット）"]
    D -- "削除/復元" --> G2["is_deleted 更新で保存"]

    B -- "いいえ" --> H["参加者を選択・測定開始"]
    H --> I{"BEYBLADE_TOOL01 接続済み？"}
    I -- "いいえ" --> I2["未接続確認ダイアログ（手入力モード開始／セッション中はBLE接続ボタンをロック）"]
    I -- "はい" --> J["BLE通知購読（UUID 55c40000-... 対象・1500ms settle期間設定）"]
    G --> J
    I2 --> K

    J --> K["測定待機（1〜3回目・シュート可否インジケータ更新）"]
    K --> L{"入力経路"}
    L -- "手入力送信" --> M["record_shot 送信"]
    L -- "BLE通知受信" --> B1["a0状態通知同期／分割パケット連結して b0..b7（136B）再構成・最新スロットRPM抽出"]

    B1 --> B2{"測定中（in_progress）かつ 3回目未満？"}
    B2 -- "いいえ（待機中 または 3回完了・未確定の空撃ち）" --> DF1{"1500ms settle内 または 3500ms空撃ちクールダウン内？"}
    DF1 -- "はい" --> DF2["空撃ち値としては無視（連続通知重複防止）"]
    DF1 -- "いいえ" --> DF3["1回の空撃ちにつき1値のみ出力（isDryFire=true）→ ble_debug へ送信"]

    B2 -- "はい" --> B3{"settle/保存中/3500msクールダウン/同一値短時間再送/比率外れ値？"}
    B3 -- "はい" --> B4["破棄（2重保存・紐巻き戻し誤登録防止）"]
    B3 -- "いいえ" --> M

    M --> N["shoot_power.csv へ保存（flock排他制御＋自動リトライ＋activity_version更新）"]
    N --> O{"保存成功？"}
    O -- "いいえ" --> P["エラー表示・手動再試行"]
    P --> N

    O -- "はい" --> Q["ble_debug へ記録済通知（mark_recorded）＋MAX値算出"]
    Q --> R{"3回目完了 または 途中確定？"}
    R -- "続行" --> K
    R -- "確定" --> S["MAX値計算・status=completed で保存・activity_version更新"]
    S --> T["TOP3ランキング再計算（No.名前下に日時表示）・完了済み記録を対象に最大5賞判定（賞名/投目/日時・共通絵文字）"]
    T --> U["サイネージ watch検知経由で自動反映（達成者を讃えよ！・60s固定テロップ・詳細一括開閉設定を維持）"]
```

## 4. 連勝バトルの記録フロー（別IP複数端末対応）

```mermaid
flowchart TD
    A["連勝バトル入力画面表示（IPセッション検証OK）"] --> B["参加者を選択・自動採番されたエントリーNo.確認"]
    B --> C["連勝数を入力"]
    C --> D["記録内容を確認"]
    D --> E["win_streak.csv に保存（flock排他制御・client_ip記録・activity_version更新）"]
    E --> F{"保存成功？（自動リトライ最大3回含む）"}
    F -- "いいえ" --> G["エラー表示・手動再試行"]
    G --> E
    F -- "はい" --> H["TOP3ランキング再計算（最新1名＋記録日時表示）・activity_version更新"]
    H --> I["サイネージ watch検知経由で自動反映（詳細一括開閉設定を維持）"]

    I --> J{"記録の修正・取消・復元？"}
    J -- "修正" --> K["既存記録を編集（record_id維持）"]
    J -- "取消" --> L["論理削除（is_deleted=true）"]
    J -- "復元" --> M["論理削除解除（is_deleted=false）"]
    K --> E
    L --> E
    M --> E
```

## 5. CSV・補助JSON・ブラウザ連携データの保存先

```mermaid
flowchart TD
    A["data フォルダ"] --> B["events.csv（イベント名/場所/説明変更・開催場所・説明・メイン切替・状態を一元管理）"]
    A --> C["events フォルダ"]
    A --> D["backups フォルダ（終了時スナップショット・再編集時上書き不可）"]
    A --> L1["locks フォルダ（flockロック／active_screens.json）"]

    C --> E["イベント別フォルダ（evt_YYYYMMDD）"]
    E --> F["participants.csv（entry_number 自動採番・名前変更・論理削除対応）"]
    E --> G["shoot_power.csv（client_ip・is_deleted含む）"]
    E --> H["win_streak.csv（client_ip・is_deleted含む）"]
    E --> J1["exact_targets.json（最大5賞の賞名・目標値・既定「ピッタリ」）"]
    E --> J2["activity_version.json（BEYBLADE_APP更新検知バージョン）"]

    D --> I["イベント終了時のバックアップ"]
    I --> J["participants.csv"]
    I --> K["shoot_power.csv"]
    I --> L["win_streak.csv"]
    I --> K2["exact_targets.json"]

    BR["ブラウザ連携（BroadcastChannel / localStorage）"] --> BR1["beyblade_ble_debug_logs_v1（ble_debug/ 受信ログ・記録済/空撃ち1件強調）"]
    BR --> BR2["bey_signage_open_all_details（signage/ 詳細内訳一括開閉状態）"]
```

## v11 主な反映ポイント

- **最大5個の賞名・目標値対応（`exact_targets.json`・`shoot_power/`・`signage/`）：** 最大5件まで賞の名前と目標値を設定・保存でき、賞名の未入力時はプレースホルダー（薄字「ピッタリ」）を表示しつつデフォルト `"ピッタリ"` を適用。「ピッタリ賞 達成者」およびサイネージ「ピッタリ賞（達成者を讃えよ！）」では賞名・何投目か・日時を表示。
- **絵文字ルールと番号重複防止（`shoot_power/`・`signage/`）：** 「ピッタリ」は `🎯` 固定、それ以外は色合いを分散させた5種 `['🔥', '💎', '🌟', '💜', '🍀']` を「ピッタリ」除外の連番で持ち回り割り当て。行削除や保存時も残存順に再整列し、測定画面とサイネージで絵文字を一致。達成者テロップの `No.` 前の余分な絵文字と測定画面の達成者バッジを削除。
- **サイネージテロップのゆっくり固定速度化（`signage/`）：** テロップのループ速度を `60s` 固定にして目がチカチカ・ジラジラしにくい表示に調整。
- **「測定開始」と「ピッタリ賞・目標値 設定」の配置入替と維持（`shoot_power/`）：** 左カラム・右カラムの並び順を入れ替え、測定開始後も配置が元に戻らないよう維持。
- **全画面レスポンシブデザイン対応（全6画面・`assets/app.js`）：** スマホや狭いウィンドウ幅でもフォーム・ボタン群・バッジ・ログが重なったりはみ出したりしないレイアウトを維持。
- **イベント変更での開催場所・説明更新対応（`admin/`・`api/events.php`）：** イベント変更（`action=rename`）時にイベント名・開催場所（`venue`）・説明（`description`）を更新・保存し、`activity_version.json` へ反映。
- **全画面ランキングでの記録日時表示（`assets/app.js`）：** サイネージ・シュートパワー入力画面・連勝バトル入力画面の共通ランキング描画において、各代表表示の `[No.XXX] 名前` 直下に該当記録の日時を表示。