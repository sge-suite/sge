import { normalizeDecimalInput } from './decimal-input';
import './char-counter';
import './csv-import';
import './file-upload';
import './fragment-navigation';
import './keyboard-navigation';
import './unsaved-changes';

const emojiRegex = /[\u{1F300}-\u{1F9FF}\u{1FA00}-\u{1FAFF}\u{2600}-\u{26FF}\u{2700}-\u{27BF}\u{FE0F}]/gu;

function stripEmojiInput(event) {
    const target = event.target;
    if (!(target instanceof HTMLInputElement || target instanceof HTMLTextAreaElement)) return;
    if (target instanceof HTMLInputElement && ['password', 'file', 'hidden', 'date', 'number'].includes(target.type)) return;
    if (!emojiRegex.test(target.value)) return;
    emojiRegex.lastIndex = 0;
    const start = target.selectionStart;
    const cleaned = target.value.replace(emojiRegex, '');
    target.value = cleaned;
    if (typeof start === 'number') {
        const pos = Math.min(start, cleaned.length);
        target.setSelectionRange(pos, pos);
    }
}

document.addEventListener('input', event => {
    stripEmojiInput(event);
    normalizeDecimalInput(event);
}, true);
