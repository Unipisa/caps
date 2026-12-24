const test = require('node:test');
const assert = require('node:assert/strict');

test('GraphQL explorer uses the session and CSRF header, not a bearer token', async () => {
    const { createCapsGraphqlFetcher } = await import('../src/graphql-explorer-fetcher.mjs');
    let request;
    const fetcher = createCapsGraphqlFetcher({
        endpoint: '/api/graphql', origin: 'https://caps.example.org', csrfToken: 'test-csrf',
        fetchImpl: async (url, options) => {
            request = { url, options };
            return new Response(JSON.stringify({ data: { apiVersion: '1' } }), {
                headers: { 'Content-Type': 'application/json' },
            });
        },
    });
    const result = await fetcher(
        { query: '{ apiVersion }', variables: {}, operationName: null },
        { headers: { Authorization: 'Bearer not-used' } }
    );
    assert.deepEqual(result, { data: { apiVersion: '1' } });
    assert.equal(request.url, 'https://caps.example.org/api/graphql');
    assert.equal(request.options.credentials, 'same-origin');
    assert.equal(request.options.redirect, 'error');
    assert.equal(request.options.cache, 'no-store');
    assert.deepEqual(request.options.headers, {
        'Content-Type': 'application/json', 'X-CSRF-Token': 'test-csrf',
    });
    assert.deepEqual(JSON.parse(request.options.body), {
        query: '{ apiVersion }', variables: {}, operationName: null,
    });
});

test('rejects external endpoints and missing CSRF tokens', async () => {
    const { createCapsGraphqlFetcher } = await import('../src/graphql-explorer-fetcher.mjs');
    assert.throws(() => createCapsGraphqlFetcher({
        endpoint: 'https://outside.example/api/graphql',
        origin: 'https://caps.example.org', csrfToken: 'test-csrf',
    }));
    assert.throws(() => createCapsGraphqlFetcher({
        endpoint: '/api/graphql', origin: 'https://caps.example.org', csrfToken: '',
    }));
});

test('reports expired sessions or non-JSON responses without rendering HTML', async () => {
    const { createCapsGraphqlFetcher } = await import('../src/graphql-explorer-fetcher.mjs');
    const fetcher = createCapsGraphqlFetcher({
        endpoint: '/api/graphql', origin: 'https://caps.example.org', csrfToken: 'test-csrf',
        fetchImpl: async () => new Response('<html>login</html>', { status: 403 }),
    });
    await assert.rejects(fetcher({ query: '{ apiVersion }' }), /HTTP 403/);
});

test('editor history is isolated to the current page', async () => {
    const { createMemoryStorage } = await import('../src/graphql-explorer-fetcher.mjs');
    const first = createMemoryStorage();
    first.setItem('query', 'private');
    assert.equal(first.getItem('query'), 'private');
    assert.equal(createMemoryStorage().getItem('query'), null);
    first.clear();
    assert.equal(first.length, 0);
});
