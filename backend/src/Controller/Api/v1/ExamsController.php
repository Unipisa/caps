<?php

namespace App\Controller\Api\v1;

use App\Controller\Api\v1\RestController;

class ExamsController extends RestController {

    public static $associations = [];

    public function index() {
        $exams = $this->Exams->find('all');
        $this->JSONResponse(ResponseCode::Ok, $this->applyFilters($exams));
    }

}