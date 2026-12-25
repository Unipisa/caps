'use strict'

import React, { useRef, useState } from 'react';
import $ from 'jquery';
import 'bootstrap';

/**
 * Dropdown used to ask somebody an opinion on a proposal or on a form.
 * The email address is passed to the onShare callback.
 */
function ShareButton({ onShare }) {
    const [email, setEmail] = useState("");
    const toggle_ref = useRef(null);

    function onSubmit(evt) {
        evt.preventDefault();
        onShare(email);
        setEmail("");
        $(toggle_ref.current).dropdown('hide');
    }

    return <div className="dropdown">
        <button type="button" ref={toggle_ref} className="btn btn-sm btn-primary dropdown-toggle" data-toggle="dropdown">
            Richiedi parere
        </button>
        <div className="dropdown-menu p-3" style={{ minWidth: "min(450px, 80vw)" }}>
            <form onSubmit={onSubmit}>
                <div className="form-group">
                    <label htmlFor="share-email">Email</label>
                    <input className="form-control" type="email" id="share-email" required maxLength="255"
                        value={email} onChange={evt => setEmail(evt.target.value)} />
                </div>
                <input type="submit" className="btn btn-primary" value="Richiedi parere" />
            </form>
        </div>
    </div>;
}

export default ShareButton;
