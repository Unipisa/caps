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


    /** Fields that can be changed only while the proposal is a draft. */
    private const CONTENT_FIELDS = ['curriculum_id', 'note', 'chosen_exams', 'chosen_free_choice_exams'];

    private const EXAM_TABLES = [
        'chosen_exams' => 'ChosenExams',
        'chosen_free_choice_exams' => 'ChosenFreeChoiceExams',
    ];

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

    public function post($id = null) {
        // $path is something like /api/v1/proposals/2050/share
        $path = parse_url($this->getRequest()->getRequestTarget(), PHP_URL_PATH);

        if ($id === null) {
            return $this->create();
        } else if (str_ends_with($path, "/share")) {
            return $this->share($id);
        } else {
            $this->JSONResponse(ResponseCode::Forbidden, null, "Bad request");
            return;
        }
    }

    /**
     * Create a proposal of the current user, as a draft or already submitted.
     */
    private function create()
    {
        $payload = $this->jsonPayload();
        if ($payload === null) {
            return;
        }

        $state = $payload['state'] ?? 'draft';
        if (!in_array($state, ['draft', 'submitted'], true)) {
            $this->JSONResponse(ResponseCode::BadRequest, null, 'Invalid proposal state.');
            return;
        }
        if (!array_key_exists('curriculum_id', $payload)) {
            $this->JSONResponse(ResponseCode::BadRequest, null, 'Curriculum non valido.');
            return;
        }

        $proposal = $this->Proposals->newEmptyEntity();
        $proposal['user_id'] = $this->user['id'];
        $proposal['state'] = 'draft';

        $this->update($proposal, $payload + ['note' => ''], $state);
    }

    public function patch($id) {
        $proposal = $this->Proposals->get($id, contain: self::$associations);

        if (!$this->user['admin'] && $this->user['id'] != $proposal['user_id']) {
            $this->JSONResponse(ResponseCode::Forbidden, null, 'The current user cannot edit this proposal.');
            return;
        }

        $payload = $this->jsonPayload();
        if ($payload === null) {
            return;
        }

        $hasState = array_key_exists('state', $payload);
        if ($hasState && !in_array($payload['state'], ['draft', 'submitted', 'approved', 'rejected'], true)) {
            $this->JSONResponse(ResponseCode::BadRequest, null, 'Invalid proposal state.');
            return;
        }

        // Authorize the entire patch against the saved state before applying any fields.
        if ($hasState && !$this->user['admin'] && (
            $proposal['state'] !== 'draft' || !in_array($payload['state'], ['draft', 'submitted'], true)
        )) {
            $this->JSONResponse(ResponseCode::Forbidden, null, 'The current user cannot make this state transition.');
            return;
        }
        if ($proposal['state'] !== 'draft' && array_intersect_key($payload, array_flip(self::CONTENT_FIELDS))) {
            $this->JSONResponse(ResponseCode::Forbidden, null, 'Cannot modify the data of a non-draft proposal.');
            return;
        }

        $this->update($proposal, $payload, $hasState ? $payload['state'] : null);
    }

    /**
     * Decode the JSON object sent by the client, or send an error response and return null.
     */
    private function jsonPayload(): ?array
    {
        $body = (string)$this->request->getBody();
        if (!json_decode($body) instanceof \stdClass) {
            $this->JSONResponse(ResponseCode::BadRequest, null, 'Expected a JSON object.');
            return null;
        }

        return json_decode($body, true);
    }

    /**
     * Apply the content and the state (if not null) to a proposal that the user is allowed to
     * change, save it and send the response. Nothing is changed if something is not valid.
     */
    private function update(Proposal $proposal, array $payload, ?string $state): void
    {
        $content = array_intersect_key($payload, array_flip(self::CONTENT_FIELDS));
        $error = $this->applyContent($proposal, $content);
        if ($error !== null) {
            $this->JSONResponse(ResponseCode::BadRequest, null, $error);
            return;
        }

        $submitting = $state === 'submitted' && $proposal['state'] === 'draft';
        if ($submitting && $this->Proposals->exists(['user_id' => $proposal['user_id'], 'state' => 'submitted'])) {
            $this->JSONResponse(ResponseCode::Forbidden, null,
                'Non è possibile sottomettere più di un piano alla volta: ce n\'è già uno in attesa di valutazione.');
            return;
        }

        if ($state !== null) {
            $proposal['state'] = $state;
            if ($submitting) {
                $proposal['submitted_date'] = \Cake\I18n\DateTime::now();
            } elseif ($state === 'approved') {
                $proposal['approved_date'] = \Cake\I18n\DateTime::now();
            } elseif ($state === 'rejected') {
                $proposal['approved_date'] = null;
            }
        }

        // The previous exams are replaced: they must not be lost if the new ones cannot be saved.
        $saved = $this->Proposals->getConnection()->transactional(function () use ($proposal, $content) {
            if (!$proposal->isNew()) {
                foreach (array_intersect_key(self::EXAM_TABLES, $content) as $table) {
                    $this->Proposals->{$table}->deleteAll(['proposal_id' => $proposal['id']]);
                }
            }

            return (bool)$this->Proposals->save($proposal);
        });
        if (!$saved) {
            $this->log('Cannot save the proposal: ' . json_encode($proposal->getErrors()));
            $this->JSONResponse(ResponseCode::Error, null, 'Errore nel salvataggio del piano.');
            return;
        }

        if ($content && !$submitting) {
            $this->logProposalAction($proposal, 'save', []);
        }
        if ($submitting) {
            $this->logProposalAction($proposal, 'close', []);
        } elseif ($state !== null && !($content && $state === 'draft')) {
            $this->logProposalAction($proposal, $state, []);
        }

        // Load the exams and the curriculum that have just been saved
        $proposal = $this->Proposals->get($proposal['id'], contain: self::$associations);
        if ($submitting) {
            $this->notify($proposal, 'submission', 'Piano di studi sottomesso');
        } elseif ($state === 'approved') {
            $this->notify($proposal, 'approval', 'Piano di studi approvato');
        } elseif ($state === 'rejected') {
            $this->notify($proposal, 'rejection', 'Piano di studi rifiutato');
        }

        $this->JSONResponse(ResponseCode::Ok, $proposal);
    }

    /**
     * Set the fields of the proposal chosen by the student.
     *
     * The exams are always created as new records, using only the known fields: in this way
     * it is not possible to take the records that belong to other proposals.
     *
     * @return string|null An error message, or null if the content is valid.
     */
    private function applyContent(Proposal $proposal, array $content): ?string
    {
        if (array_key_exists('curriculum_id', $content)) {
            if (!is_int($content['curriculum_id']) ||
                !$this->Proposals->Curricula->exists(['id' => $content['curriculum_id']])) {
                return 'Curriculum non valido.';
            }
            $proposal['curriculum_id'] = $content['curriculum_id'];
        }

        if (array_key_exists('note', $content)) {
            if (!is_string($content['note'])) {
                return 'Nota non valida.';
            }
            $proposal['note'] = $content['note'];
        }

        foreach (array_intersect_key(self::EXAM_TABLES, $content) as $field => $table) {
            if (!is_array($content[$field]) || !array_is_list($content[$field])) {
                return 'Elenco degli esami non valido.';
            }
            $rows = [];
            foreach ($content[$field] as $row) {
                $row = is_array($row) ? $this->examRow($field, $row) : null;
                if ($row === null) {
                    return $field === 'chosen_exams'
                        ? 'Il piano contiene un esame non valido: il curriculum potrebbe essere stato modificato, prova a ricaricare la pagina.'
                        : 'Gli esami a scelta libera devono avere un nome e un numero di crediti.';
                }
                $rows[] = $row;
            }
            $proposal[$field] = $this->Proposals->{$table}->newEntities($rows);
        }

        return null;
    }

    /**
     * Keep only the known fields of an exam; return null if it is not valid.
     */
    private function examRow(string $field, array $row): ?array
    {
        foreach (['credits', 'chosen_year'] as $number) {
            if (!is_int($row[$number] ?? null) || $row[$number] < 0) {
                return null;
            }
        }
        $result = ['credits' => $row['credits'], 'chosen_year' => $row['chosen_year']];

        if ($field === 'chosen_free_choice_exams') {
            $name = $row['name'] ?? null;
            if (!is_string($name) || trim($name) === '' || mb_strlen($name) > 255) {
                return null;
            }

            return $result + ['name' => $name];
        }

        if (!is_int($row['exam_id'] ?? null) || !$this->Proposals->ChosenExams->Exams->exists(['id' => $row['exam_id']])) {
            return null;
        }
        $result['exam_id'] = $row['exam_id'];
        foreach ([
            'compulsory_exam_id' => 'CompulsoryExams',
            'compulsory_group_id' => 'CompulsoryGroups',
            'free_choice_exam_id' => 'FreeChoiceExams',
        ] as $reference => $table) {
            // They may have been removed from the curriculum while the page was open
            $value = $row[$reference] ?? null;
            if ($value !== null && (!is_int($value) || !$this->Proposals->ChosenExams->{$table}->exists(['id' => $value]))) {
                return null;
            }
            $result[$reference] = $value;
        }

        return $result;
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

    /**
     * Notify the owner of the proposal, if the degree is configured to do so.
     *
     * @param string $event One of 'submission', 'approval' and 'rejection': the name of the email template.
     */
    private function notify($proposal, string $event, string $subject): void
    {
        if ($proposal['user']['email'] == "" || !$proposal['curriculum']['degree'][$event . '_confirmation']) {
            return;
        }

        $email = $this->createProposalEmail($proposal)
            ->setTo($proposal['user']['email'])
            ->setSubject($subject);
        $email->viewBuilder()->setTemplate($event);

        try {
            $email->send();
        } catch (\Exception $e) {
            $this->log("Could not send the $event email: " . $e->getMessage());
        }
    }

}

?>
