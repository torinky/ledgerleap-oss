import { describe, expect, it } from 'vitest';

import { leaveAction } from '../../resources/js/ledgerFormLeave.js';

/**
 * 台帳フォーム v2: 閉じる操作の判定（#530 F8 S1、不具合 B4）。
 * 見出しの「✕」、Esc、背景の押下は、未保存かアップロード中なら確認を通す。
 */
describe('leaveAction', () => {
    it('何も変えておらず、送ってもいなければ、そのまま閉じる', () => {
        expect(leaveAction({})).toBe('close');
    });

    it('未保存の変更があれば、確認を開く', () => {
        expect(leaveAction({ changed: true })).toBe('confirm');
        expect(leaveAction({ dirty: true })).toBe('confirm');
    });

    it('アップロード中なら、未保存でなくても確認を開く（送りかけのファイルが失われる）', () => {
        expect(leaveAction({ uploading: 1 })).toBe('confirm');
        expect(leaveAction({ uploading: 0 })).toBe('close');
    });

    it('確認が開いているあいだは、何があっても確認を閉じるだけ（シートごとは閉じない）', () => {
        expect(leaveAction({ confirmOpen: true })).toBe('dismiss');
        expect(leaveAction({ confirmOpen: true, changed: true, uploading: 2 })).toBe('dismiss');
    });
});
