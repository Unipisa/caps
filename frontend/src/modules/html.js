/**
 * Escape a value so that it can be inserted in HTML text or in a quoted attribute.
 */
export function escapeHtml(value) {
    const entities = { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' };
    return String(value ?? '').replace(/[&<>"']/g, (c) => entities[c]);
}
