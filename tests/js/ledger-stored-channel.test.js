import { describe, expect, it, vi } from 'vitest';

import { CHANNEL_NAME, listen, post, shouldRefresh, storedMessage } from '../../resources/js/ledgerStoredChannel.js';

/**
 * 台帳フォーム v2: 別タブの保存を一覧へ知らせる合図（#530 F8 S3、PM-H14）。
 * 合図は「取り直せ」だけで、表示するデータは運ばない。
 */
describe('storedMessage', () => {
    it('テナントと記録の ID だけを載せる', () => {
        expect(storedMessage('demo-tenant', 128)).toEqual({ type: 'ledgerStored', tenantId: 'demo-tenant', ledgerId: 128 });
    });

    it('表示用のデータは持たない', () => {
        expect(Object.keys(storedMessage('t', 1)).sort()).toEqual(['ledgerId', 'tenantId', 'type']);
    });
});

describe('shouldRefresh', () => {
    it('一覧と同じテナントの合図だけ取り直す', () => {
        expect(shouldRefresh(storedMessage('demo-tenant', 1), 'demo-tenant')).toBe(true);
        expect(shouldRefresh(storedMessage('other', 1), 'demo-tenant')).toBe(false);
    });

    it('形の違うもの、空のテナントは無視する', () => {
        expect(shouldRefresh(null, 'demo-tenant')).toBe(false);
        expect(shouldRefresh('ledgerStored', 'demo-tenant')).toBe(false);
        expect(shouldRefresh({ type: 'other', tenantId: 'demo-tenant' }, 'demo-tenant')).toBe(false);
        expect(shouldRefresh({ type: 'ledgerStored', tenantId: '' }, '')).toBe(false);
        expect(shouldRefresh(storedMessage('demo-tenant', 1), null)).toBe(false);
    });
});

describe('BroadcastChannel が無いブラウザ', () => {
    it('投げても受けても例外にしない', () => {
        const original = globalThis.BroadcastChannel;
        // @ts-ignore
        delete globalThis.BroadcastChannel;
        try {
            expect(() => post('t', 1)).not.toThrow();
            const stop = listen('t', vi.fn());
            expect(() => stop()).not.toThrow();
        } finally {
            globalThis.BroadcastChannel = original;
        }
    });
});

describe('post と listen', () => {
    it('同じ名前のチャンネルで、同じテナントのときだけ onRefresh を呼ぶ', () => {
        const channels = [];
        class FakeChannel {
            constructor(name) { this.name = name; this.closed = false; channels.push(this); }
            postMessage(data) { channels.filter((c) => c !== this && !c.closed && c.name === this.name).forEach((c) => c.onmessage?.({ data })); }
            close() { this.closed = true; }
        }
        const original = globalThis.BroadcastChannel;
        globalThis.BroadcastChannel = FakeChannel;
        try {
            const onRefresh = vi.fn();
            const stop = listen('demo-tenant', onRefresh);
            post('other', 5);
            expect(onRefresh).not.toHaveBeenCalled();
            post('demo-tenant', 128);
            expect(onRefresh).toHaveBeenCalledWith({ type: 'ledgerStored', tenantId: 'demo-tenant', ledgerId: 128 });
            expect(channels.every((c) => c.name === CHANNEL_NAME)).toBe(true);
            stop();
            post('demo-tenant', 129);
            expect(onRefresh).toHaveBeenCalledTimes(1);
        } finally {
            globalThis.BroadcastChannel = original;
        }
    });
});
