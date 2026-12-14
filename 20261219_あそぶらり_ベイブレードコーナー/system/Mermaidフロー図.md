# BEYBLADE X イベント管理アプリ Mermaidフロー図（更新版）

- 版：第8版（v8実装反映版）
- 更新日：2026年12月14日
- 対応資料：BEYBLADE X イベント管理アプリ CSV設計書（第8版）

このファイルには、アプリ全体・参加者受付・シュートパワー測定・連勝バトル記録・CSVおよび補助JSON保存先のフロー図を収録する。Mermaidに対応したMarkdownエディタやプレビュー環境で表示できる。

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
    F1 --> H1["総合管理画面メイン（イベント制御・イベント名変更・メイン切替・参加者受付・名前変更・ピッタリ賞設定・全体復旧）"]
    G1 --> H1

    B -- "シュートパワー入力 (shoot_power/)" --> D2{"同一IP・同一画面で既に起動中？"}
    D2 -- "はい" --> D2E["同一IP重複起動制御（別IPなら起動可・切替可）"]
    D2 -- "いいえ" --> M["シュートパワー入力画面"]

    B -- "連勝バトル入力 (win_streak/)" --> D3{"同一IP・同一画面で既に起動中？"}
    D3 -- "はい" --> D3E["同一IP重複起動制御（別IPなら起動可・切替可）"]
    D3 -- "いいえ" --> O["連勝バトル入力画面"]

    H1 --> P1["participants.csv（名前のみ入力・No.自動採番・名前変更連動） / events.csv / exact_targets.json"]
    M --> P2["shoot_power.csv / exact_targets.json"]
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
    W1 --> X["TOP3ランキング再計算（同点時は最新1名表示・右上『詳細内訳をすべて開く』設定で一括開閉）・完了済みピッタリ賞判定"]
    X --> Y["サイネージ画面自動更新（手動更新ボタンなし）"]
    W2 --> Y

    H1 --> AA{"イベント終了？"}
    AA -- "いいえ" --> H1
    AA -- "はい" --> AB["イベント終了処理"]
    AB --> AC["CSV一式と exact_targets.json を backups/ に保存"]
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

## 3. シュートパワーの測定・ピッタリ賞・復旧フロー（別IP複数端末対応）

```mermaid
flowchart TD
    A["シュートパワー入力画面表示（IPセッション検証OK）"] --> B{"自IPの未確定（in_progress・非削除）あり？"}
    B -- "はい" --> C["復旧モーダル/操作表示（新規startは409ブロック）"]
    C --> D{"復旧アクション"}
    D -- "取消" --> E["status=cancelled で保存"]
    D -- "確定" --> F["MAX値計算・status=completed で保存"]
    D -- "再開" --> G["既存 entry_id と測定済み値を引継"]
    D -- "削除/復元" --> G2["is_deleted 更新で保存"]

    B -- "いいえ" --> H["参加者を選択・新規セッション採番（client_ip記録）"]
    H --> I["ベイバトルパス接続確認"]
    G --> I

    I --> J{"接続OK？"}
    J -- "いいえ" --> I
    J -- "はい" --> K["測定開始（1〜3回目）"]

    K --> L["測定値入力・送信"]
    L --> M["shoot_power.csv へ保存（flock排他制御＋自動リトライ＋activity_version更新）"]
    M --> N{"保存成功？"}
    N -- "いいえ" --> O["エラー表示・手動再試行"]
    O --> M

    N -- "はい" --> P["MAX値算出・activity_version更新"]
    P --> Q{"3回目完了 または 途中確定？"}
    Q -- "続行" --> K
    Q -- "確定" --> R["MAX値を自動計算"]
    R --> S["status=completed で保存・activity_version更新"]
    S --> T["TOP3ランキング再計算・完了済み記録を対象にピッタリ賞判定"]
    T --> U["サイネージ watch検知経由で自動反映（詳細開閉設定を維持）"]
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
    F -- "はい" --> H["TOP3ランキング再計算（同点時は最新1名表示・詳細は初期閉じ）・activity_version更新"]
    H --> I["サイネージ watch検知経由で自動反映（詳細開閉設定を維持）"]

    I --> J{"記録の修正・取消・復元？"}
    J -- "修正" --> K["既存記録を編集（record_id維持）"]
    J -- "取消" --> L["論理削除（is_deleted=true）"]
    J -- "復元" --> M["論理削除解除（is_deleted=false）"]
    K --> E
    L --> E
    M --> E
```

## 5. CSV・補助JSONデータの保存先

```mermaid
flowchart TD
    A["data フォルダ"] --> B["events.csv（イベント名変更・開催場所・説明・メイン切替・状態を一元管理）"]
    A --> C["events フォルダ"]
    A --> D["backups フォルダ（終了時スナップショット・再編集時上書き不可）"]
    A --> L1["locks フォルダ（flockロック／active_screens.json）"]

    C --> E["イベント別フォルダ（evt_YYYYMMDD）"]
    E --> F["participants.csv（entry_number 自動採番・名前変更・論理削除対応）"]
    E --> G["shoot_power.csv（client_ip・is_deleted含む）"]
    E --> H["win_streak.csv（client_ip・is_deleted含む）"]
    E --> J1["exact_targets.json（ピッタリ賞ターゲット数値）"]
    E --> J2["activity_version.json（BEYBLADE_APP更新検知バージョン）"]

    D --> I["イベント終了時のバックアップ"]
    I --> J["participants.csv"]
    I --> K["shoot_power.csv"]
    I --> L["win_streak.csv"]
    I --> K2["exact_targets.json"]
```

## 補足

- 受付時の参加者登録は参加者名（ブレーダー名）のみを入力し、エントリーNo.（`001`, `002`...）はサーバー側で自動採番する（論理削除後も番号は再利用しない）。
- 総合管理画面（`admin/`）は単一ロックで制御し、イベント作成・イベント名変更・メイン切替・状態遷移・参加者管理（登録／名前変更／論理削除／復元）・ピッタリ賞設定・全体復旧を行う。参加者名変更時は既存の `shoot_power.csv` / `win_streak.csv` 内の参加者名も連動して更新する。
- シュートパワー入力画面（`shoot_power/`）と連勝バトル入力画面（`win_streak/`）は独立画面とし、異なるIP（別端末）からの複数同時起動を許可する。
- 複数端末からの同時書き込みはPHP側の排他ロック（`flock`）と一時ファイル検証置換で直列化して保護する。
- サイネージは手動更新ボタンを廃止し、`1500ms` 間隔の `mode=watch`（`activity_version.json`）検知をベースに自動更新する。測定中数値は最も新しく更新された（`updated_at` 最新）1件のみを固定高枠に表示し、同率時は最新1名を横に表示する。詳細内訳の開閉はヘッダー右上の「詳細内訳をすべて開く」チェックボックス（`localStorage` 保存）により一括制御・状態維持できる。
