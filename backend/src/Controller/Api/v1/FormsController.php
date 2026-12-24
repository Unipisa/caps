<?php

namespace App\Controller\Api\v1;

use App\Controller\Api\v1\RestController;
use App\Controller\FormNotificationsTrait;
use Cake\I18n\DateTime;
use App\Model\Entity\FormAuth;
use Cake\Utility\Security;
use Cake\Validation\Validation;
use Cake\Mailer\Mailer;
use Cake\Http\Exception\BadRequestException;


class FormsController extends RestController {

    use FormNotificationsTrait;

    private static $associations = [ 'Users', 'FormTemplates' ];

    // TODO: decidere come specificare i filtri per i campi associati
    public $allowedFilters = [ 
        'form_id' => Integer::class, 
        'user_id' => Integer::class,
        'state' => ['type' => String::class, 
                    'options' => ["draft", "submitted", "approved", "rejected"]],
        'user.surname' => [ 'type' => String::class, 
                            'dbfield' => "Users.surname",
                            'modifier' => "LIKE" ],
        'form_template.name' => [ 'type' =>  String::class,
                                'dbfield' => "FormTemplates.name",
                                'modifier' => "LIKE" ],
        'modified' => Integer::class,
        'date_submitted' => Integer::class,
        'date_managed' => Integer::class
        ];

    public function index() {
        $query = $this->request->getQuery();

        $forms = $this->Forms->find('all', contain: FormsController::$associations);

        $forms = $this->applyDataDateFilter($forms);
        $forms = $this->applyFilters($forms);

        // Check permissions
        if (!$this->user->isAdmin() && $this->user['id'] != $this->request->getQuery('user_id')) {
            $this->JSONResponse(ResponseCode::Forbidden);
            return;
        }

        // clean the resulting data
        foreach($forms as $form) {
            $form['data'] = $form->decodedData();
            unset($form['user']['password']);
            unset($form['form_template']['text']);
            unset($form['form_template']['code']);
        }

        $this->JSONResponse(ResponseCode::Ok, $forms);
    }

    private function applyDataDateFilter($query) {
        // PHP converts dots in query parameter names to underscores.
        $date = $this->request->getQuery('data__data');

        if ($date === null) {
            return $query;
        }

        $parsed = is_string($date)
            ? \DateTime::createFromFormat('!Y-m-d', $date)
            : false;

        if (!$parsed || $parsed->format('Y-m-d') !== $date) {
            throw new BadRequestException(
                'data.data must use the YYYY-MM-DD format'
            );
        }

        return $query->where(function ($exp, $query) use ($date) {
            $decodedData = $query->func()->json_unquote([
                'Forms.data' => 'identifier',
            ]);

            $extractedDate = $query->func()->json_extract([
                $decodedData,
                "'$.data'" => 'literal',
            ]);

            $unquotedDate = $query->func()->json_unquote([
                $extractedDate,
            ]);

            return $exp->eq($unquotedDate, $date, 'string');
        });
    }

    public function get($id) {
        try {
            $form = $this->Forms->get($id, contain: FormsController::$associations);
            $form['data'] = $form->decodedData();
        }
        catch (\Exception $e) {
            $this->JSONResponse(ResponseCode::NotFound);
            return;
        }

        if (! $this->user->canViewForm($form)) {
            $this->JSONResponse(ResponseCode::Forbidden);
            return;
        }

        $this->JSONResponse(ResponseCode::Ok, $form);
    }

    public function delete($id) {
        $form = $this->Forms->get($id);

        if (! $this->user->canDeleteForm($form)) {
            $this->JSONResponse(ResponseCode::Forbidden, null, 'The current user can not delete this form.');
            return;
        }

        try {
            $this->Forms->deleteOrFail($form);
        } catch (\Exception $e) {
            $this->log($e);
            $this->JSONResponse(ResponseCode::Error, null, 'Error while deleting the proposal');
            return;
        }

        $this->JSONResponse(ResponseCode::Ok);
    }

    public function patch($id) {
        $form = $this->Forms->get($id, contain: self::$associations);

        if (!$this->user['admin'] && $this->user['id'] != $form['user_id']) {
            $this->JSONResponse(ResponseCode::Forbidden, null, 'The current user cannot edit this form.');
            return;
        }

        $payload = json_decode((string)$this->request->getBody());
        if (!$payload instanceof \stdClass) {
            $this->JSONResponse(ResponseCode::BadRequest, null, 'Expected a JSON object.');
            return;
        }

        $hasState = property_exists($payload, 'state');
        $hasData = property_exists($payload, 'data');
        if ($hasState && !in_array($payload->state, ['draft', 'submitted', 'approved', 'rejected'], true)) {
            $this->JSONResponse(ResponseCode::BadRequest, null, 'Invalid form state.');
            return;
        }

        // Authorize the entire patch against the saved state before applying any fields.
        if ($hasState && !$this->user['admin'] && (
            $form['state'] !== 'draft' || !in_array($payload->state, ['draft', 'submitted'], true)
        )) {
            $this->JSONResponse(ResponseCode::Forbidden, null, 'The current user cannot make this state transition.');
            return;
        }
        if ($hasData && $form['state'] !== 'draft') {
            $this->JSONResponse(ResponseCode::Forbidden, null, 'Cannot modify the data of a non-draft form.');
            return;
        }

        $stateChanged = $hasState && $form['state'] !== $payload->state;

        if ($hasData) {
            $form['data'] = $payload->data;
        }
        if ($hasState) {
            $form['state'] = $payload->state;
            $form['date_managed'] = DateTime::now();
        }

        if (!$this->Forms->save($form)) {
            $this->JSONResponse(ResponseCode::Error, null, 'Error while saving the form.');
            return;
        }

        // A failed email is logged, but the new state has already been saved.
        if ($stateChanged && $form['state'] === 'approved') {
            $this->notifyApproval($form['id']);
        } elseif ($stateChanged && $form['state'] === 'rejected') {
            $this->notifyRejection($form['id']);
        }

        $this->JSONResponse(ResponseCode::Ok, $form);
    }

    public function post($id) {
        error_log("post form ".$id);
        // $path is something like /api/v1/forms/2050/share
        $path = parse_url($this->getRequest()->getRequestTarget(), PHP_URL_PATH);
        if (str_ends_with($path, "/share")) {
            return $this->share($id);
        } else {
            $this->JSONResponse(ResponseCode::Forbidden, null, "Bad request");
            return;
        }
    }

    function share($id) {
        error_log("share form ".$id);
        try {
            $form = $this->Forms->get($id, contain: array_merge(FormsController::$associations, [ 'FormAuths' ]));
            $form['data_expanded'] = $form->decodedData();
        } catch (\Exception $e) {
            $this->log($e);
            $this->JSONResponse(ResponseCode::NotFound, null, "Form not found");
            return;
        }
        if (!$this->user['admin'] && $this->user['id'] != $form['user_id']) {
            $this->JSONResponse(ResponseCode::Forbidden, null, "User cannot share this form");
            return;
        }

        if ($form['state'] != 'submitted') {
            $this->JSONResponse(ResponseCode::Forbidden, null, 'Si può chiedere un parere solo su form inviati.');
            return;
        }

        $data = json_decode($this->request->getBody());
        
        $form_auth = new FormAuth();
        $form_auth['form_id'] = $form['id'];
        $form_auth['email'] = $data->email;
        $form_auth['secret'] = base64_encode(Security::randomBytes(8));

        // Validate the email
        if (! Validation::email($form_auth['email']))
        {
            $this->JSONResponse(ResponseCode::BadRequest, 
                null, 'Email non valida');
            return;
        }

        if ($this->Forms->FormAuths->save($form_auth)) {
            $email = $this->createFormEmail($form)
            ->setTo($form_auth['email'])
            ->setSubject('[CAPS] richiesta di parere su modulo inviato');
            $email->setViewVars(['form_auth' => $form_auth]);
            $email->viewBuilder()->setTemplate('share_form');
            
            try {
                $email->send();
            } catch (\Exception $e) {
                $this->log($e);
                $this->log("Could not send the email: " . $e->getMessage());
            }
            $this->JSONResponse(ResponseCode::Ok, null, "inviato email a <{$form_auth['email']}> con richiesta di parere");
            return;
        } else {
            $this->JSONResponse(ResponseCode::Error, null, "Errore interno (database)");
            return;
        }
    }

    private function createFormEmail($form)
    {
        $email = new Mailer('default');

        // Find the address that need to be notified in Cc, if any
        $cc_addresses = array_map(
            function ($address) {
                return trim($address);
            },
            array_merge(
                explode(',', $this->getSetting('notified-emails')),
                explode(',', $form['form_template']['notify_emails']))
        );
        $cc_addresses = array_filter($cc_addresses, function ($address) {
            return trim($address) != "";
        });
        if (count($cc_addresses) > 0) {
            $email->addCc($cc_addresses);
        }

        $email->setViewVars([ 'settings' => $this->getSettings(), 'form' => $form ])
            ->setEmailFormat('html');

        return $email;
    }




}

?>
