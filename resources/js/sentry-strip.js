// Util pembersih query string untuk telemetri Sentry (tanpa import.meta.env, supaya bisa diuji di Node).

// Buang query string (mis. tanda tangan presigned URL R2) dari URL pihak ketiga; URL same-origin dibiarkan.
export function stripQuery(url) {
    if (typeof url !== 'string' || url === '') return url;
    const q = url.indexOf('?');
    if (q === -1) return url;
    try {
        const u = new URL(url, window.location.href);
        if (u.host === window.location.host) return url;
    } catch {
        return url;
    }
    return url.slice(0, q);
}

// Format span http.client: "PUT https://host/path?x" — buang query di bagian URL-nya, pertahankan method.
function stripSpanUrl(desc) {
    if (typeof desc !== 'string') return desc;
    const m = desc.match(/^(\S+\s+)(\S+)(\s.*)?$/);
    if (!m) return stripQuery(desc);
    return m[1] + stripQuery(m[2]) + (m[3] || '');
}

// Rewrite span http.client: description dan data.url / data['http.url'].
export function fixHttpClientSpan(span) {
    if (typeof span.op === 'string' && span.op.startsWith('http.client')) {
        if (typeof span.description === 'string') span.description = stripSpanUrl(span.description);
        if (span.data) {
            if (typeof span.data['url'] === 'string') span.data['url'] = stripQuery(span.data['url']);
            if (typeof span.data['http.url'] === 'string') span.data['http.url'] = stripQuery(span.data['http.url']);
        }
    }
    return span;
}
