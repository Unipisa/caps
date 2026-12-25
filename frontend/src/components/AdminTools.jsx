'use strict'

import React from 'react'

/**
 * Buttons to approve or reject a submitted proposal or form.
 */
function AdminTools({ user, item, onSetState }) {
    if (!user || !user.admin) return "";
    if (!item || item.state != 'submitted') return "";

    return <>
        <button type="button" 
            className="btn btn-sm btn-success mr-2"
            onClick={() => onSetState("approved", "approvato") }>
            <i className="fas fa-check" /> <span className="d-none d-md-inline">Accetta</span>
        </button>
        <button type="button" 
            className="btn btn-sm btn-danger mr-2"
            onClick={() => onSetState("rejected", "rifiutato") }>
            <i className="fas fa-times" /> <span className="d-none d-md-inline">Rifiuta</span>
        </button>
    </>
}

export default AdminTools;
