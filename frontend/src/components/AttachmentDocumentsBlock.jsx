'use strict';

import React from 'react';
import Attachment from './Attachment';
import Card from './Card';
import Share from './Share';

/**
 * Attachments, comments and requests of opinion on a proposal, in chronological order.
 *
 * Properties:
 *
 *  info_text: optional text displayed before the list
 *  user: the logged user; if given, the attachments that they can delete have a delete button
 *  onDeleteClicked: callback for the delete button
 *  showSignatures: load the digital signatures of the PDF files
 *  children: displayed after the list
 */
function AttachmentDocumentsBlock({ root, controller, title, attachments, auths, info_text, user,
    onDeleteClicked, showSignatures, className, children }) {
    if (attachments.length + auths.length == 0 && !children) {
        return "";
    }

    const rows = [
        ...attachments.map(a => ({
            created: a.created,
            element: <Attachment key={"attachment-" + a.id} root={root} controller={controller} attachment={a}
                showSignatures={showSignatures}
                showDeleteButton={user && (user.admin || user.id === a.user_id)}
                onDeleteClicked={onDeleteClicked} />
        })),
        ...auths.map(a => ({
            created: a.created,
            element: <Share key={"proposal-share-" + a.id} auth={a} />
        })),
    ];
    rows.sort((a, b) => new Date(a.created) - new Date(b.created));

    return <Card title={title} className={className}>
        { info_text && <p>{info_text}</p> }
        <ul className="attachments">
            { rows.map(row => row.element) }
        </ul>
        { children }
    </Card>;
}

export default AttachmentDocumentsBlock;
