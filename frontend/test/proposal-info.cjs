const assert = require('node:assert/strict');
const { describe, it } = require('node:test');
const { JSDOM } = require('jsdom');
const { buildSync, build } = require('esbuild');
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

    it('forwards the profile CSRF token through the proposal list to the duplicate form', async function () {
        const profileFilename = path.join(__dirname, 'profile.bundle.cjs');
        const profileBundle = await build({
            entryPoints: [path.join(__dirname, '../src/components/UserProfile.jsx')],
            bundle: true, platform: 'node', format: 'cjs', packages: 'external', write: false,
            plugins: [{
                name: 'omit-bootstrap-dom-initialization',
                setup(build) {
                    build.onResolve({ filter: /^bootstrap$/ }, () => ({ path: 'bootstrap', namespace: 'empty' }));
                    build.onLoad({ filter: /.*/, namespace: 'empty' }, () => ({ contents: '', loader: 'js' }));
                },
            }],
        });
        const profileModule = new Module(profileFilename, module);
        profileModule.filename = profileFilename;
        profileModule.paths = module.paths;
        profileModule._compile(profileBundle.outputFiles[0].text, profileFilename);
        const profile = new profileModule.exports.default({ root: '/caps/', csrfToken: 'profile-csrf-token' });
        profile.state = {
            ...profile.state,
            settings: { 'user-instructions': '' },
            user: { id: 1, name: 'Student', number: '123' },
            logged_user: { id: 1, admin: false, supervisor: false },
            proposals: [{
                id: 42, state: 'approved', modified: '2026-11-29T12:00:00Z',
                curriculum: { name: 'Mathematics', degree: { name: 'Degree', academic_year: 2026 } },
            }],
            forms: [], form_templates_enabled: false, degree_sessions_enabled: false,
        };
        const dom = new JSDOM(ReactDOMServer.renderToStaticMarkup(profile.renderPage()));
        try {
            const form = dom.window.document.querySelector('form[action="/caps/proposals/duplicate/42"]');
            assert.ok(form);
            assert.equal(form.querySelector('input[name="_csrfToken"]').value, 'profile-csrf-token');
        } finally {
            dom.window.close();
        }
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
