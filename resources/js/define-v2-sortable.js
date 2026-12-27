import Sortable from 'sortablejs';
import './defineTreeReorder.js';

// 台帳定義 v2 の構造の木（#542 X5）。部品の Alpine（llDefineStructure）が window.Sortable を使う。
window.Sortable = Sortable;
window.dispatchEvent(new Event('ll-sortable-ready'));

// 入力画面のプレビュー（#542 X8）へ、編集中の（保存していない）定義を渡す。
import { publishDraft } from './definePreviewChannel.js';

window.llDefinePreviewChannel = { publish: publishDraft };
