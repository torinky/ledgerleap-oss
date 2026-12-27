// 台帳フォーム v2 のモバイル: 画面のキーボードが出ているかの判定（#526、モバイル案 A）。
// 出ている間は、狭い幅の下部バーを畳んで入力の面積を取る。
// iOS Safari は、キーボードで resize を起こさず、見える範囲（visualViewport）だけが縮む。VirtualKeyboard API は Chrome for Android だけ。
// 入力欄にフォーカスがあり、見える高さが画面の高さより 150px 以上縮んでいるときを、キーボードありと見なす。
// ピンチ拡大のように、見える高さが縮むもの（scale が 1 を超える）は、キーボードとは見なさない。

const TYPING_TAGS = ['INPUT', 'TEXTAREA', 'SELECT'];
const NON_TEXT_INPUTS = ['checkbox', 'radio', 'button', 'submit', 'file', 'range', 'color'];
export const KEYBOARD_MIN_SHRINK = 150;

export const PINCH_SCALE = 1.05;

export function keyboardOpen({ innerHeight, viewportHeight, scale = 1, activeElement }) {
    // ピンチで拡大しているときも、見える高さは縮む。入力欄にフォーカスがあっても、キーボードとは見なさない。
    if (scale > PINCH_SCALE) return false;

    const tag = activeElement?.tagName;
    const typing = TYPING_TAGS.includes(tag)
        ? !(tag === 'INPUT' && NON_TEXT_INPUTS.includes((activeElement.type || '').toLowerCase()))
        : Boolean(activeElement?.isContentEditable);

    return typing && innerHeight - viewportHeight >= KEYBOARD_MIN_SHRINK;
}

if (typeof window !== 'undefined') {
    window.llKeyboardOpen = keyboardOpen;
}
