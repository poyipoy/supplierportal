/**
 * Interface copy from a JSON attribute. A language switch without a reload translates attributes, not
 * scripts (locale-switcher.js), and updates the returned object in place.
 */
export function localizedCopy(element, attribute) {
    const read = () => JSON.parse(element.getAttribute(attribute));
    const copy = read();
    window.addEventListener('adasi:locale-changed', () => Object.assign(copy, read()));

    return copy;
}
