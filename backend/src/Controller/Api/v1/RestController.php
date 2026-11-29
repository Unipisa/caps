<?php

namespace App\Controller\Api\v1;

use App\Controller\AppController;
use Cake\Event\EventInterface;
use \Cake\Routing\Router;
use Cake\Http\Exception\BadRequestException;
use Cake\Http\Exception\InternalErrorException;

enum ResponseCode : int {
    case Ok = 200;
    case BadRequest = 400;
    case Forbidden = 403;
    case NotFound = 404;
    case MethodNotAllowed = 405;
    case Error = 500;
}

function array_get_default($key, $array, $default=null) {
    if (array_key_exists($key, $array)) {
        return $array[$key];
    }
    return $default;
}

class RestController extends AppController {

    // A list of columns on which filtered queries are permitted. Override 
    // this in classes that inherit from RestController and then use 
    // RestController::applyFilters($query) to apply the filters automatically
    public $allowedFilters = [];

    private $paginationData = [
        'offset' => 0,
        'limit' => null,
        'total' => null,
        'sort' => null,
        'direction' => null
    ];

    protected function applyFilters($query) {
        $limit = $this->request->getQuery('_limit');
        $offset = $this->request->getQuery('_offset');
        foreach (['_limit' => $limit, '_offset' => $offset] as $name => $value) {
            if ($value !== null && (!is_scalar($value) || filter_var($value, FILTER_VALIDATE_INT, [
                'options' => ['min_range' => 0],
            ]) === false)) {
                throw new BadRequestException($name . ' must be a non-negative integer');
            }
        }
        $limit = $limit === null ? null : (int)$limit;
        $offset = $offset === null ? null : (int)$offset;
        $sort = $this->request->getQuery('_sort');
        $direction = $this->request->getQuery('_direction');

        foreach($this->allowedFilters as $field => $opts) {
            if (is_array($opts)) {
                $type = array_get_default('type', $opts);
                $options = array_get_default('options', $opts);
                $dbfield = array_get_default('dbfield', $opts, $field);
                $modifier = array_get_default('modifier', $opts);
            } else {
                $type = $opts;
                $options = null;
                $dbfield = $field;
                $modifier = null;
            }

            if ($sort != null && $sort == $field) {
                if ($direction == 'desc') {
                    $d = 'desc';
                }
                else if ($direction == 'asc' || $direction == null) {
                    $d = 'asc';
                }
                else {
                    throw new BadRequestException('Invalid direction for sorting: ' . $direction);
                }
    
                $query = $query->orderBy([ $dbfield => $d ]);
                $this->paginationData['sort'] = $sort;
                $this->paginationData['direction'] = $d;
            }
            
            // !!! PHP converts dots to underscores in query strings 
            $value = $this->request->getQuery(str_replace(".", "_", $field));
            if ($value === null) continue;

            if ($type === Boolean::class) {
                if ($value === "true") $value = True;
                else if ($value === "false") $value = False;
                else throw new BadRequestException("invalid value '" . $value . "' for boolean field '" . $field . "'");
            } else if ($type === Integer::class) {
                $value = intval($value);
            } else if ($type === String::class) {
                // pass
            } else {
                throw new InternalErrorException("internal error: '" . $field ."' has unknown type");
            }

            if ($options !== null && !in_array($value, $options)) {
                throw new BadRequestException("invalid value '" . $value . "' for field '" . $field . "'");
            }

            if ($modifier === 'LIKE') {
                $query = $query->where([$dbfield . " LIKE" => '%' . $value . '%']);
            } else if ($modifier === null) {
                $query = $query->where([ $dbfield => $value ]);
            } else {
                throw new InternalErrorException("internal error: '" . $field ."' has unknown modifier");
            }            
        }

        // FIXME: Are there any performance concerns with this?
        $this->paginationData['total'] = $query->count();

        if ($limit !== null) {
            $query = $query->limit($limit);
            $this->paginationData['limit'] = intval($limit);
        }

        if ($offset !== null) {
            // SQLite and MySQL both require LIMIT when OFFSET is used.
            if ($limit === null && $offset > 0) {
                $query = $query->limit(PHP_INT_MAX);
            }
            $query = $query->offset($offset);
            $this->paginationData['offset'] = intval($offset);
        }        

        return $query;
    }

    protected function JSONResponse(ResponseCode $code, mixed $data = null, ?string $message = null) : void {
        $this->viewBuilder()->setOption('serialize', 'response');
        $this->viewBuilder()->setClassName('\Cake\View\JsonView');

        if ($message == null) {
            switch ($code) {
                case ResponseCode::Ok:
                    $message = "OK";
                    break;
                case ResponseCode::Forbidden:
                    $message = "Forbidden";
                    break;
                case ResponseCode::NotFound:
                    $message = "Not Found";
                    break;
                case ResponseCode::MethodNotAllowed:
                    $message = "Method not allowed";
                    break;
                case ResponseCode::Error:
                    $message = "Internal server error";
                    break;
            }
        }

        $response = [
            'data' => $data, 
            'code' => $code->value, 
            'message' => $message,
            'pagination' => $this->paginationData
        ];
        $this->set('response', $response);
        $this->response = $this->response
            ->withStatus($code->value)
            ->withHeader('Access-Control-Allow-Origin', '*')
            ->withHeader('Access-Control-Allow-Methods', 'GET, POST, PUT, DELETE, OPTIONS')
            ->withHeader('Access-Control-Allow-Headers', 'Content-Type, Authorization');
    }

    function status() {
        /* We only expose the settings that are safe to view from the client-side */
        $settings = $this->getSettings();
        $safe_settings = [ 
            'user-instructions' => $settings['user-instructions'], 
            'cds' => $settings['cds'], 
            'disclaimer' => $settings['disclaimer'],
            'department' => $settings['department'], 
            'approval-signature-text' => $settings['approval-signature-text']
        ];

        // clean unwanted information
        unset($this->user['password']);
            
        $this->JSONResponse(ResponseCode::Ok, [
            'settings' => $safe_settings, 
            'user' => $this->user,
            'form_templates_enabled' => $this->form_templates_enabled,
            'degree_sessions_enabled' => $this->degree_sessions_enabled,
            'timezone' => $this->Caps['timezone'],
        ]);
    }

    protected function paginateQuery($query) {
        return $query;
    }

}

?>
