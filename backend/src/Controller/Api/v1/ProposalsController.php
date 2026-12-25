<?php

namespace App\Controller\Api\v1;
use App\Controller\Api\v1\RestController;
use App\Model\Entity\Proposal;
use App\Model\Entity\ProposalAuth;
use Cake\Utility\Security;
use Cake\Validation\Validation;
use Cake\Mailer\Mailer;
use Cake\Http\Exception\ForbiddenException;


class ProposalsController extends RestController
{
    public static $associations = [ 
        'Users', 'ChosenExams', 'ChosenFreeChoiceExams', 'Curricula', 'ChosenExams.Exams',
        'ChosenExams.Exams.Tags', 'Attachments', 'Attachments.Users', 'ChosenExams.CompulsoryExams',
        'ChosenExams.CompulsoryGroups', 'ChosenExams.FreeChoiceExams',
        'ChosenExams.CompulsoryGroups.Groups', 'Curricula.Degrees',
        'Attachments.Proposals', 'Attachments.Proposals.ProposalAuths' ];


    public $allowedFilters = [ 
        'user_id' => Integer::class,
        'state' => ['type' => String::class, 
              'options' => ["draft", "submitted", "approved", "rejected"]],
        'user.surname' => [ 'type' => String::class, 
                'dbfield' => "Users.surname",
                'modifier' => "LIKE" ],
        'curriculum.degree.academic_year' => [ 'type' =>  Integer::class,
                'dbfield' => "Degrees.academic_year"],
        'curriculum.degree.name' => [ 'type' => String::class,
                'dbfield' => "Degrees.name",
                'modifier' => "LIKE" ],
        'curriculum.name' => ['type' => String::class,
                'dbfield' => "Curricula.name", "LIKE"],
        'exam.name' => ['type' => String::class,
                'dbfield' => "ChoosenExams.Exams.name"],
        'free_exam.name' => ['type' => String::class,
                'dbfield' => "ChosenFreeChoiceExams.name",
                'modifier' => "LIKE"], 
        'modified' => Integer::class
    ];

    function index() {
        $proposals = $this->Proposals->find()
            ->contain(ProposalsController::$associations);
        $proposals = $this->applyFilters($proposals);

        // Check permissions: users can see their proposals, and admins/supervisors are 
        // always allowed to perform any query they like.
        if (!$this->user->isAdminOrSupervisor() && $this->user['id'] != $this->request->getQuery('user_id')) {
            $this->JSONResponse(ResponseCode::Forbidden);
            return;
        }

        // clean the resulting data
        foreach($proposals as $proposal) {
            unset($proposal['attachments']);
            unset($proposal['chosen_free_choice_exams']);
            unset($proposal['chosen_exams']);
            unset($proposal['user']['password']);
            unset($proposal['user']['username']);
            unset($proposal['user']['number']);
            unset($proposal['user']['email']);
            unset($proposal['user']['admin']);
            unset($proposal['user']['supervisor']);
            unset($proposal['curriculum']['notes']);
            unset($proposal['curriculum']['notes']);
            unset($proposal['curriculum']['degree']['years']);
            unset($proposal['curriculum']['degree']['enable_sharing']);
            unset($proposal['curriculum']['degree']['approval_confirmation']);
            unset($proposal['curriculum']['degree']['rejection_confirmation']);
            unset($proposal['curriculum']['degree']['submission_confirmation']);
            unset($proposal['curriculum']['degree']['free_choice_message']);
            unset($proposal['curriculum']['degree']['approval_message']);
            unset($proposal['curriculum']['degree']['rejection_message']);
            unset($proposal['curriculum']['degree']['submission_message']);
            unset($proposal['curriculum']['degree']['enabled']);
            unset($proposal['curriculum']['degree']['default_group_id']);            
        }        

        $this->JSONResponse(ResponseCode::Ok, $proposals);
    }

    public function get($id) {
        try {
            $p = $this->Proposals->get($id, contain: array_merge(ProposalsController::$associations, [ 'ProposalAuths' ]));
        }
        catch (\Exception $e) {
            $this->JSONResponse(ResponseCode::NotFound, null, "Proposal not found");
            return;
        }

        if (! $this->user->canViewProposal($p, $this->getSecrets())) {
            $this->JSONResponse(ResponseCode::Forbidden, null, "Access not allowed to this proposal");
        }
        else {
            // This may depend on the secrets in the session, that the frontend does not know
            $p->set('can_add_attachment', $this->user->canAddAttachment($p, $this->getSecrets()));
            $this->JSONResponse(ResponseCode::Ok, $p);
        }       
    }

    public function post($id) {
        // $path is something like /api/v1/proposals/2050/share
        $path = parse_url($this->getRequest()->getRequestTarget(), PHP_URL_PATH);

        if (str_ends_with($path, "/share")) {
            return $this->share($id);
        } else {
            $this->JSONResponse(ResponseCode::Forbidden, null, "Bad request");
            return;
        }
    }

    public function patch($id) {
        $proposal = $this->Proposals->get($id, contain: self::$associations);

        if (!$this->user['admin'] && $this->user['id'] != $proposal['user_id']) {
            $this->JSONResponse(ResponseCode::Forbidden, null, 'The current user cannot edit this proposal.');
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
            $this->JSONResponse(ResponseCode::BadRequest, null, 'Invalid proposal state.');
            return;
        }

        // Authorize the entire patch against the saved state before applying any fields.
        if ($hasState && !$this->user['admin'] && (
            $proposal['state'] !== 'draft' || !in_array($payload->state, ['draft', 'submitted'], true)
        )) {
            $this->JSONResponse(ResponseCode::Forbidden, null, 'The current user cannot make this state transition.');
            return;
        }
        if ($hasData && $proposal['state'] !== 'draft') {
            $this->JSONResponse(ResponseCode::Forbidden, null, 'Cannot modify the data of a non-draft proposal.');
            return;
        }

        if ($hasData) {
            $proposal['data'] = $payload->data;
        }
        if ($hasState) {
            $proposal['state'] = $payload->state;
            if ($proposal['state'] === 'approved') {
                $proposal['approved_date'] = \Cake\I18n\DateTime::now();
            } elseif ($proposal['state'] === 'rejected') {
                $proposal['approved_date'] = null;
            }
        }

        if (!$this->Proposals->save($proposal)) {
            $this->JSONResponse(ResponseCode::Error, null, 'Error while saving the proposal.');
            return;
        }

        if ($hasData) {
            $this->logProposalAction($proposal, 'update', ['data' => $payload->data]);
        }
        if ($hasState) {
            $this->logProposalAction($proposal, $payload->state, []);
            if ($proposal['state'] === 'approved') {
                $this->notifyApproval($proposal);
            } elseif ($proposal['state'] === 'rejected') {
                $this->notifyRejection($proposal);
            }
        }

        $this->JSONResponse(ResponseCode::Ok, $proposal);
    }

    function delete($id) {
        // We only get the proposal without all the associated tables, 
        // as we do not need that much data to decide wheather the proposal
        // can be deleted or not.
        $p = $this->Proposals->get($id, contain: [ 'Users' ]);

        if (! $this->user->canDeleteProposal($p)) {
            $this->JSONResponse(ResponseCode::Forbidden, [], 'The deletion of this proposal is forbidden to the current user.');
            return;
        }

        try {
            $this->Proposals->deleteOrFail($p);
        } catch (\Exception $e) {
            $this->JSONResponse(ResponseCode::Error, [], 'A database error was encountered while saving the proposal');
            return;
        }

        // The proposal is gone: keep what is needed to tell which one it was.
        $this->logProposalAction($p, 'delete', $p->extract([
            'user_id', 'curriculum_id', 'state', 'submitted_date', 'approved_date',
        ]));

        $this->JSONResponse(ResponseCode::Ok, [], 'The proposal has been successfully deleted.');
    }

    function share($id) {
        try {
            $proposal = $this->Proposals->get($id, contain: array_merge(ProposalsController::$associations, [ 'ProposalAuths' ]));
        } catch (\Exception $e) {
            $this->JSONResponse(ResponseCode::NotFound, null, "Proposal not found");
            return;
        }
        if (!$this->user['admin'] && $this->user['id'] != $proposal['user_id']) {
            $this->JSONResponse(ResponseCode::Forbidden, null, "User cannot share this proposal");
            return;
        }

        if ($proposal['state'] != 'submitted') {
            $this->JSONResponse(ResponseCode::Forbidden, null, 'Si può chiedere un parere solo su piani inviati.');
            return;
        }

        if (! $proposal['curriculum']['degree']->isSharingEnabled($this->user)) {
            $this->JSONResponse(ResponseCode::Forbidden, null, 'Richiesta parere disabilitata per questo corso di Laurea');
            return;
        }

        $data = json_decode($this->request->getBody());
        
        $proposal_auth = new ProposalAuth();
        $proposal_auth['proposal_id'] = $proposal['id'];
        $proposal_auth['email'] = $data->email;
        $proposal_auth['secret'] = base64_encode(Security::randomBytes(8));

        // Validate the email
        if (! Validation::email($proposal_auth['email']))
        {
            $this->JSONResponse(ResponseCode::BadRequest, 
                null, 'Email non valida');
            return;
        }

        if ($this->Proposals->ProposalAuths->save($proposal_auth)) {
            $this->logProposalAction($proposal, 'share', ['email' => $proposal_auth['email']]);
            $email = $this->createProposalEmail($proposal)
            ->setTo($proposal_auth['email'])
            ->setSubject('[CAPS] richiesta di parere su piano di studi');
            $email->setViewVars(['proposal_auth' => $proposal_auth]);
            $email->viewBuilder()->setTemplate('share');
            
            try {
                $email->send();
            } catch (\Exception $e) {
                $this->log("Could not send the email: " . $e->getMessage());
            }
            $this->JSONResponse(ResponseCode::Ok, null, "inviato email a <{$proposal_auth['email']}> con richiesta di parere");
            return;
        } else {
            $this->JSONResponse(ResponseCode::Error, null, "Errore interno (database)");
            return;
        }
    }

    private function createProposalEmail($proposal)
    {
        $email = new Mailer('default');

        // Find the address that need to be notified in Cc, if any
        $cc_addresses = array_map(
            function ($address) {
                return trim($address);
            },
            explode(',', $this->getSetting('notified-emails'))
        );
        $cc_addresses = array_filter($cc_addresses, function ($address) {
            return trim($address) != "";
        });
        if (count($cc_addresses) > 0) {
            $email->addCc($cc_addresses);
        }

        $email->setViewVars([ 'settings' => $this->getSettings(), 'proposal' => $proposal ])
            ->setEmailFormat('html');

        return $email;
    }

    private function notifyApproval($proposal)
    {
        if ($proposal['user']['email'] == "" || $proposal['user']['email'] == null) {
            return;
        }

        if (! $proposal['curriculum']['degree']['approval_confirmation']) {
            return;
        }

        $email = $this->createProposalEmail($proposal)
            ->setTo($proposal['user']['email'])
            ->setSubject('Piano di studi approvato');
        $email->viewBuilder()->setTemplate('approval');

        try {
            $email->send();
        } catch (\Exception $e) {
            $this->log("Could not send the approval email: " . $e->getMessage());
        }
    }

    private function notifyRejection($proposal)
    {
        if ($proposal['user']['email'] == "" || $proposal['user']['email'] == null) {
            return;
        }

        if (! $proposal['curriculum']['degree']['rejection_confirmation']) {
            return;
        }

        $email = $this->createProposalEmail($proposal)
            ->setTo($proposal['user']['email'])
            ->setSubject('Piano di studi rifiutato');
        $email->viewBuilder()->setTemplate('rejection');

        try {
            $email->send();
        } catch (\Exception $e) {
            $this->log("Could not send the rejection email: " . $e->getMessage());
        }
    }

}

?>
