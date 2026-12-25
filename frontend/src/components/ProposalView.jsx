'use strict';

import restClient from '../modules/api';
import submitForm from '../modules/form-submission';
import React from 'react';
import AdminTools from './AdminTools';
import AttachmentDocumentsBlock from './AttachmentDocumentsBlock';
import Card from './Card';
import CapsPage from './CapsPage';
import LoadingMessage from './LoadingMessage';
import ShareButton from './ShareButton';
import { ProposalStateBadge, proposalColor } from './StateBadge';

const yearNames = { 1: "Primo anno", 2: "Secondo anno", 3: "Terzo anno" };

/**
 * Same rules as Api/v1/ProposalsController::share(), which has the final say.
 */
function canShare(proposal, user) {
    if (!user || proposal.state !== 'submitted') return false;
    switch (proposal.curriculum.degree.enable_sharing) {
        case 1: return user.admin || user.id === proposal.user_id;
        case 2: return user.admin;
        default: return false;
    }
}

export class ProposalView extends CapsPage {
    constructor(props) {
        super(props);

        this.state = {
            ...this.state,
            'proposal': null,
            'loadingFailed': false,
        };
    }

    async componentDidMount() {
        await Promise.all([super.componentDidMount(), this.loadProposal()]);
    }

    async loadProposal() {
        try {
            const proposal = await restClient.get(`proposals/${ this.props.id }`);
            this.setState({ proposal });
        } catch(e) {
            this.setState({ loadingFailed: true });
            this.flashCatch(e);
        }
    }

    async onSetState(state, message) {
        try {
            await restClient.patch(`proposals/${ this.state.proposal.id }`, { state });
            this.flashSuccess(`Piano di studi ${ message }`);
            await this.loadProposal();
        } catch(e) {
            this.flashCatch(e);
        }
    }

    async share(email) {
        try {
            await restClient.post(`proposals/${ this.state.proposal.id }/share`, { email });
            this.flashSuccess(`Inviata richiesta di parere a: ${ email }`);
            await this.loadProposal();
        } catch(e) {
            this.flashCatch(e);
        }
    }

    async onAttachmentDeleteClicked(attachment) {
        const title = attachment.filename ? "Eliminare l'allegato?" : "Eliminare il commento?";
        if (!await this.confirm(title, 'Questa operazione non è reversibile.')) return;

        submitForm(`${ this.props.root }attachments/delete/${ attachment.id }`, 'post',
            new URLSearchParams({ '_csrfToken': this.props.csrfToken }));
    }

    renderPage() {
        const { proposal, user } = this.state;

        if (proposal === null) {
            return this.state.loadingFailed ? "" : <LoadingMessage>
                Caricamento piano di studi...
            </LoadingMessage>;
        }

        const pdf_url = `${ this.props.root }proposals/pdf/${ proposal.id }`;

        return <>
            <h1>Piano di Studi di { proposal.user.name }</h1>
            <ProposalMessage proposal={proposal} />
            <Card className="my-2">
                <div className="d-flex mb-2">
                    <AdminTools user={user} item={proposal} onSetState={this.onSetState.bind(this)} />
                    { canShare(proposal, user) && <ShareButton onShare={this.share.bind(this)} /> }
                    <div className="flex-fill"></div>
                    <PdfLinks url={pdf_url} />
                </div>
                <ProposalSummary proposal={proposal} />
            </Card>
            <ProposalExams proposal={proposal} />
            { proposal.note && <Card className="my-2" title="Nota">
                <p style={{ whiteSpace: "pre-wrap" }}>{ proposal.note }</p>
            </Card> }
            <AttachmentDocumentsBlock className="my-2" title="Allegati e commenti" root={this.props.root}
                attachments={proposal.attachments} auths={proposal.auths}
                info_text={ user && user.id !== proposal.user_id && "Lo studente può vedere i commenti e gli allegati." }
                user={user} onDeleteClicked={this.onAttachmentDeleteClicked.bind(this)}
                showSignatures={true}>
                { proposal.can_add_attachment && <NewProposalAttachment
                    root={this.props.root} proposal={proposal} csrfToken={this.props.csrfToken} /> }
            </AttachmentDocumentsBlock>
        </>
    }
}

function ProposalMessage({ proposal }) {
    const degree = proposal.curriculum.degree;
    const message = {
        'approved': degree.approval_message,
        'submitted': degree.submission_message,
        'rejected': degree.rejection_message,
        'draft': "Questo piano di studi è una bozza"
    }[proposal.state];

    if (!message) return "";

    return <Card className={ `my-2 border-left-${ proposalColor(proposal) }` }>
        <div dangerouslySetInnerHTML={{ __html: message }} />
    </Card>;
}

/**
 * The links are rendered twice: as buttons on large screens, and inside a dropdown on small ones.
 */
function PdfLinks({ url }) {
    const links = [
        { href: url, text: "Scarica come PDF" },
        { href: `${ url }?show_comments=1`, text: "PDF inclusi i commenti" },
    ];

    return <>
        { links.map(({ href, text }) =>
            <a key={href} className="d-none d-md-inline-block btn btn-sm btn-primary ml-2" href={href}>
                <i className="fas fa-file-pdf mr-2"></i>{ text }
            </a>
        )}
        <div className="dropdown d-md-none">
            <button type="button" className="btn btn-sm btn-primary dropdown-toggle" data-toggle="dropdown" aria-label="PDF">
                <i className="fas fa-file-pdf"></i>
            </button>
            <div className="dropdown-menu dropdown-menu-right">
                { links.map(({ href, text }) =>
                    <a key={href} className="dropdown-item" href={href}>
                        <i className="fas fa-file-pdf mr-2"></i>{ text }
                    </a>
                )}
            </div>
        </div>
    </>;
}

function ProposalSummary({ proposal }) {
    const curriculum = proposal.curriculum;
    const year = curriculum.degree.academic_year;

    return <table className="table">
        <tbody>
            <tr><th>Stato</th><td><ProposalStateBadge proposal={proposal} /></td></tr>
            <tr><th>Corso di Laurea</th><td>{ curriculum.degree.name }</td></tr>
            <tr><th>Curriculum</th><td>{ curriculum.name }</td></tr>
            <tr>
                <th>Anno di immatricolazione</th>
                <td>{ year }/{ String((year + 1) % 100).padStart(2, '0') }</td>
            </tr>
            { curriculum.notes && <tr>
                <th>Note</th>
                <td dangerouslySetInnerHTML={{ __html: curriculum.notes }} />
            </tr> }
        </tbody>
    </table>;
}

function examGroup(chosen_exam) {
    if (chosen_exam.compulsory_group) return chosen_exam.compulsory_group.group?.name;
    if (chosen_exam.compulsory_exam) return "Obbligatorio";
    if (chosen_exam.free_choice_exam) return "A scelta libera";
    return "";
}

function ProposalExams({ proposal }) {
    const rows = [
        ...proposal.chosen_exams.map(e => ({
            key: `exam-${ e.id }`,
            year: e.chosen_year,
            code: e.exam.code,
            name: e.exam.name,
            tags: e.exam.tags.map(tag => tag.name).join(", "),
            sector: e.exam.sector,
            credits: e.credits,
            group: examGroup(e),
        })),
        ...proposal.chosen_free_choice_exams.map(e => ({
            key: `free-exam-${ e.id }`,
            year: e.chosen_year,
            name: e.name,
            credits: e.credits,
        })),
    ];
    const years = [...new Set(rows.map(row => row.year))].sort((a, b) => a - b);

    return years.map(year => {
        const year_rows = rows.filter(row => row.year === year);
        const credits = year_rows.reduce((total, row) => total + row.credits, 0);

        return <Card key={year} className="my-2" title={ yearNames[year] || `Anno ${ year }` }>
            <div className="table-responsive-md">
                <table className="table">
                    <thead>
                        <tr><th>Codice</th><th>Nome</th><th>Settore</th><th>Crediti</th><th>Gruppo</th></tr>
                    </thead>
                    <tbody>
                        { year_rows.map(row => <tr key={row.key}>
                            <td>{ row.code }</td>
                            <td>
                                { row.name }
                                { row.tags && <> <span className="badge badge-secondary badge-sm">{ row.tags }</span></> }
                            </td>
                            <td>{ row.sector }</td>
                            <td>{ row.credits }</td>
                            <td>{ row.group }</td>
                        </tr>)}
                        <tr><td></td><td></td><td></td><td><strong>{ credits }</strong></td><td></td></tr>
                    </tbody>
                </table>
            </div>
        </Card>;
    });
}

/**
 * This is a plain HTML form: the file is uploaded to the attachments controller, that
 * redirects back to this page.
 */
function NewProposalAttachment({ root, proposal, csrfToken }) {
    return <>
        <button type="button" className="dropdown-toggle btn btn-primary btn-sm"
            data-toggle="collapse" data-target="#add-attachment">
            Inserisci un nuovo allegato o commento
        </button>
        <div className="collapse my-3 mx-0" id="add-attachment">
            <div className="card border-left-primary p-3">
                <form action={`${ root }attachments/add`} method="post" encType="multipart/form-data">
                    <input type="hidden" name="_csrfToken" value={csrfToken} />
                    <input type="hidden" name="proposal_id" value={proposal.id} />
                    <div className="form-group">
                        <textarea className="form-control" name="comment" rows="5" aria-label="Commento"></textarea>
                    </div>
                    <div className="form-group">
                        <input type="file" name="data" aria-label="Allegato" />
                    </div>
                    <input type="submit" className="btn btn-primary" value="Aggiungi commento e/o allegato" />
                </form>
            </div>
        </div>
    </>;
}

export default ProposalView;
