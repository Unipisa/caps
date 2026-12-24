<?php
namespace App\Controller;

use Cake\Http\Exception\ForbiddenException;

class DegreeSessionsController extends AppController
{
    public function index()
    {
        $this->requireAdmin();
        $sessions = $this->DegreeSessions->find()
            ->orderBy(['DegreeSessions.start_date' => 'DESC'])
            ->all();
        $this->set(compact('sessions'));
    }

    public function edit($id = null)
    {
        $this->requireAdmin();
        $session = $id ? $this->DegreeSessions->get($id) : $this->DegreeSessions->newEmptyEntity();

        if ($this->request->is(['post', 'put', 'patch'])) {
            $session = $this->DegreeSessions->patchEntity($session, $this->request->getData());
            if ($this->DegreeSessions->save($session)) {
                $this->Flash->success('Sessione di laurea salvata.');
                return $this->redirect(['action' => 'index']);
            }
            $this->Flash->error('Impossibile salvare la sessione di laurea.');
        }

        $this->set(compact('session'));
    }

    public function duplicate($id)
    {
        $this->requireAdmin();
        $this->request->allowMethod(['get']);
        $source = $this->DegreeSessions->get($id);
        $session = $this->DegreeSessions->newEntity($source->extract([
            'type', 'name', 'start_date', 'instructions', 'ask_bachelor_university', 'ask_second_examiners',
        ]));
        $this->set(compact('session'));
        $this->render('edit');
    }

    public function delete($id)
    {
        $this->requireAdmin();
        $this->request->allowMethod(['post', 'delete']);
        $session = $this->DegreeSessions->get($id);
        if ($this->DegreeSessions->delete($session)) {
            $this->Flash->success('Sessione di laurea eliminata.');
        } else {
            $this->Flash->error('La sessione non può essere eliminata perché contiene domande.');
        }
        return $this->redirect(['action' => 'index']);
    }

    private function requireAdmin(): void
    {
        if (!$this->user || !$this->user['admin']) {
            throw new ForbiddenException();
        }
    }
}
