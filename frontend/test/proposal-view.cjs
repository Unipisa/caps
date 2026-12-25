const assert = require('node:assert/strict');
const { test, after } = require('node:test');
const { JSDOM } = require('jsdom');
const { buildSync } = require('esbuild');
const Module = require('node:module');
const path = require('node:path');

// Initialize React 17's scheduler before installing the DOM so it uses Node
// timers instead of a persistent MessageChannel that keeps the test alive.
require('scheduler');

const dom = new JSDOM('<meta name="csrfToken" content="csrf"><div id="app"></div>',
    { url: 'http://localhost/', pretendToBeVisual: true });
global.window = dom.window;
global.document = dom.window.document;
global.navigator = dom.window.navigator;
global.Caps = { root: '/caps/' };
const React = require('react');
const ReactDOM = require('react-dom');
const { act, Simulate } = require('react-dom/test-utils');
const filename = path.join(__dirname, 'proposal-view.bundle.cjs');
const bundle = buildSync({
    entryPoints: [path.join(__dirname, '../src/components/ProposalView.jsx')],
    bundle: true, platform: 'node', format: 'cjs', packages: 'external', write: false,
});
const compiled = new Module(filename, module);
compiled.filename = filename;
compiled.paths = module.paths;
compiled._compile(bundle.outputFiles[0].text, filename);
const ProposalView = compiled.exports.default;

after(() => dom.window.close());

const student = { id: 1, name: 'Mario Rossi', admin: false };
const admin = { id: 2, name: 'Admin', admin: true };

function sampleProposal(fields = {}) {
    return {
        id: 42, user_id: 1, user: student, state: 'submitted', note: 'Una nota <b>',
        can_add_attachment: true,
        curriculum: {
            name: 'Curriculum generale', notes: '<em>note del curriculum</em>',
            degree: {
                name: 'Matematica', academic_year: 2099, enable_sharing: 1,
                submission_message: '<strong>Piano inviato</strong>', approval_message: 'Piano accettato',
            },
        },
        chosen_exams: [
            { id: 1, chosen_year: 2, credits: 6, compulsory_group: { group: { name: 'Gruppo A' } },
                exam: { code: 'B2', name: 'Algebra', sector: 'MAT/02', tags: [{ name: 'x' }, { name: 'y' }] } },
            { id: 2, chosen_year: 1, credits: 9, compulsory_exam: { id: 1 },
                exam: { code: 'A1', name: 'Analisi', sector: 'MAT/05', tags: [] } },
            { id: 3, chosen_year: 1, credits: 6, free_choice_exam: { id: 1 },
                exam: { code: 'A2', name: 'Logica', sector: 'MAT/01', tags: [] } },
        ],
        chosen_free_choice_exams: [{ id: 1, chosen_year: 1, credits: 3, name: 'Esame esterno' }],
        attachments: [
            { id: 8, user_id: 2, user: admin, filename: 'piano.txt', comment: '', created: '2026-03-01T10:00:00Z' },
            { id: 7, user_id: 1, user: student, filename: null, comment: 'Primo commento', created: '2026-01-01T10:00:00Z' },
        ],
        auths: [{ id: 5, email: 'docente@example.org', created: '2026-02-01T10:00:00Z' }],
        ...fields,
    };
}

/**
 * Render the page with a fake server; run the callback with the container and the requests other than GET.
 */
async function withPage(user, proposal, callback) {
    const container = document.getElementById('app');
    const requests = [];
    const server = { proposal, failure: null };
    global.fetch = async (url, { method, headers, body }) => {
        let res = { code: 200, data: null };
        if (method !== 'GET') {
            assert.equal(headers['X-CSRF-Token'], 'csrf');
            const data = JSON.parse(body);
            requests.push([method, url, data]);
            if (server.failure) res = server.failure;
            else if (data.state) server.proposal = { ...server.proposal, ...data };
        } else if (url.startsWith('/caps/api/v1/status')) {
            res.data = { user };
        } else {
            assert.ok(url.startsWith('/caps/api/v1/proposals/42'));
            res = server.proposal ? { code: 200, data: server.proposal } : { code: 404, message: 'Proposal not found' };
        }
        return { json: async () => res };
    };
    try {
        await act(async () => {
            ReactDOM.render(React.createElement(ProposalView, { root: '/caps/', id: '42', csrfToken: 'csrf' }), container);
        });
        await callback(container, requests, server);
    } finally {
        act(() => { ReactDOM.unmountComponentAtNode(container); });
        delete global.fetch;
    }
}

const button = (container, text) =>
    [...container.querySelectorAll('button')].find(el => el.textContent.trim() === text);
const shareForm = container => container.querySelector('#share-email')?.closest('form');

test('shows the proposal, its exams by year and the comments in chronological order', async () => {
    await withPage(student, sampleProposal(), async container => {
        assert.equal(container.querySelector('h1').textContent, 'Piano di Studi di Mario Rossi');
        assert.equal(container.querySelector('strong').textContent, 'Piano inviato');
        assert.equal(container.querySelector('em').textContent, 'note del curriculum');
        assert.ok(container.textContent.includes('2099/00'));
        assert.ok(container.textContent.includes('Una nota <b>'));

        const titles = [...container.querySelectorAll('.card-header')].map(el => el.textContent);
        assert.deepEqual(titles, ['Primo anno', 'Secondo anno', 'Nota', 'Allegati e commenti']);
        const rows = [...container.querySelectorAll('.table-responsive-md tbody tr')]
            .map(row => [...row.children].map(cell => cell.textContent.trim()));
        assert.deepEqual(rows, [
            ['A1', 'Analisi', 'MAT/05', '9', 'Obbligatorio'],
            ['A2', 'Logica', 'MAT/01', '6', 'A scelta libera'],
            ['', 'Esame esterno', '', '3', ''],
            ['', '', '', '18', ''],
            ['B2', 'Algebra x, y', 'MAT/02', '6', 'Gruppo A'],
            ['', '', '', '6', ''],
        ]);

        const events = [...container.querySelectorAll('ul.attachments > li')].map(el => el.textContent);
        assert.equal(events.length, 3);
        assert.ok(events[0].includes('Primo commento'));
        assert.ok(events[1].includes('docente@example.org'));
        assert.ok(events[2].includes('piano.txt'));
        assert.ok(container.querySelector('a[href="/caps/attachments/view/8"]'));
        assert.ok(container.querySelector('a[href="/caps/proposals/pdf/42?show_comments=1"]'));
    });
});

test('students can share and comment their proposal, but not evaluate it or delete the comments of others', async () => {
    await withPage(student, sampleProposal(), async container => {
        assert.equal(button(container, 'Accetta'), undefined);
        assert.equal(button(container, 'Rifiuta'), undefined);
        assert.ok(shareForm(container));
        const items = [...container.querySelectorAll('ul.attachments > li')];
        assert.deepEqual(items.map(el => !!button(el, 'Elimina')), [true, false, false]);

        const form = container.querySelector('#add-attachment form');
        assert.equal(form.getAttribute('action'), '/caps/attachments/add');
        assert.equal(form.getAttribute('enctype'), 'multipart/form-data');
        assert.equal(form.querySelector('[name="_csrfToken"]').value, 'csrf');
        assert.equal(form.querySelector('[name="proposal_id"]').value, '42');
        assert.ok(form.querySelector('[name="comment"]') && form.querySelector('[name="data"]'));
    });
});

test('sharing and comments follow the degree settings, the state and the permissions', async () => {
    const degree = enable_sharing => {
        const proposal = sampleProposal();
        proposal.curriculum.degree.enable_sharing = enable_sharing;
        return proposal;
    };
    for (const [user, proposal, expected] of [
        [admin, degree(0), false], [admin, degree(2), true], [student, degree(2), false],
        [admin, sampleProposal({ state: 'approved' }), false],
        [{ id: 3, admin: false }, sampleProposal(), false],
    ]) {
        await withPage(user, proposal, async container => assert.equal(!!shareForm(container), expected));
    }
    await withPage({ id: 3, supervisor: true }, sampleProposal({ can_add_attachment: false }), async container => {
        assert.equal(container.querySelector('#add-attachment'), null);
    });
});

test('administrators can evaluate and share a submitted proposal', async () => {
    await withPage(admin, sampleProposal(), async (container, requests) => {
        const email = container.querySelector('#share-email');
        act(() => Simulate.change(email, { target: { value: 'altro@example.org' } }));
        await act(async () => Simulate.submit(shareForm(container)));
        assert.ok(container.textContent.includes('Inviata richiesta di parere a: altro@example.org'));

        await act(async () => Simulate.click(button(container, 'Accetta')));
        assert.deepEqual(requests, [
            ['POST', '/caps/api/v1/proposals/42/share', { email: 'altro@example.org' }],
            ['PATCH', '/caps/api/v1/proposals/42', { state: 'approved' }],
        ]);
        assert.ok(container.textContent.includes('Piano di studi approvato'));
        assert.ok(container.textContent.includes('Piano accettato'));
        assert.equal(container.querySelector('.badge-success').textContent, 'Approvato');
        assert.equal(button(container, 'Accetta'), undefined);
    });
});

test('errors are reported', async () => {
    const log = console.log;
    console.log = () => {};
    try {
        await withPage(admin, sampleProposal(), async (container, requests, server) => {
            server.failure = { code: 500, message: 'Error while saving the proposal.' };
            await act(async () => Simulate.click(button(container, 'Rifiuta')));
            assert.ok(container.textContent.includes('Error while saving the proposal.'));
            assert.ok(!container.textContent.includes('Piano di studi rifiutato'));
            assert.ok(button(container, 'Rifiuta'));
        });
        await withPage(admin, null, async container => {
            assert.ok(container.textContent.includes('Proposal not found'));
            assert.ok(!container.textContent.includes('Caricamento'));
        });
    } finally {
        console.log = log;
    }
});

test('comments are deleted after a confirmation, with a CSRF protected form', async () => {
    let submitted = null;
    dom.window.HTMLFormElement.prototype.submit = function () { submitted = this; };
    await withPage(student, sampleProposal(), async container => {
        await act(async () => Simulate.click(button(container, 'Elimina')));
        assert.equal(submitted, null);
        assert.ok(container.textContent.includes('Eliminare il commento?'));
        await act(async () => Simulate.click(button(container, 'Ok')));
        assert.equal(submitted.getAttribute('action'), '/caps/attachments/delete/7');
        assert.equal(submitted.method, 'post');
        assert.equal(submitted.querySelector('[name="_csrfToken"]').value, 'csrf');
    });
});
