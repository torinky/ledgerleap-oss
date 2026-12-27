console.log('[ledgerDefineEdit] script loaded, timestamp:', Date.now());
import EasyMDE from 'easymde';
// 説明欄（EasyMDE）で Tab が欄に閉じ込めない（#577 N1、WCAG 2.1.2）。記録のフォームと同じ部品を使う。
import './ledgerFormMarkdownTab.js';

window.EasyMDE = EasyMDE;
