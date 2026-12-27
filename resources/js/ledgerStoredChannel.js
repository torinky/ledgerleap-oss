// 台帳フォーム v2: 別タブで保存したことを、開いたままの一覧へ知らせる（#530 F8 S3、PM-H14）。
// 単独画面（別タブ）の保存が成功したら BroadcastChannel へ合図を投げ、一覧が受けて取り直す。
// 合図は「取り直せ」だけで、表示するデータは運ばない。何を見せるかは、取り直すサーバ側の問い合わせと権限が決める。
export const CHANNEL_NAME = 'ledgerleap-ledger';

/** 合図の本文。 */
export function storedMessage(tenantId, ledgerId) {
    return { type: 'ledgerStored', tenantId: String(tenantId ?? ''), ledgerId: Number(ledgerId) || 0 };
}

/** 一覧のテナントと同じ合図のときだけ取り直す。形の違うもの、別のテナントのものは無視する。 */
export function shouldRefresh(message, listTenantId) {
    return !!message
        && typeof message === 'object'
        && message.type === 'ledgerStored'
        && typeof message.tenantId === 'string'
        && message.tenantId !== ''
        && message.tenantId === String(listTenantId ?? '');
}

function open() {
    if (typeof BroadcastChannel === 'undefined') return null;
    try {
        return new BroadcastChannel(CHANNEL_NAME);
    } catch (_e) {
        return null;
    }
}

/** 合図を投げる。BroadcastChannel が無いブラウザでは何もしない。 */
export function post(tenantId, ledgerId) {
    const channel = open();
    if (!channel) return;
    try {
        channel.postMessage(storedMessage(tenantId, ledgerId));
    } catch (_e) {
        // 知らせられなくても、保存は成功している
    }
    channel.close();
}

/** 合図を受ける。受けたら onRefresh を呼ぶ。外すときは返り値を呼ぶ。無いブラウザでは何もしない。 */
export function listen(listTenantId, onRefresh) {
    const channel = open();
    if (!channel) return () => {};
    channel.onmessage = (event) => {
        if (shouldRefresh(event.data, listTenantId)) onRefresh(event.data);
    };

    return () => channel.close();
}

if (typeof window !== 'undefined') {
    window.llLedgerStored = { post, listen, storedMessage, shouldRefresh };
}
