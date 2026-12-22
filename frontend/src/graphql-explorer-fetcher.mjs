/** Send only GraphQL parameters to the same-origin CAPS endpoint. */
export function createCapsGraphqlFetcher({ endpoint, csrfToken, origin, fetchImpl = globalThis.fetch }) {
    const url = new URL(endpoint, origin);
    if (url.origin !== origin || !csrfToken) {
        throw new Error('Endpoint o sessione CAPS non validi.');
    }

    return async function fetchGraphql({ query, variables, operationName }) {
        const response = await fetchImpl(url.href, {
            method: 'POST',
            credentials: 'same-origin',
            redirect: 'error',
            cache: 'no-store',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-Token': csrfToken,
            },
            body: JSON.stringify({ query, variables, operationName }),
        });
        if (!response.headers.get('content-type')?.includes('application/json')) {
            throw new Error('Risposta CAPS non valida (HTTP ' + response.status +
                '). Verifica che la sessione sia ancora attiva.');
        }
        return response.json();
    };
}

/** Keep query history in memory, not shared across browser sessions or accounts. */
export function createMemoryStorage() {
    const items = new Map();
    return {
        getItem: key => items.get(key) ?? null,
        setItem: (key, value) => items.set(key, String(value)),
        removeItem: key => items.delete(key),
        clear: () => items.clear(),
        get length() { return items.size; },
    };
}
