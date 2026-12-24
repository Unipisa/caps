<?php

namespace App\Controller\Api\v1;

use App\Controller\AppController;
use App\Controller\Api\v1\RestController;

class UsersController extends RestController
{
    function get($id) {
        if ($id != $this->user['id'] && !$this->user->isAdmin()) {
            $this->JSONResponse(ResponseCode::Forbidden, [], 'Cannot access another user profile');
            return;
        }

        // Documents attached to a user are only visible to administrators, as in DocumentsController
        $contain = $this->user->isAdmin() ? ['Documents', 'Documents.Users', 'Documents.Owners'] : [];
        $user_entry = $this->Users->get($id, contain: $contain);

        $this->JSONResponse(ResponseCode::Ok, $user_entry);
    }
}