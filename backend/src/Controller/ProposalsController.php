<?php
/**
 * CAPS - Compilazione Assistita Piani di Studio
 * Copyright (C) 2014 - 2021 E. Paolini, J. Notarstefano, L. Robol
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU Affero General Public License for more details.
 *
 * You should have received a copy of the GNU Affero General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 *
 * This program is based on the CakePHP framework, which is released under
 * the MIT license, and whose copyright is held by the Cake Software
 * Foundation. See https://cakephp.org/ for further details.
 */

namespace App\Controller;

use App\Caps\Utils;
use App\Form\ProposalsFilterForm;
use App\Model\Entity\Proposal;
use Cake\Core\Configure;
use Cake\Database\Expression\QueryExpression;
use Cake\Http\Exception\NotFoundException;
use Cake\Http\Exception\ForbiddenException;
use Dompdf\Dompdf;
use DateTime;

class ProposalsController extends AppController
{
    protected array $exportFields = [
        'id',
        'modified',
        'state',
        'submitted_date',
        'approved_date',
        'note',
        'user.id',
        'user.number',
        'user.name',
        'user.givenname',
        'user.surname',
        'user.email',
        'curriculum.id',
        'curriculum.name',
        'curriculum.credits_per_year',
        'curriculum.credits',
        'curriculum.degree.id',
        'curriculum.degree.name',
        'curriculum.degree.academic_year',
    ];

    public array $paginate = [
        'sortableFields' => [ 'Users.surname', 'Degrees.name', 'academic_year', 'Curricula.name', 'modified' ],
        'limit' => 10,
        'order' => [
            'modified' => 'desc'
        ]
    ];

    public function initialize(): void
    {
        parent::initialize();
    }

    public function beforeFilter(\Cake\Event\EventInterface $event)
    {
        parent::beforeFilter($event);
    }

    private function get_proposal($id, bool $withAttachmentData = false)
    {
        return $this->Proposals->findById($id)
            ->contain([ 'Users', 'ChosenExams', 'ChosenFreeChoiceExams', 'Curricula', 'ChosenExams.Exams',
                'ChosenExams.Exams.Tags',
                'Attachments' => ['finder' => $withAttachmentData ? 'withData' : 'all'],
                'Attachments.Users', 'ChosenExams.CompulsoryExams',
                'ChosenExams.CompulsoryGroups', 'ChosenExams.FreeChoiceExams',
                'ChosenExams.CompulsoryGroups.Groups',
                'Curricula.Degrees', 'ProposalAuths', 'Attachments.Proposals', 'Attachments.Proposals.ProposalAuths' ])
        ->firstOrFail();
    }

    public function index()
    {
        $this->request->allowMethod(['get', 'head']);

        $proposals = $this->Proposals->find()
            ->contain([ 'Users', 'Curricula', 'Curricula.Degrees' ]);

        if ($this->user->isAdminOrSupervisor()) {
            // admin e supervisor possono vedere tutti i proposal
        } else {
            // posso vedere solo i miei proposal
            $proposals = $proposals->where(['Users.id' => $this->user['id']]);
        }

        $filterForm = new ProposalsFilterForm($proposals);
        $proposals = $filterForm->validate_and_execute($this->request->getQuery());
        $proposals = $this->applyExportSelection($proposals, 'Proposals.id');

        $this->set('data', $proposals);
        $this->viewBuilder()->setOption('serialize', 'data');
        $this->set('filterForm', $filterForm);
        $this->set('proposals', $this->paginate($proposals->cleanCopy()));
        $this->set('selected', 'index');
    }

    public function view($id)
    {
        $proposal = $this->get_proposal($id);

        // authorization
        $secrets = $this->getSecrets();
        if (! $this->user->canViewProposal($proposal, $secrets)) {
            throw new ForbiddenException(__('Invalid secret, or no permissions'));
        }

        // Remove secrets that the user does not own, otherwise they may
        // be exposed, and in general they belong to different users.
        $proposal = $proposal->removeSecrets($secrets);

        $this->set('proposal', $proposal);
        $this->set('settings', $this->getSettings());
        $this->viewBuilder()->setOption('serialize', 'proposal');
    }

    public function pdf($id)
    {
        $show_comments = $this->request->getQuery('show_comments', false);
        // Rendering attachments in the PDF verifies signatures synchronously.
        $proposal = $this->get_proposal($id, (bool)$show_comments);
        $settings = $this->getSettings();
        $Caps = Configure::read('Caps');
        $app_path = APP;

        // authorization
        $secrets = $this->getSecrets();
        if (!$proposal->checkSecrets($secrets) && $proposal['user']['id'] != $this->user['id'] && !$this->user->isAdminOrSupervisor()) {
            throw new ForbiddenException(__(''));
        }

        $builder = $this->viewBuilder();
        $builder->disableAutoLayout();
        $builder->setTemplate('Proposals/pdf');
        $pdf = true;
        $user = $this->user;
        $builder->setVars(compact('proposal', 'settings', 'Caps', 'app_path', 'secrets', 'user', 'pdf', 'show_comments'));
        $view = $builder->build($this->request, $this->response, $this->getEventManager());

        // Generate the PDF
        $dompdf = new Dompdf();
        $options = $dompdf->getOptions();
        $options->setIsHtml5ParserEnabled(true);
        $options->setIsRemoteEnabled(false);
        $options->setDpi(600);
        $dompdf->setOptions($options);
        $dompdf->loadHtml($view->render());
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();

        // Send out the PDF
        $settings = $this->getSettings();
        $filename_template = $settings['pdf-name'];
        if ($filename_template == '') {
            $filename = str_replace(' ', '-',
                'caps_'
                . substr($proposal['modified']->format(DateTime::ATOM), 0, 10) . '_'
                . $proposal['user']['number'] . '_'
                . $proposal['user']['surname'] . '_'
                . $proposal['curriculum']['name']
                . '.pdf');
        }
        else
        {
            $date = substr($proposal['modified']->format(DateTime::ATOM), 0, 10);
            $name = $proposal['user']['givenname'];
            $surname = $proposal['user']['surname'];
            $curriculum = $proposal['curriculum']['name'];
            $filename = $filename_template . '.pdf';
            $filename = str_replace('%d', $date, $filename);
            $filename = str_replace('%n', $name, $filename);
            $filename = str_replace('%s', $surname, $filename);
            $filename = str_replace('%c', $curriculum, $filename);
        }

        return $this->response
            ->withStringBody($dompdf->output())
            ->withType('application/pdf')
            ->withDownload($filename);

    }

    public function duplicate($id)
    {
        $this->request->allowMethod(['post']);

        if (! $id) {
            throw new NotFoundException();
        }

        // Fetch the proposal from the database
        $proposal = $this->Proposals->findById($id)
            ->contain([ 'Users', 'ChosenExams', 'ChosenFreeChoiceExams', 'Curricula' ])
            ->firstOrFail();

        // Check that the user matches, otherwise he/she may not be allowed to see, let alone make a duplicate
        // of the given proposal.
        if ($proposal['user']['id'] != $this->user['id'] && ! $this->user['admin']) {
            throw new ForbiddenException('Utente non autorizzato a duplicare questo piano');
        }

        // Omit primary keys instead of setting them to null: CakePHP checks
        // whether supplied primary keys already exist before inserting.
        $data = $proposal->toArray();
        unset($data['id'], $data['user'], $data['curriculum'], $data['modified']);
        $data['state'] = 'draft';
        $data['submitted_date'] = null;
        $data['approved_date'] = null;

        foreach (['chosen_exams', 'chosen_free_choice_exams'] as $association) {
            foreach ($data[$association] as $key => $selection) {
                unset($data[$association][$key]['id'], $data[$association][$key]['proposal_id']);
            }
        }

        // Marshal the selections as new entities belonging to the new proposal.
        $newp = $this->Proposals->newEntity($data, [
            'associated' => ['ChosenExams', 'ChosenFreeChoiceExams'],
        ]);

        // Save the proposal and redirect the user to the new plan
        if ($this->Proposals->save($newp)) {
            $this->logProposalAction($newp, "cloned", ["old_proposal_id" => $proposal['id']]);
            return $this->redirect([ 'action' => 'edit', $newp['id'] ]);
        } else {
            $this->Flash->error('Errore nel salvataggio del piano');
            $this->log('Errore nel salvataggio del piano con id = ' . $proposal['id'] . '\n');

            if ($proposal->hasErrors()) {
                $this->log(var_export($proposal->getErrors(), true));
            }
            else {
                $this->log("Il piano non contiene errori.");
            }

            return $this->redirect([ 'controller' => 'users', 'action' => 'index' ]);
        }
    }

    /**
     * Page to create or edit a proposal: the data is loaded and saved through the API.
     */
    public function edit($proposal_id = null)
    {
        $this->request->allowMethod(['get', 'head']);

        if ($proposal_id != null) {
            $proposal = $this->Proposals->get($proposal_id);

            // Check if the user is the right user
            if ($proposal['user_id'] != $this->user['id'] && !$this->user['admin']) {
                throw new ForbiddenException();
            }

            // Only drafts can be edited: approved and rejected proposals must be duplicated,
            // or brought back to draft by an administrator.
            if ($proposal['state'] !== 'draft') {
                return $this->redirect(['action' => 'view', $proposal['id']]);
            }
        } else {
            $proposal = new Proposal();
        }

        $this->set('proposal', $proposal);
    }
}
