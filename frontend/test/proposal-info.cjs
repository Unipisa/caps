const assert = require('node:assert/strict');
const { describe, it } = require('node:test');
const { JSDOM } = require('jsdom');
const { buildSync } = require('esbuild');
const Module = require('node:module');
const path = require('node:path');
const ReactDOMServer = require('react-dom/server');

const filename = path.join(__dirname, 'proposal-info.bundle.cjs');
const bundle = buildSync({
    entryPoints: [path.join(__dirname, '../src/components/ProposalInfo.jsx')],
    bundle: true, platform: 'node', format: 'cjs', packages: 'external', write: false,
});
const compiled = new Module(filename, module);
compiled.filename = filename;
compiled.paths = module.paths;
compiled._compile(bundle.outputFiles[0].text, filename);
const ProposalInfo = compiled.exports.default;

function component(state) {
    return new ProposalInfo({
        root: '/caps/', csrfToken: 'csrf-regression-token',
        proposal: { id: 42, state },
    });
}

describe('ProposalInfo mutation controls', function () {
    it('duplicates through a native POST form with a CSRF token', function () {
        const dom = new JSDOM(ReactDOMServer.renderToStaticMarkup(component('approved').renderButtons()));
        try {
            const form = dom.window.document.querySelector('form');
            assert.ok(form);
            assert.equal(form.getAttribute('action'), '/caps/proposals/duplicate/42');
            assert.equal(form.getAttribute('method'), 'post');
            assert.equal(form.querySelector('input[name="_csrfToken"]').value, 'csrf-regression-token');
            assert.ok(form.querySelector('button[type="submit"]'));
            assert.equal(dom.window.document.querySelector('a[href*="/duplicate/"]'), null);
        } finally {
            dom.window.close();
        }
    });

    it('prevents the surrounding card navigation without cancelling form submission', function () {
        const buttons = component('approved').renderButtons();
        const form = buttons.props.children.find(child => child && child.type === 'form');
        let stopped = false;
        let cancelled = false;
        form.props.onClick({
            stopPropagation() { stopped = true; },
            preventDefault() { cancelled = true; },
        });
        assert.equal(stopped, true);
        assert.equal(cancelled, false);
        assert.equal(form.props.onSubmit, undefined);
    });

    it('retains the GET edit link for drafts', function () {
        const dom = new JSDOM(ReactDOMServer.renderToStaticMarkup(component('draft').renderButtons()));
        try {
            assert.ok(dom.window.document.querySelector('a[href="/caps/proposals/edit/42"]'));
            assert.equal(dom.window.document.querySelector('form'), null);
        } finally {
            dom.window.close();
        }
    });
});
