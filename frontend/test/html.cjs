const assert = require('node:assert/strict');
const { it } = require('node:test');
const { buildSync } = require('esbuild');
const Module = require('node:module');
const path = require('node:path');

const bundle = buildSync({
    entryPoints: [path.join(__dirname, '../src/modules/html.js')],
    bundle: true, platform: 'node', format: 'cjs', write: false,
});
const compiled = new Module('html.bundle.cjs', module);
compiled._compile(bundle.outputFiles[0].text, 'html.bundle.cjs');
const { escapeHtml } = compiled.exports;

it('escapes text for HTML content and attributes', function () {
    assert.equal(escapeHtml(`<img src=x onerror="a('&')">`),
        '&lt;img src=x onerror=&quot;a(&#39;&amp;&#39;)&quot;&gt;');
    assert.equal(escapeHtml(undefined), '');
    assert.equal(escapeHtml(123456), '123456');
});
