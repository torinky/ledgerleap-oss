{{-- Alpine.store ledgerState を確実に初期化するスクリプト。差分のビューアーと履歴が使う。旧の詳細と v2 の詳細で共有（G2-b3、#636）。 --}}
<script>
    // Alpine.jsの初期化イベント内でストアを登録
    document.addEventListener('alpine:init', () => {

        // 既に登録済みかチェック
        try {
            if (Alpine.store('ledgerState')) {
                return;
            }
        } catch (e) {
            // ストアが存在しない場合は登録を続行
        }

        Alpine.store('ledgerState', {
            states: JSON.parse(localStorage.getItem('ledger_collapsed_states') || '{}'),
            currentLedgerId: null,

            init(ledgerId) {
                this.currentLedgerId = ledgerId;
                if (!this.states[ledgerId]) {
                    this.states[ledgerId] = {};
                } else {
                }
            },

            reload() {
                this.states = JSON.parse(localStorage.getItem('ledger_collapsed_states') || '{}');
                if (this.currentLedgerId) {
                }
            },

            isCollapsed(groupName, isRequired = false) {
                if (!this.currentLedgerId) {
                    return false;
                }
                const ledgerStates = this.states[this.currentLedgerId];

                // 1. 個別設定があれば最優先
                if (ledgerStates[groupName] !== undefined) {
                    return ledgerStates[groupName];
                }

                // 2. グローバル設定があればそれに従う
                if (ledgerStates['__global__'] !== undefined) {
                    return ledgerStates['__global__'];
                }

                // 3. デフォルト
                const defaultValue = !isRequired;
                return defaultValue;
            },

            toggle(groupName, isRequired = false) {
                if (!this.currentLedgerId) {
                    return;
                }
                const newValue = !this.isCollapsed(groupName, isRequired);
                this.states[this.currentLedgerId][groupName] = newValue;
                localStorage.setItem('ledger_collapsed_states', JSON.stringify(this.states));
            },

            expandAll(isExpand) {
                if (!this.currentLedgerId) return;

                // 個別のステータスをすべてクリアし、グローバル設定のみをセットする
                // これにより、すべての（未ロードのもの含む）グループがこのフラグを初期値として参照するようになる
                this.states[this.currentLedgerId] = {
                    '__global__': !isExpand
                };

                localStorage.setItem('ledger_collapsed_states', JSON.stringify(this.states));
            }
        });

    });
</script>
