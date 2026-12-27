@php
    /*
     * 台帳リスト再設計 S1 の本番 Blade 試作（決定 8: Livewire 1 つ）。
     *
     * 争点3: ガラス（blur 1.5px + 操作中の 1 面だけ不透明）が Livewire 再描画のあとも保たれることを確認する。
     *
     * 状態（検索語・検索状態・ドロワー開閉・ページング）は App\Livewire\UiPreview\LedgerListMock が持つ。
     * Alpine は、モーダル/トーストなど Livewire に載せる必要の無い局所的な見た目だけに限って残す。
     * サンプルデータはハードコード。TODO(#510-S2) は後続スライスへの申し送り。
     */

    // --- サンプル台帳定義（1 件。ハードコード。争点5: 長い台帳名・パンくず） ---
    $ledger = [
        'name' => '受注管理台帳（顧客別・年度別・四半期別の長期保管・社外秘資料を含む総合受注管理）',
        'path' => 'Top › 顧客管理 › 営業本部 › 第一営業部 › 第二課 › 受注管理台帳',
        'conf' => 'internal',   // 機密区分（§22 H3）
        'count' => 248,
        'workflow' => true,
        'tags' => ['#納期', '#受注', '#顧客管理'],
    ];

    // 列定義。type: lead(先頭固定 状態) / auto(AutoLink) / date / text / num / user / sel / chk / area(複数行記事) / files(添付)
    $columns = [
        ['key' => 'order_no', 'label' => '受注番号', 'type' => 'auto'],
        ['key' => 'ordered_at', 'label' => '受注日', 'type' => 'date'],
        ['key' => 'customer', 'label' => '顧客名', 'type' => 'text'],
        ['key' => 'subject', 'label' => '件名', 'type' => 'text'],
        ['key' => 'amount', 'label' => '金額', 'type' => 'num'],
        ['key' => 'due', 'label' => '納期', 'type' => 'date'],
        ['key' => 'owner', 'label' => '担当者', 'type' => 'user'],
        ['key' => 'situation', 'label' => '対応状況', 'type' => 'sel'],
        ['key' => 'checked', 'label' => '納品確認', 'type' => 'chk'],
        ['key' => 'article', 'label' => '記事', 'type' => 'area'],
        ['key' => 'files', 'label' => '添付', 'type' => 'files'],
    ];

    // 状態: draft=作成中 / inspection=点検待ち / approval=承認待ち / approved=承認済 / returned=差戻し
    // 争点5: 長い顧客名・件名を混ぜ、グリッド/カードの ellipsis を確認できるようにする。
    $rows = [
        ['status' => 'approved',   'order_no' => 'ORD-2026-000188', 'ordered_at' => '2026/09/28', 'customer' => '株式会社山田工業 東京本社営業部（関東地区担当・官公庁向け特需営業グループ）', 'subject' => '特急出荷分の追加受注（第3四半期分の一括発注・官公庁向け特需品を含む長期納期案件）', 'amount' => 1280000, 'due' => '2026/10/12', 'owner' => '田中 太郎', 'situation' => '対応済',   'checked' => true,  'article' => '', 'files' => 2],
        ['status' => 'approval',   'order_no' => 'ORD-2026-000187', 'ordered_at' => '2026/09/28', 'customer' => '有限会社佐藤製作所', 'subject' => '試作部品の追加 20 セット', 'amount' => 342000,  'due' => '2026/10/08', 'owner' => '鈴木 花子', 'situation' => '調整中',   'checked' => false, 'article' => "見積を確認中です。\n納期については来週改めて連絡します。", 'files' => 1],
        ['status' => 'inspection', 'order_no' => 'ORD-2026-000186', 'ordered_at' => '2026/09/27', 'customer' => '株式会社高橋商事', 'subject' => '月次受注（部品 A・B・C）', 'amount' => 890000,  'due' => '2026/10/20', 'owner' => '伊藤 健一', 'situation' => '確認中',   'checked' => false, 'article' => '', 'files' => 0],
        ['status' => 'draft',      'order_no' => 'ORD-2026-000185', 'ordered_at' => '2026/09/27', 'customer' => '株式会社渡辺精機 本社工場', 'subject' => '年度末保守契約の更新見積り', 'amount' => 1560000, 'due' => '2026/11/15', 'owner' => '山本 美咲', 'situation' => '作成中',   'checked' => false, 'article' => '', 'files' => 0],
        ['status' => 'returned',   'order_no' => 'ORD-2026-000184', 'ordered_at' => '2026/09/26', 'customer' => '中村建設株式会社 大阪支店', 'subject' => '現場据付工事の追加工数', 'amount' => 2740000, 'due' => '2026/10/30', 'owner' => '小林 大輔', 'situation' => '差戻し',   'checked' => false, 'article' => "差戻し理由: 金額の内訳が不足しています。\n工数と部材を分けて記載してください。", 'files' => 3],
        ['status' => 'approved',   'order_no' => 'ORD-2026-000183', 'ordered_at' => '2026/09/26', 'customer' => '株式会社加藤電機', 'subject' => '制御盤の設計・製造一式', 'amount' => 4380000, 'due' => '2026/12/05', 'owner' => '佐々木 誠', 'situation' => '対応済',   'checked' => true,  'article' => '', 'files' => 4],
        ['status' => 'inspection', 'order_no' => 'ORD-2026-000182', 'ordered_at' => '2026/09/25', 'customer' => '山田・高橋共同事業体', 'subject' => '共同研究開発の消耗品まとめ', 'amount' => 456000,  'due' => '2026/10/18', 'owner' => '田中 太郎', 'situation' => '確認中',   'checked' => false, 'article' => '', 'files' => 1],
        ['status' => 'draft',      'order_no' => 'ORD-2026-000181', 'ordered_at' => '2026/09/25', 'customer' => '株式会社木下物流 関東支社', 'subject' => '倉庫ラック増設の運搬委託', 'amount' => 675000,  'due' => '2026/10/25', 'owner' => '鈴木 花子', 'situation' => '作成中',   'checked' => false, 'article' => '', 'files' => 0],
        ['status' => 'approved',   'order_no' => 'ORD-2026-000180', 'ordered_at' => '2026/09/24', 'customer' => '合同会社石井設備', 'subject' => '空調設備の定期点検（半期）', 'amount' => 210000,  'due' => '2026/10/09', 'owner' => '伊藤 健一', 'situation' => '対応済',   'checked' => true,  'article' => '', 'files' => 2],
        ['status' => 'approval',   'order_no' => 'ORD-2026-000179', 'ordered_at' => '2026/09/24', 'customer' => '株式会社松本金属 名古屋工場', 'subject' => 'アルミ素材の追加発注（ロット 3）', 'amount' => 2980000, 'due' => '2026/11/02', 'owner' => '山本 美咲', 'situation' => '調整中',   'checked' => false, 'article' => "供給元の在庫を確認しています。\nロット 3 は 2 分割納品になる見込みです。", 'files' => 1],
        ['status' => 'inspection', 'order_no' => 'ORD-2026-000178', 'ordered_at' => '2026/09/23', 'customer' => '株式会社井上食品 東京本社', 'subject' => '販促用資材の一括発注', 'amount' => 523000,  'due' => '2026/10/14', 'owner' => '小林 大輔', 'situation' => '確認中',   'checked' => false, 'article' => '', 'files' => 5],
        ['status' => 'draft',      'order_no' => 'ORD-2026-000177', 'ordered_at' => '2026/09/23', 'customer' => '株式会社清水印刷', 'subject' => '取扱説明書の増刷（改訂版）', 'amount' => 189000,  'due' => '2026/10/11', 'owner' => '佐々木 誠', 'situation' => '作成中',   'checked' => false, 'article' => '', 'files' => 0],
        ['status' => 'approved',   'order_no' => 'ORD-2026-000176', 'ordered_at' => '2026/09/22', 'customer' => '藤田重工業株式会社 広島事業所', 'subject' => '大型治具の設計製作', 'amount' => 6850000, 'due' => '2026/12/20', 'owner' => '田中 太郎', 'situation' => '対応済',   'checked' => true,  'article' => '', 'files' => 6],
        ['status' => 'returned',   'order_no' => 'ORD-2026-000175', 'ordered_at' => '2026/09/22', 'customer' => '株式会社岡田建装', 'subject' => '内装工事の資材手配', 'amount' => 1370000, 'due' => '2026/10/28', 'owner' => '鈴木 花子', 'situation' => '差戻し',   'checked' => false, 'article' => "差戻し理由: 納入場所が未記入です。", 'files' => 2],
        ['status' => 'inspection', 'order_no' => 'ORD-2026-000174', 'ordered_at' => '2026/09/21', 'customer' => '株式会社原田精機', 'subject' => '切削加工の外注（月次分）', 'amount' => 756000,  'due' => '2026/10/07', 'owner' => '伊藤 健一', 'situation' => '確認中',   'checked' => false, 'article' => '', 'files' => 3],
        ['status' => 'approval',   'order_no' => 'ORD-2026-000173', 'ordered_at' => '2026/09/21', 'customer' => '山本商事株式会社 福岡支店', 'subject' => '海外展開向けの試作輸出', 'amount' => 3240000, 'due' => '2026/11/20', 'owner' => '山本 美咲', 'situation' => '調整中',   'checked' => false, 'article' => '', 'files' => 2],
        ['status' => 'draft',      'order_no' => 'ORD-2026-000172', 'ordered_at' => '2026/09/20', 'customer' => '株式会社斉藤冷熱', 'subject' => '冷却装置の保守部品', 'amount' => 468000,  'due' => '2026/10/16', 'owner' => '小林 大輔', 'situation' => '作成中',   'checked' => false, 'article' => '', 'files' => 0],
        ['status' => 'approved',   'order_no' => 'ORD-2026-000171', 'ordered_at' => '2026/09/20', 'customer' => '林田製作所 有限会社', 'subject' => 'プレス金型の設計変更', 'amount' => 2190000, 'due' => '2026/11/08', 'owner' => '佐々木 誠', 'situation' => '対応済',   'checked' => true,  'article' => '', 'files' => 1],
        ['status' => 'inspection', 'order_no' => 'ORD-2026-000170', 'ordered_at' => '2026/09/19', 'customer' => '株式会社長谷川運輸', 'subject' => '車両リースの更新手続き', 'amount' => 982000,  'due' => '2026/10/22', 'owner' => '田中 太郎', 'situation' => '確認中',   'checked' => false, 'article' => '', 'files' => 0],
        ['status' => 'draft',      'order_no' => 'ORD-2026-000169', 'ordered_at' => '2026/09/19', 'customer' => '株式会社南口電子部品', 'subject' => 'コネクタ類の見積り依頼への回答', 'amount' => 154000,  'due' => '2026/10/05', 'owner' => '鈴木 花子', 'situation' => '作成中',   'checked' => false, 'article' => '', 'files' => 1],
    ];

    // 関連度（§33: 40〜95 を 15〜100% の濃さにする）。意味検索オン + 検索語の確定後だけ帯を出す。
    $showRel = $semantic && $searchState === 'applied';
    foreach ($rows as $i => $r) {
        $rel = max(40, 95 - $i * 4);
        $rows[$i]['rel'] = $rel;
        $rows[$i]['rel_pct'] = (int) round(15 + ($rel - 40) / 55 * 85);
    }

    $statusMeta = [
        'draft'      => ['label' => '作成中', 'cls' => 'badge-ghost',     'ring' => 'fa-regular fa-circle'],
        'inspection' => ['label' => '点検待ち', 'cls' => 'badge-warning',   'ring' => 'fa-solid fa-circle-half-stroke fa-rotate-180'],
        'approval'   => ['label' => '承認待ち', 'cls' => 'badge-info',      'ring' => 'fa-solid fa-circle-half-stroke'],
        'approved'   => ['label' => '承認済', 'cls' => 'badge-success',   'ring' => 'fa-solid fa-circle-check'],
        'returned'   => ['label' => '差戻し', 'cls' => 'badge-error',     'ring' => 'fa-solid fa-rotate-left'],
    ];

    // フォルダドロワーのサンプル。争点5: 341 フォルダ相当（深さ 6、長い名前）。
    // §32「341 フォルダ / 286 台帳」の想定。件数の意味はフォルダ=台帳定義、台帳=レコード数。
    // TODO(#510-S2): 実際の WritableFolderRepository のツリーへ置き換える。
    $treeTotal = 0;
    $treeSegments = ['顧客管理', '営業本部', '製造管理', '総務管理', '経理管理', '品質管理', '技術開発', '物流管理'];
    $makeFolderTree = function (int $depth, int $fanout, string $prefix) use (&$makeFolderTree, &$treeTotal, $treeSegments) {
        $nodes = [];
        for ($i = 1; $i <= $fanout; $i++) {
            if ($treeTotal >= 341) {
                break;
            }
            $treeTotal++;
            $name = $prefix.'／'.$treeSegments[($depth + $i) % 8].sprintf('第%02d課', $i).'（年度別・顧客別・長期保管の資料保存フォルダ）';
            $children = ($depth < 6) ? $makeFolderTree($depth + 1, max(1, $fanout - 1), $name) : [];
            $nodes[] = [
                'name' => $name,
                'type' => 'folder',
                'count' => ($treeTotal % 7).'/'.($treeTotal % 7 + 3),
                'latest' => sprintf('10/%02d', ($treeTotal % 28) + 1),
                'children' => $children,
            ];
        }
        return $nodes;
    };
    $drawerTree = $makeFolderTree(1, 8, 'Top');
    // 深さ 6 の末端に台帳（レコード数）を 1 件入れて、件数の意味を保つ見本にする。
    $drawerTree[0]['children'][0]['children'][0]['children'][0]['children'][0]['children'][] = [
        'name' => '申し送り記録台帳（病棟別・日別の引継ぎ事項と添付資料の長期保管）',
        'type' => 'ledger',
        'count' => '12',
        'latest' => '10/02',
    ];
@endphp

<div class="ll-shell relative h-full w-full overflow-hidden" data-density="{{ $density }}" data-text="{{ $textSize }}">

    {{-- ================= デスクトップ（幅 768px 以上。767px 以下は ll-mobile に切替） ================= --}}
    <div class="ll-desktop">

    {{-- ================= 上部バー（topbar / z-60） ================= --}}
    <header class="ll-glass absolute top-0 left-0 right-0 z-[60] flex items-center gap-2 border-b border-base-300 px-3"
            style="height: var(--ll-topbar-h)">
        <button class="btn btn-ghost btn-sm" wire:click="toggleDrawer" title="フォルダツリー">
            <i class="fa-solid fa-folder-tree"></i>
        </button>
        <a class="flex items-center gap-2 font-black tracking-tight" href="#" title="マイポータルへ">
            <span class="grid h-7 w-7 place-items-center rounded-lg bg-primary text-primary-content"><i class="fa-solid fa-database"></i></span>
            LedgerLeap
        </a>
        <nav class="flex items-center gap-1">
            <div class="dropdown">
                <div tabindex="0" role="button" class="btn btn-ghost btn-sm"><i class="fa-solid fa-book"></i> 台帳</div>
            </div>
            <div class="dropdown">
                <div tabindex="0" role="button" class="btn btn-ghost btn-sm"><i class="fa-solid fa-diagram-project"></i> ワークフロー <span class="badge badge-warning badge-sm">32</span></div>
            </div>
            <div class="dropdown">
                <div tabindex="0" role="button" class="btn btn-ghost btn-sm"><i class="fa-solid fa-wrench"></i> 管理</div>
            </div>
        </nav>
        <span class="flex-1"></span>
        <div class="btn btn-ghost btn-sm"><i class="fa-solid fa-building"></i> Demo Tenant</div>
        <div class="indicator">
            <span class="indicator-item ll-indicator badge badge-error badge-xs">3</span>
            <button class="btn btn-ghost btn-sm btn-square" title="通知"><i class="fa-solid fa-bell"></i></button>
        </div>
        <button class="btn btn-ghost btn-sm btn-square" title="QR・リンク共有"><i class="fa-solid fa-qrcode"></i></button>
        <div class="flex items-center gap-2">
            <div class="avatar avatar-placeholder">
                <div class="w-7 rounded-full bg-primary text-primary-content"><span class="text-xs">田</span></div>
            </div>
            <span class="text-sm font-semibold">田中太郎</span>
        </div>
    </header>

    {{-- ================= 検索バンド（searchband / z-55） ================= --}}
    <div class="ll-glass absolute left-0 right-0 z-[55] border-b border-base-300 px-3 py-2"
         style="top: var(--ll-topbar-h)" id="ll-searchband">

        {{-- 検索行 --}}
        <div class="flex items-center gap-2">
            <label class="input input-sm input-bordered flex items-center gap-2 grow">
                <i class="fa-solid fa-magnifying-glass text-base-content/40"></i>
                <input
                    type="text"
                    wire:model.live="query"
                    wire:focus="startTyping"
                    wire:keydown.enter="applySearch"
                    placeholder="キーワード・日付・ステータスを検索（本文 + 添付の内容）"
                    class="grow"
                >
                <kbd class="kbd kbd-sm">/</kbd>
            </label>
            <button class="btn btn-sm shrink-0 whitespace-nowrap"><i class="fa-solid fa-sliders"></i> 検索オプション</button>
            <button class="btn btn-sm shrink-0 whitespace-nowrap"><i class="fa-solid fa-bookmark"></i> 保存</button>
        </div>
        {{-- 表示設定行（折返し可。1 行に収まらない幅でも文字があふれない） --}}
        <div class="mt-2 flex flex-wrap items-center gap-2">
            <label class="select select-sm w-auto shrink-0 whitespace-nowrap">
                    <span class="label"><i class="fa-solid fa-calendar"></i> 期間</span>
                    <select class="font-bold text-primary-content">
                    <option>今月</option><option>先月</option><option>直近3か月</option><option>指定なし</option>
                </select>
                </label>
            <div class="join shrink-0 whitespace-nowrap">
                <button class="btn btn-sm join-item">1 概要</button>
                <button class="btn btn-sm join-item">2 詳細</button>
                <button class="btn btn-sm btn-primary join-item">3 全項目</button>
            </div>
            <label class="select select-sm w-auto shrink-0 whitespace-nowrap">
                    <span class="label"><i class="fa-solid fa-grip"></i> 表示</span>
                    <select class="font-bold text-primary-content" wire:model.live="density">
                    <option value="tight">タイト</option><option value="standard">標準</option><option value="comfortable">ゆったり</option><option value="glove">現場（手袋）</option><option value="thick">現場（厚手）</option>
                </select>
                </label>
            <label class="select select-sm w-auto shrink-0 whitespace-nowrap">
                    <span class="label"><i class="fa-solid fa-font"></i> 文字</span>
                    <select class="font-bold text-primary-content" wire:model.live="textSize">
                    <option value="standard">標準</option><option value="large">大</option>
                </select>
                </label>
            <label class="select select-sm w-auto shrink-0 whitespace-nowrap">
                    <span class="label"><i class="fa-solid fa-shapes"></i> 一覧の形</span>
                    <select class="font-bold text-primary-content" wire:model.live="shape">
                    <option value="auto">自動</option><option value="table">表</option><option value="card">カード</option>
                </select>
                </label>
            <button class="btn btn-sm shrink-0 whitespace-nowrap"><i class="fa-solid fa-table-columns"></i> 列の表示</button>
        </div>

        {{-- 検索中: 候補（名前の断片から） --}}
        @if ($searchState === 'typing')
        <div class="mt-2 flex items-center gap-2">
            <span class="text-xs font-bold text-base-content/50">名前の断片から候補（lookup-first）</span>
            <span class="badge badge-outline badge-sm"><i class="fa-solid fa-folder"></i> 顧客管理 <b>12</b></span>
            <span class="badge badge-outline badge-sm"><i class="fa-solid fa-book"></i> 受注管理台帳 <b>5</b></span>
            <span class="badge badge-outline badge-sm"><i class="fa-solid fa-tag"></i> #納期 <b>3</b></span>
            <span class="text-xs text-base-content/40">押すと検索範囲に追加</span>
        </div>
        @endif

        {{-- 検索後: 適用チップ + 適用帯 --}}
        @if ($searchState === 'applied')
        <div class="mt-2 flex items-center gap-2">
            <span class="badge badge-primary gap-1"><i class="fa-solid fa-magnifying-glass"></i> 納期遅延 <i class="fa-solid fa-xmark text-base-content/50"></i></span>
            <span class="badge badge-outline badge-sm"><i class="fa-solid fa-tag"></i> #納期 <b>3</b></span>
            <span class="badge badge-neutral badge-sm"><i class="fa-solid fa-grip"></i> 248 件</span>
            <button type="button" class="badge badge-sm {{ $semantic ? 'badge-primary' : 'badge-outline' }}" wire:click="toggleSemantic" aria-pressed="{{ $semantic ? 'true' : 'false' }}" title="意味検索の切り替え（オンのとき行に関連度の帯が出ます）"><i class="fa-solid fa-wand-magic-sparkles"></i> 意味検索 {{ $semantic ? 'オン' : 'オフ' }}</button>
            <span class="text-xs text-base-content/50"><i class="fa-solid fa-shield-halved"></i> 閲覧できる範囲（顧客管理 配下）の件数です</span>
            <button class="btn btn-ghost btn-xs" wire:click="clearSearch"><i class="fa-solid fa-xmark"></i> 条件をクリア</button>
        </div>
        @endif

        {{-- 適用ボタン（検索中→検索後へ） --}}
        @if ($searchState === 'typing')
        <div class="mt-2">
            <button class="btn btn-primary btn-sm" wire:click="applySearch">
                <i class="fa-solid fa-rotate"></i> 台帳リストを更新する
                <kbd class="kbd kbd-sm">Enter</kbd>
            </button>
        </div>
        @endif
    </div>

    {{-- ================= フォルダドロワー（z-70 / 開いたとき一覧に重なる） ================= --}}
    {{-- 畳んだレール（z-50） --}}
    <aside class="ll-glass absolute bottom-0 left-0 z-[50] w-14 border-r border-base-300"
            style="top: var(--ll-chrome-h)">
        <div class="flex flex-col items-center gap-3 py-3">
            <button class="btn btn-ghost btn-sm btn-square" wire:click="toggleDrawer" title="フォルダツリーを開く"><i class="fa-solid fa-folder-open"></i></button>
            <button class="btn btn-ghost btn-sm btn-square" title="対象"><i class="fa-solid fa-filter"></i></button>
            <button class="btn btn-ghost btn-sm btn-square" title="お気に入り"><i class="fa-solid fa-star"></i></button>
            <button class="btn btn-ghost btn-sm btn-square" title="名前で探す"><i class="fa-solid fa-magnifying-glass"></i></button>
        </div>
    </aside>

    {{-- 開いたドロワー（オーバーレイ。z-70 = define-head の z-40 より上。is-active = 操作中の面を不透明に） --}}
    @if ($drawerOpen)
    <aside class="ll-glass is-active absolute bottom-0 left-0 z-[70] w-[300px] border-r border-base-300 shadow-xl"
            style="top: var(--ll-chrome-h)">
        <div class="flex items-center gap-2 border-b border-base-300 px-3 py-2">
            <span class="text-sm font-bold">フォルダ / 台帳</span>
            <span class="flex-1"></span>
            <button class="btn btn-ghost btn-xs btn-square" wire:click="$set('drawerOpen', false)" title="閉じる"><i class="fa-solid fa-xmark"></i></button>
        </div>
        <div class="border-b border-base-300 px-3 py-2">
            <span class="text-xs text-base-content/50">Top › </span><b>顧客管理</b>
        </div>
        <div class="grid grid-cols-[1fr_auto_auto_auto_auto] gap-1 border-b border-base-300 px-3 py-1 text-[11px] font-bold text-base-content/50">
            <span>名前</span><span>件数</span><span>最新</span><span>★</span><span>対象</span>
        </div>
        <ul class="menu w-full p-0 text-sm ll-drawer-tree">
            @foreach ($drawerTree as $i => $node)
                <li>
                    <details {{ $i === 0 ? 'open' : '' }}>
                        <summary class="flex items-center gap-2">
                            <i class="fa-solid fa-folder text-warning shrink-0"></i>
                            <span class="min-w-0 truncate" title="{{ $node['name'] }}">{{ $node['name'] }}</span>
                            <span class="ml-auto shrink-0 text-xs text-base-content/50">{{ $node['count'] ?? '' }}</span>
                        </summary>
                        @if (isset($node['children']))
                            <ul>
                                @include('ui-previews.partials.ledger-list-drawer-node', ['nodes' => $node['children']])
                            </ul>
                        @endif
                    </details>
                </li>
            @endforeach
        </ul>
    </aside>
    @endif

    {{-- ================= 一覧領域（stage / scroll） ================= --}}
    <main class="absolute bottom-0 right-0" style="top: var(--ll-chrome-h); left: var(--ll-rail-w)">
        <div class="absolute inset-0 overflow-auto" id="ll-scroll" style="padding-bottom: 72px;">

            {{-- 台帳ヘッダ（sticky / z-40）。ガラスは再描画後も保たれる（争点3 の主対象） --}}
            <header class="ll-define-head ll-glass border-b border-base-300" id="ll-define-head">
                <div class="flex flex-wrap items-center gap-x-2 gap-y-1 px-3 py-1" style="min-height: 3rem">
                    <button class="btn btn-ghost btn-xs btn-square" title="この台帳の行をたたむ"><i class="fa-solid fa-chevron-down"></i></button>
                    <i class="fa-solid fa-book text-base-content/60"></i>
                    <span class="min-w-0 max-w-[22rem] truncate font-bold" title="{{ $ledger['name'] }}（{{ $ledger['path'] }}）">{{ $ledger['name'] }}</span>
                    <span class="badge badge-warning badge-sm gap-1" title="機密区分（フォルダの設定）: 社内限り"><i class="fa-solid fa-shield-halved"></i> 社内限り</span>
                    <span class="font-mono text-sm text-base-content/60">{{ $ledger['count'] }} 件</span>
                    <span class="badge badge-success badge-sm gap-1"><i class="fa-solid fa-check"></i> 承認 5</span>
                    <span class="badge badge-warning badge-sm gap-1"><i class="fa-solid fa-triangle-exclamation"></i> 点検待ち 5</span>
                    <span class="badge badge-error badge-sm gap-1"><i class="fa-solid fa-rotate-left"></i> 差戻し 2</span>
                    <span class="flex-1"></span>
                    <button class="btn btn-primary btn-sm ll-tap-primary"><i class="fa-solid fa-plus"></i> 新規追加</button>
                    <button class="btn btn-sm"><i class="fa-solid fa-download"></i> CSVを書き出す</button>
                    <button class="btn btn-sm"><i class="fa-solid fa-upload"></i> CSVを取り込む</button>
                    <button class="btn btn-ghost btn-sm" onclick="llOpenModal()" title="台帳の情報" aria-label="台帳の情報"><i class="fa-solid fa-circle-info"></i></button>
                </div>
                <div class="flex items-center gap-2 px-3 pb-1 text-xs text-base-content/60">
                    <span class="min-w-0 truncate" title="{{ $ledger['path'] }}"><i class="fa-solid fa-folder"></i> {{ $ledger['path'] }}</span>
                    <span class="badge badge-outline badge-sm"><i class="fa-solid fa-diagram-project"></i> ワークフローあり</span>
                    @foreach ($ledger['tags'] as $tag)
                        <span class="badge badge-outline badge-sm">{{ $tag }}</span>
                    @endforeach
                    <span class="font-mono">このページ {{ ($page - 1) * 20 + 1 }}–{{ min($page * 20, 248) }} 件目</span>
                    <span class="ml-auto"><i class="fa-solid fa-clock"></i> 最新 2026/09/28</span>
                </div>
            </header>

            {{-- 記録の並び（決定 8: records/grid と records/cards の片方だけを描く。auto はスケルトン） --}}
            <div wire:key="records-shape-{{ $shape }}">
                @if ($shape === 'table')
                    @include('ui-previews.partials.records.grid', ['rows' => $rows, 'columns' => $columns, 'statusMeta' => $statusMeta, 'showRel' => $showRel])
                @elseif ($shape === 'card')
                    <div class="ll-cards px-3 py-2">
                        @include('ui-previews.partials.records.cards', ['rows' => $rows, 'statusMeta' => $statusMeta, 'showRel' => $showRel])
                    </div>
                @else
                    {{-- auto: 判定待ちは骨組み。x-init でブラウザの pointer を判定して Livewire に渡す --}}
                    <div x-init="$wire.resolveShape(window.matchMedia('(pointer: coarse)').matches)">
                        @include('ui-previews.partials.records.skeleton')
                    </div>
                @endif
            </div>

            {{-- 続きの案内（§24: 横スクロールでも左に留まる）。dummy / TODO(#510-S2): 実ページングへ置き換える --}}
            @if ($page < 13)
            <div class="ll-cont" id="ll-cont-next">
                <i class="fa-solid fa-chevron-down"></i> 続き {{ $page * 20 + 1 }}–248 件目は次のページにあります
                <a href="#" class="link text-primary-content" wire:click.prevent="gotoPage({{ $page + 1 }})">次のページへ</a>
                <span class="font-normal text-base-content/40">・ほかの台帳をたたむと、このページに多く出せます</span>
            </div>
            @endif

            {{-- ページャ（下部 z-41） --}}
            <div class="pointer-events-none sticky bottom-0 left-0 flex justify-center pb-2">
                <div class="pointer-events-auto join rounded-full bg-base-100/90 px-2 py-1 shadow backdrop-blur-sm">
                    <button class="btn btn-ghost btn-xs join-item" wire:click="gotoPage({{ max(1, $page - 1) }})"><i class="fa-solid fa-chevron-left"></i></button>
                    @foreach ([1, 2, 3] as $p)
                        <button class="btn btn-ghost btn-xs join-item {{ $page === $p ? 'btn-active' : '' }}" wire:click="gotoPage({{ $p }})">{{ $p }}</button>
                    @endforeach
                    <button class="btn btn-ghost btn-xs join-item" wire:click="gotoPage({{ min(13, $page + 1) }})"><i class="fa-solid fa-chevron-right"></i></button>
                </div>
            </div>
        </div>
    </main>

    {{-- ================= 右のフロート操作（z-42。モーダル/トーストのテスト起動も兼ねる） ================= --}}
    <div class="absolute bottom-4 right-4 z-[42] flex gap-2">
        <button class="btn btn-sm shadow" onclick="llOpenModal()" title="MaryUI モーダルを開く（争点1 確認用）"><i class="fa-solid fa-window-restore"></i> モーダル</button>
        <button class="btn btn-sm shadow" onclick="llFireToast()" title="MaryUI トーストを出す（争点1 確認用）"><i class="fa-solid fa-bell"></i> トースト</button>
        <button class="btn btn-sm btn-circle btn-primary shadow" title="新規追加（ダミー）"><i class="fa-solid fa-plus"></i></button>
    </div>

    </div>{{-- /.ll-desktop --}}

    {{-- ================= モバイル（争点4: 下部バー + シートの遮蔽。幅 767px 以下で表示） ================= --}}
    <div class="ll-mobile" x-data="{ sheet: null }">

        {{-- モバイルヘッダ --}}
        <header class="ll-mobile-head">
            <span class="grid h-9 w-9 place-items-center rounded-xl bg-primary text-primary-content"><i class="fa-solid fa-database"></i></span>
            <div class="min-w-0 flex-1">
                <div class="truncate font-bold" title="{{ $ledger['name'] }}">{{ $ledger['name'] }}</div>
                <div class="truncate text-xs text-base-content/50" title="{{ $ledger['path'] }}">{{ $ledger['count'] }} 件 ・ {{ $ledger['path'] }}</div>
            </div>
            <button class="btn btn-ghost btn-sm btn-square ll-tap-secondary ll-icon-btn" title="通知"><i class="fa-solid fa-bell"></i></button>
        </header>

        {{-- モバイル一覧（カード。タップで詳細シート） TODO(#510-S2): 決定 8 の records/cards 部分テンプレートへ --}}
        <div class="ll-mobile-list">
            {{-- モバイルも決定 8 の records/cards を共有（表カード切替の本実装は争点7）。タップ→詳細シートは TODO(#510-S2) --}}
            @include('ui-previews.partials.records.cards', ['rows' => array_slice($rows, 0, 6), 'statusMeta' => $statusMeta, 'showRel' => $showRel])
        </div>

        {{-- 下部の操作バー（foot-meta: 台帳数・件数・ページャ + btm-nav） --}}
        <footer class="ll-foot" id="ll-foot">
            <div class="ll-foot-meta">
                <span><i class="fa-solid fa-book"></i> {{ $ledger['name'] }}</span>
                <span><i class="fa-solid fa-folder-open"></i> 1/7 台帳</span>
                <span><i class="fa-solid fa-list"></i> {{ $ledger['count'] }} 件</span>
                <span class="font-mono">{{ ($page - 1) * 20 + 1 }}–{{ min($page * 20, 248) }} / 248</span>
            </div>
            <nav class="ll-foot-nav" role="navigation" aria-label="一覧の操作">
                <button type="button" aria-label="検索" title="検索"><i class="fa-solid fa-magnifying-glass"></i></button>
                <button type="button" class="text-primary-content" aria-label="新規追加" title="新規追加"><i class="fa-solid fa-plus"></i></button>
                <button type="button" aria-label="フォルダと台帳" title="フォルダ" @click="sheet = null"><i class="fa-solid fa-folder"></i></button>
                <button type="button" aria-label="絞り込み・並び替え" title="絞り込み" @click="sheet = 'detail'"><i class="fa-solid fa-filter"></i></button>
                <button type="button" aria-label="その他" title="その他" @click="sheet = 'inspector'"><i class="fa-solid fa-ellipsis"></i></button>
            </nav>
        </footer>

        {{-- 詳細シート（記録の詳細） --}}
        <div class="ll-sheet" id="ll-sheet-detail" x-show="sheet === 'detail'" x-cloak role="dialog" aria-label="記録の詳細">
            <div class="ll-sheet-head">
                <span class="flex-1 truncate">記録の詳細</span>
                <button class="btn btn-ghost btn-sm btn-square ll-tap-secondary ll-icon-btn" @click="sheet = null" aria-label="閉じる"><i class="fa-solid fa-xmark"></i></button>
            </div>
            <div class="ll-sheet-body">
                <div class="text-xs font-bold uppercase tracking-wider text-base-content/40">受注番号</div>
                <div class="font-mono">{{ $rows[0]['order_no'] }}</div>
                <div class="mt-3 text-xs font-bold uppercase tracking-wider text-base-content/40">顧客名</div>
                <div>{{ $rows[0]['customer'] }}</div>
                <div class="mt-3 text-xs font-bold uppercase tracking-wider text-base-content/40">件名</div>
                <div>{{ $rows[0]['subject'] }}</div>
                <div class="mt-3 text-xs font-bold uppercase tracking-wider text-base-content/40">金額</div>
                <div class="font-mono">¥{{ number_format($rows[0]['amount']) }}</div>
                <div class="mt-3 text-xs font-bold uppercase tracking-wider text-base-content/40">記事</div>
                <div class="whitespace-pre-line text-base-content/70">{{ $rows[1]['article'] !== '' ? $rows[1]['article'] : '（記事なし）' }}</div>
                <p class="mt-4 text-xs text-base-content/40">TODO(#510-S2): 実際の記録詳細（記事・添付リンク・AutoLink）へ置き換える。</p>
            </div>
        </div>

        {{-- ファイルインスペクタシート --}}
        <div class="ll-sheet" id="ll-sheet-inspector" x-show="sheet === 'inspector'" x-cloak role="dialog" aria-label="ファイル">
            <div class="ll-sheet-head">
                <span class="flex-1 truncate">ファイル</span>
                <button class="btn btn-ghost btn-sm btn-square ll-tap-secondary ll-icon-btn" @click="sheet = null" aria-label="閉じる"><i class="fa-solid fa-xmark"></i></button>
            </div>
            <div class="ll-sheet-body">
                <div class="flex items-center gap-2 border-b border-base-300 py-2">
                    <i class="fa-solid fa-file-pdf text-error"></i>
                    <span class="flex-1 truncate">納品書_2026-09-28.pdf</span>
                    <span class="font-mono text-xs text-base-content/50">1.2 MB</span>
                </div>
                <div class="flex items-center gap-2 border-b border-base-300 py-2">
                    <i class="fa-solid fa-file-image text-primary-content"></i>
                    <span class="flex-1 truncate">検査写真_2026-09-28.jpg</span>
                    <span class="font-mono text-xs text-base-content/50">3.4 MB</span>
                </div>
                <p class="mt-4 text-xs text-base-content/40">TODO(#510-S2): 実際のファイルインスペクタ（内容・詳細・履歴・権限）へ置き換える。</p>
            </div>
        </div>
    </div>{{-- /.ll-mobile --}}

    {{-- ================= MaryUI モーダル（daisyUI <dialog class="modal">） ================= --}}
    <x-mary-modal id="preview-modal" title="台帳の情報" without-trap-focus>
        <p class="text-sm text-base-content/70">
            これは MaryUI のモーダル（daisyUI の <code>&lt;dialog class="modal"&gt;</code>）です。
            台帳ヘッダの sticky より上（z-index 999 系）に重なることを確認します。
        </p>
        <p class="mt-2 text-xs text-base-content/50">TODO(#510-S2): 実際の台帳の情報（説明・タグ・権限・履歴・定義）へ置き換える。</p>
        <x-slot:actions>
            <form method="dialog">
                <button class="btn btn-primary btn-sm">閉じる</button>
            </form>
        </x-slot:actions>
    </x-mary-modal>

    {{-- ================= MaryUI トースト（z-10000。app.scss で上書き） ================= --}}
    <div x-data>
        <template x-teleport="body">
            <x-mary-toast />
        </template>
    </div>
</div>
