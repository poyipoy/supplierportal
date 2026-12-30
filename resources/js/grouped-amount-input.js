// Shows thousands separators while typing an IDR amount. The visible input is display only:
// the original input turns hidden and keeps submitting a plain decimal ("150000000.50").
const MAX_INTEGER_DIGITS = 18;

/** Formats what is in the visible box, where "." groups thousands and "," is the decimal mark. */
export function formatGrouped(text) {
    const [head, ...tail] = String(text).replace(/[^\d,]/g, '').split(',');
    const integer = head.replace(/^0+(?=\d)/, '').slice(0, MAX_INTEGER_DIGITS);
    const grouped = integer.replace(/\B(?=(\d{3})+(?!\d))/g, '.');

    return tail.length ? `${grouped || '0'},${tail.join('').slice(0, 2)}` : grouped;
}

export const toPlain = (display) => display.replace(/\./g, '').replace(',', '.').replace(/\.$/, '');

export const fromPlain = (plain) => formatGrouped(String(plain).replace(/\.0+$/, '').replace('.', ','));

/** Pasted text may use either convention: a last separator followed by 1-2 digits is the decimal mark. */
export function fromPasted(text) {
    const clean = String(text).replace(/[^\d.,]/g, '');
    const decimal = clean.match(/[.,](\d{1,2})$/);
    const integer = (decimal ? clean.slice(0, decimal.index) : clean).replace(/[.,]/g, '');

    return formatGrouped(decimal ? `${integer},${decimal[1]}` : integer);
}

function enhance(source) {
    const input = source.cloneNode();
    ['name', 'min', 'step', 'data-grouped-amount', 'data-min-message'].forEach((name) => input.removeAttribute(name));
    input.id = `${source.id}_display`;
    input.type = 'text';
    input.inputMode = 'decimal';
    input.autocomplete = 'off';
    input.placeholder = '0';
    input.value = input.defaultValue = fromPlain(source.value);
    document.querySelectorAll(`label[for="${source.id}"]`).forEach((label) => { label.htmlFor = input.id; });

    const min = Number(source.min);
    const sync = () => {
        source.value = toPlain(input.value);
        const tooSmall = source.value !== '' && Number(source.value) < min;
        input.setCustomValidity(tooSmall ? source.dataset.minMessage ?? '' : '');
    };

    const replaceSelection = (text) => {
        input.setRangeText(text, input.selectionStart, input.selectionEnd, 'end');
        input.dispatchEvent(new Event('input', { bubbles: true }));
    };

    input.addEventListener('beforeinput', (event) => {
        // A typed "." means decimals too; silently dropping it would multiply the amount by 100.
        if (event.inputType === 'insertText' && event.data === '.') {
            event.preventDefault();
            replaceSelection(',');
        }
    });

    input.addEventListener('paste', (event) => {
        event.preventDefault();
        replaceSelection(fromPasted(event.clipboardData?.getData('text') ?? ''));
    });

    input.addEventListener('input', () => {
        const kept = input.value.slice(0, input.selectionStart).replace(/[^\d,]/g, '').length;
        input.value = formatGrouped(input.value);
        let caret = 0;
        for (let seen = 0; seen < kept && caret < input.value.length; caret += 1) {
            if (input.value[caret] !== '.') seen += 1;
        }
        input.setSelectionRange(caret, caret);
        sync();
        source.dispatchEvent(new Event('input', { bubbles: true }));
    });

    source.type = 'hidden';
    source.after(input);
    sync();
}

export function bootGroupedAmountInputs(root) {
    root.querySelectorAll('input[data-grouped-amount]:not([type="hidden"])').forEach(enhance);
}
