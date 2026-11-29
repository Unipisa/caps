<?php

namespace App\Controller\Api\v1;

use App\Controller\Api\v1\RestController;
use App\Model\Entity\FormAuth;

class FormAuthsController extends RestController {
    public static $associations = [ 'Forms' ];
    public $allowedFilters = [
        'user_id' => ['type' => Integer::class, 'dbfield' => 'Forms.user_id'],
        'form_id' => Integer::class,
    ];

    public function index() {
        $d = $this->FormAuths->find('all', 
            [ 'contain' => FormAuthsController::$associations ]
        );

        if (!$this->user->isAdmin()) {
            $d = $d->where(['Forms.user_id' => $this->user['id']]);
        }

        $d = $this->applyFilters($d);

        foreach($d as $x) {
            unset($x['secret']);
        }

        $this->JSONResponse(ResponseCode::Ok, $d);
    }
}