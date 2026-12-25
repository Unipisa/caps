'use strict';

import React, { useEffect, useRef } from 'react';
import { formatDate } from '../modules/dates';
import CapsAttachment from '../modules/attachment';

/**
 * The digital signatures of a PDF file: they are loaded after the page, since
 * checking them may take some time.
 */
function Signatures({ id, url }) {
    const ref = useRef(null);

    useEffect(() => {
        new CapsAttachment(ref.current);
    }, [url]);

    return <span ref={ref} data-id={id} data-signature-url={url}></span>;
}

function Attachment({ root, controller, onDeleteClicked, attachment, showDeleteButton, showSignatures }) {
    const api_base = root + (controller || 'attachments');

    const deleteHandler = () => {
        if (onDeleteClicked) {
            onDeleteClicked(attachment);
        }
    }
    
    if (attachment.type === 'auth') {
        return <li className="card border-left-warning mb-2">
            <div className="card-body p-1">
            Richiesta di parere inviata a <strong>{attachment.email}</strong>
            {" "}&mdash; {formatDate(attachment.created)}
            </div>
        </li>
    } else {
        return <li className="card border-left-info mb-2">
            <div className="card-body p-1">
                {attachment.comment && 
                    <div>{attachment.comment}</div>
                }
                {attachment.filename && <div>
                    <a href={api_base + '/view/' + attachment.id}>{attachment.filename}</a>
                    {showSignatures && /\.pdf$/i.test(attachment.filename) &&
                        <Signatures id={attachment.id} url={`${api_base}/signatures/${attachment.id}.json`} />}
                </div>}
                <div className="d-sm-flex align-items-center justify-content-between">
                    <div>
                        <strong>{attachment.user.name}</strong>
                        {attachment.created && <> &mdash; {formatDate(attachment.created)}</>}
                    </div>
                    {showDeleteButton && <button className="btn btn-sm btn-danger" onClick={deleteHandler}>Elimina</button>}
                </div>
            </div>
        </li>
    }
}

export default Attachment;
