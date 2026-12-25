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
global.Caps = { root: '/caps/', params: { settings: { cds: 'Matematica' } } };
global.confirm = () => true;
const React = require('react');
const ReactDOM = require('react-dom');
const { act, Simulate } = require('react-dom/test-utils');
const filename = path.join(__dirname, 'proposal-edit.bundle.cjs');
const bundle = buildSync({
    entryPoints: [path.join(__dirname, '../src/components/ProposalEdit.jsx')],
    bundle: true, platform: 'node', format: 'cjs', packages: 'external', write: false,
});
const compiled = new Module(filename, module);
compiled.filename = filename;
compiled.paths = module.paths;
compiled._compile(bundle.outputFiles[0].text, filename);
const ProposalEdit = compiled.exports.default;

after(() => dom.window.close());

const analysis = { id: 11, code: 'A', name: 'Analisi', credits: 9 };
const algebra = { id: 12, code: 'B', name: 'Algebra', credits: 6 };
const logic = { id: 13, code: 'C', name: 'Logica', credits: 6 };
const degree = { id: 1, name: 'Matematica', academic_year: 2025, years: 1, default_group_id: null };
const curriculum = {
    id: 2, name: 'Generale', notes: '', credits: [15], degree,
    compulsory_exams: [{ id: 21, position: 1, year: 1, exam_id: 11, exam: analysis }],
    compulsory_groups: [{ id: 22, position: 2, year: 1, group_id: 5 }],
    free_choice_exams: [],
};
const draft = {
    id: 42, state: 'draft', note: 'Nota', curriculum: { id: 2 }, attachments: [], auths: [],
    chosen_exams: [
        { exam: analysis, compulsory_exam_id: 21, compulsory_group_id: null, free_choice_exam_id: null, chosen_year: 1 },
        { exam: algebra, compulsory_exam_id: null, compulsory_group_id: 22, free_choice_exam_id: null, chosen_year: 1 },
        { exam: logic, compulsory_exam_id: null, compulsory_group_id: null, free_choice_exam_id: null, chosen_year: 1 },
    ],
    chosen_free_choice_exams: [{ name: 'Erasmus', credits: 3, chosen_year: 1 }],
};
const answers = {
    'degrees': [degree], 'exams': [analysis, algebra, logic], 'proposals/42': draft, 'curricula/2': curriculum,
    'curricula': [curriculum], 'groups': [{ id: 5, name: 'Gruppo', exams: [algebra, logic] }],
};

/**
 * Open the page with a fake server; `failures` are the answers to the first requests that save the proposal.
 */
async function withPage(id, failures, callback) {
    const container = document.getElementById('app');
    const requests = [];
    const saved = [];
    global.fetch = async (url, { method, headers, body }) => {
        if (method === 'GET') {
            const data = structuredClone(answers[url.replace('/caps/api/v1/', '').split('?')[0]]);
            assert.ok(data, url);
            return { json: async () => ({ code: 200, data, pagination: {} }) };
        }
        assert.equal(headers['X-CSRF-Token'], 'csrf');
        const data = JSON.parse(body);
        requests.push([method, url, data]);
        const res = failures.shift() || { code: 200, data: { id: 42, state: data.state } };
        return { json: async () => res };
    };
    const settle = () => act(async () => { await new Promise(resolve => setTimeout(resolve, 20)); });
    try {
        await act(async () => {
            ReactDOM.render(React.createElement(ProposalEdit, {
                root: '/caps/', id, onSaved: proposal => saved.push(proposal),
            }), container);
        });
        await settle();
        await callback(container, requests, saved, settle);
    } finally {
        act(() => { ReactDOM.unmountComponentAtNode(container); });
        delete global.fetch;
    }
}

const button = (container, text) =>
    [...container.querySelectorAll('button')].find(el => el.textContent.trim() === text);
const byYear = rows => rows.sort((a, b) => a.exam_id - b.exam_id);

test('drafts are submitted through the API with the selected exams', async () => {
    await withPage('42', [], async (container, requests, saved) => {
        assert.equal(button(container, 'Sottometti piano di studio').disabled, false);
        await act(async () => Simulate.click(button(container, 'Sottometti piano di studio')));

        assert.equal(requests.length, 1);
        const [method, url, { chosen_exams, ...content }] = requests[0];
        assert.deepEqual([method, url], ['PATCH', '/caps/api/v1/proposals/42']);
        assert.deepEqual(content, {
            curriculum_id: 2, note: 'Nota', state: 'submitted',
            chosen_free_choice_exams: [{ name: 'Erasmus', credits: 3, chosen_year: 1 }],
        });
        const none = { compulsory_exam_id: null, compulsory_group_id: null, free_choice_exam_id: null };
        assert.deepEqual(byYear(chosen_exams), [
            { exam_id: 11, chosen_year: 1, credits: 9, ...none, compulsory_exam_id: 21 },
            { exam_id: 12, chosen_year: 1, credits: 6, ...none, compulsory_group_id: 22 },
            { exam_id: 13, chosen_year: 1, credits: 6, ...none },
        ]);
        assert.deepEqual(saved, [{ id: 42, state: 'submitted' }]);
    });
});

test('the choices are kept in the page if the proposal cannot be saved', async () => {
    const failure = { code: 403, message: 'Non è possibile sottomettere più di un piano alla volta' };
    await withPage('42', [failure], async (container, requests, saved) => {
        const name = container.querySelector('input.exam');
        await act(async () => Simulate.change(name, { target: { value: 'Esame a Parigi' } }));
        await act(async () => Simulate.click(button(container, 'Sottometti piano di studio')));

        assert.deepEqual(saved, []);
        assert.ok(container.querySelector('.alert-danger').textContent.includes('più di un piano alla volta'));
        assert.equal(container.querySelector('input.exam').value, 'Esame a Parigi');

        await act(async () => Simulate.click(button(container, 'Salva bozza')));
        assert.equal(requests[1][2].state, 'draft');
        assert.equal(requests[1][2].chosen_free_choice_exams[0].name, 'Esame a Parigi');
        assert.deepEqual(requests[0][2].chosen_exams, requests[1][2].chosen_exams);
        assert.deepEqual(saved, [{ id: 42, state: 'draft' }]);
    });
});

test('new proposals are created, ignoring the choices that are still empty', async () => {
    await withPage(undefined, [], async (container, requests, saved, settle) => {
        for (const i of [0, 1]) {
            act(() => Simulate.change(container.querySelectorAll('select')[i], { target: { value: 0 } }));
            await settle();
        }
        const add = [...container.querySelectorAll('button')].filter(el => el.textContent.startsWith('Aggiungi esame'));
        assert.equal(add.length, 2);
        for (const el of add) await act(async () => Simulate.click(el));

        await act(async () => Simulate.click(button(container, 'Salva bozza')));
        assert.deepEqual(requests[0].slice(0, 2), ['POST', '/caps/api/v1/proposals']);
        assert.deepEqual(requests[0][2], {
            curriculum_id: 2, note: '', state: 'draft', chosen_free_choice_exams: [],
            chosen_exams: [{ exam_id: 11, chosen_year: 1, credits: 9,
                compulsory_exam_id: 21, compulsory_group_id: null, free_choice_exam_id: null }],
        });
        assert.equal(saved.length, 1);
    });
});
