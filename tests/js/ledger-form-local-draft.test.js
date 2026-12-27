import { beforeEach, describe, expect, it } from 'vitest';

import {
    DRAFT_TTL_MS, buildDraft, changedFields, netFailureToast, clearDraft, clearUserDrafts, draftKey, readDraft, shouldKeepLocalDraft, stripFiles, writeDraft,
} from '../../resources/js/ledgerFormLocalDraft.js';

/**
 * 台帳フォーム v2 のローカル下書き（#527 の段階 5、計画 §5.8）。
 * 別の利用者と別のテナントの下書きを読まないこと、7 日で消えること、添付の中身を残さないことを押さえる。
 */
class MemoryStorage {
    constructor() { this.map = new Map(); }
    get length() { return this.map.size; }
    key(i) { return [...this.map.keys()][i] ?? null; }
    getItem(k) { return this.map.has(k) ? this.map.get(k) : null; }
    setItem(k, v) { this.map.set(k, String(v)); }
    removeItem(k) { this.map.delete(k); }
}

const NOW = Date.UTC(2026, 9, 13, 9, 0, 0);
const scope = { tenantId: 'acme', userId: 7, mode: 'edit', targetId: 1173 };
let storage;

beforeEach(() => { storage = new MemoryStorage(); });

describe('draftKey（鍵の分離）', () => {
    it('テナント、利用者、作成か編集か、対象のどれが違っても別の鍵になる', () => {
        const base = draftKey(scope);
        expect(draftKey({ ...scope, tenantId: 'beta' })).not.toBe(base);
        expect(draftKey({ ...scope, userId: 8 })).not.toBe(base);
        expect(draftKey({ ...scope, mode: 'create' })).not.toBe(base);
        expect(draftKey({ ...scope, targetId: 1174 })).not.toBe(base);
    });

    it('区切りの文字を含む値でも、別の組の鍵と混ざらない', () => {
        expect(draftKey({ ...scope, tenantId: 'a:7', userId: 'b' })).not.toBe(draftKey({ ...scope, tenantId: 'a', userId: '7:b' }));
    });

    it('別の利用者と別のテナントの下書きは、自分の鍵では読めない', () => {
        const draft = { v: 1, savedAt: NOW, baseLatestDiffId: 1, fields: [{ id: '0', value: 'x' }], files: {} };
        writeDraft(storage, draftKey({ ...scope, userId: 8 }), draft);
        writeDraft(storage, draftKey({ ...scope, tenantId: 'beta' }), draft);

        expect(readDraft(storage, draftKey(scope), NOW)).toBeNull();
    });
});

describe('buildDraft（残すもの）', () => {
    const original = { 0: '設備 A', 1: '備考', 2: [] };

    it('開いたときから変わった項目だけを残す', () => {
        const draft = buildDraft({ values: { 0: '設備 B', 1: '備考', 2: [] }, original, fileColumnIds: [2], fileNames: {}, baseLatestDiffId: 5, now: NOW });
        expect(draft.fields).toEqual([{ id: '0', value: '設備 B' }]);
        expect(draft.baseLatestDiffId).toBe(5);
        expect(draft.savedAt).toBe(NOW);
    });

    it('変わっていなければ残さない（元へ戻した入力も）', () => {
        expect(buildDraft({ values: { ...original }, original, fileColumnIds: [2], fileNames: {}, baseLatestDiffId: 5, now: NOW })).toBeNull();
        expect(buildDraft({ values: { 0: ' 設備 A ', 1: '備考', 2: [] }, original, fileColumnIds: [2], fileNames: {}, baseLatestDiffId: 5, now: NOW })).toBeNull();
    });

    it('添付の中身は残さない。名前だけを残す', () => {
        const draft = buildDraft({ values: { ...original, 2: ['livewire-file:abc', 'hash1'] }, original, fileColumnIds: [2], fileNames: { 2: ['異常箇所_1.jpg'] }, baseLatestDiffId: null, now: NOW });
        expect(JSON.stringify(draft)).not.toContain('livewire-file');
        expect(draft.fields).toEqual([]);
        expect(draft.files).toEqual({ 2: ['異常箇所_1.jpg'] });
    });
});

describe('readDraft（保持期間と壊れた値）', () => {
    const key = draftKey(scope);
    const draft = (savedAt) => ({ v: 1, savedAt, baseLatestDiffId: 1, fields: [{ id: '0', value: 'x' }], files: {} });

    it('7 日以内なら読める', () => {
        writeDraft(storage, key, draft(NOW - DRAFT_TTL_MS + 1000));
        expect(readDraft(storage, key, NOW)).not.toBeNull();
    });

    it('7 日を過ぎたら、消して null を返す', () => {
        writeDraft(storage, key, draft(NOW - DRAFT_TTL_MS - 1000));
        expect(readDraft(storage, key, NOW)).toBeNull();
        expect(storage.getItem(key)).toBeNull();
    });

    it('壊れた値と形の違う値は、消して null を返す', () => {
        storage.setItem(key, '{not json');
        expect(readDraft(storage, key, NOW)).toBeNull();
        expect(storage.getItem(key)).toBeNull();

        storage.setItem(key, JSON.stringify({ v: 2, savedAt: NOW, fields: [] }));
        expect(readDraft(storage, key, NOW)).toBeNull();
    });

    it('保存の例外（容量超過、私的な窓）で画面を止めない', () => {
        const broken = { getItem() { throw new Error('denied'); }, setItem() { throw new Error('quota'); }, removeItem() { throw new Error('denied'); }, length: 0, key: () => null };
        expect(writeDraft(broken, key, draft(NOW))).toBe(false);
        expect(readDraft(broken, key, NOW)).toBeNull();
        expect(() => clearDraft(broken, key)).not.toThrow();
        expect(() => clearUserDrafts(broken, 7)).not.toThrow();
    });
});

describe('clearUserDrafts（ログアウト）', () => {
    it('その利用者の下書きを、どのテナントのものも消す。別の利用者のものと無関係の鍵は残す', () => {
        const draft = { v: 1, savedAt: NOW, baseLatestDiffId: 1, fields: [{ id: '0', value: 'x' }], files: {} };
        writeDraft(storage, draftKey(scope), draft);
        writeDraft(storage, draftKey({ ...scope, tenantId: 'beta', mode: 'create', targetId: 3 }), draft);
        writeDraft(storage, draftKey({ ...scope, userId: 8 }), draft);
        storage.setItem('other-key', 'keep');

        clearUserDrafts(storage, 7);

        expect(storage.getItem(draftKey(scope))).toBeNull();
        expect(storage.getItem(draftKey({ ...scope, tenantId: 'beta', mode: 'create', targetId: 3 }))).toBeNull();
        expect(storage.getItem(draftKey({ ...scope, userId: 8 }))).not.toBeNull();
        expect(storage.getItem('other-key')).toBe('keep');
    });
});

describe('判定の置き場', () => {
    it('今は、どの秘密区分でも残す（将来は shouldKeepLocalDraft だけを直す）', () => {
        expect(shouldKeepLocalDraft('confidential')).toBe(true);
        expect(shouldKeepLocalDraft(undefined)).toBe(true);
    });

    it('changedFields と stripFiles は、添付の列を除く', () => {
        expect(stripFiles({ 0: 'a', 2: ['f'] }, [2])).toEqual({ 0: 'a' });
        expect(changedFields({ 0: 'b', 2: ['f'] }, { 0: 'a', 2: [] }, [2])).toEqual([{ id: '0', value: 'b' }]);
    });
});

describe('netFailureToast（通信が届かなかった失敗）', () => {
    const netFail = { title: '通信が途切れました', icon: '<svg></svg>' };

    it('通信が届かず（503、中身なし）、入力が残っているときだけ出す', () => {
        const t = netFailureToast(503, null, true, netFail);
        expect(t.toast.type).toBe('error');
        expect(t.toast.title).toBe('通信が途切れました');
        expect(t.toast.icon).toBe('<svg></svg>');
    });

    it('入力が無い、サーバの応答がある失敗、設定が無いときは出さない', () => {
        expect(netFailureToast(503, null, false, netFail)).toBeNull();
        expect(netFailureToast(500, '<html>', true, netFail)).toBeNull();
        expect(netFailureToast(503, '<html>', true, netFail)).toBeNull();
        expect(netFailureToast(503, null, true, undefined)).toBeNull();
    });
});
