// 台帳フォーム v2: 閉じる操作を受けたとき、何をするかの判定（#530 F8 S1、不具合 B4）。
// 見出しの「✕」、Esc、背景の押下、下部バーの「閉じる」は、どれもこの判定を通る。
//   確認が開いている → 確認を閉じる（シートごとは閉じない）。
//   未保存かアップロード中 → 確認を開く。
//   それ以外 → 閉じる。
export function leaveAction({ changed = false, dirty = false, uploading = 0, confirmOpen = false }) {
    if (confirmOpen) return 'dismiss';
    return changed || dirty || uploading > 0 ? 'confirm' : 'close';
}

if (typeof window !== 'undefined') {
    window.llLeaveAction = leaveAction;
}
