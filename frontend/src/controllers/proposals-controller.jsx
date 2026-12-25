import CapsAppController from './app-controller';

import React from 'react';
import ReactDOM from 'react-dom';
import { ProposalEdit } from '../components/ProposalEdit';
import { ProposalView } from '../components/ProposalView';
import Proposals from '../components/Proposals';

class CapsProposalsController extends CapsAppController {
    edit(params) {
        const id = (params.pass.length > 0) ? params.pass[0] : undefined;
        const onSaved = proposal => {
            window.location.href = this.root + (proposal.state === 'draft'
                ? 'users/view'
                : `proposals/view/${proposal.id}`);
        };

        ReactDOM.render(
            <ProposalEdit root={this.root} id={id} onSaved={onSaved}></ProposalEdit>,
            document.querySelector('#app')
        );
    }

    view(params) {
        ReactDOM.render(
            <ProposalView root={this.root} id={params.pass[0]} csrfToken={params._csrfToken}></ProposalView>,
            document.querySelector('#app')
        );
    }

    index(params) {
        ReactDOM.render(
            <Proposals
                root={this.root}
                csrfToken={params._csrfToken}></Proposals>,
            document.querySelector('#app')
        );
    }
}

export default CapsProposalsController;
