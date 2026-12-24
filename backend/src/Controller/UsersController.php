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

use Cake\Http\Exception\ForbiddenException;
use App\Form\UsersFilterForm;
use Cake\Log\Log;
use Cake\ORM\TableRegistry;
use Cake\Routing\Router;
use League\OAuth2\Client\Provider\GenericProvider;
use League\OAuth2\Client\Provider\Exception\IdentityProviderException;

class UsersController extends AppController {

    public array $paginate = [
        'limit' => 10,
        'order' => [
            'Users.surname' => 'asc'
        ]
    ];

    public function beforeFilter(\Cake\Event\EventInterface $event) {
        parent::beforeFilter($event);
        $this->Authentication->allowUnauthenticated([ 'login', 'oauth2Login', 'oauth2Callback' ]);
    }

    // The view template only contains the basic code to load the React app, and does not 
    // need any server-side code here. 
    public function view($id = null) {}

    public function index() {
        if (!$this->user->isAdmin()) {
            // only admin (not supervisors) can view the list of users
            throw new ForbiddenException();
        }
        $users = $this->Users->find('all');

        $filterForm = new UsersFilterForm($users);
        $users = $filterForm->validate_and_execute($this->request->getQuery());
        if ($this->request->is("post")) {
            if (!$this->user->isAdmin()) {
                throw new ForbiddenException();
            }
            $action = null;
            foreach(['set_admin', 'clear_admin', 'set_supervisor', 'clear_supervisor'] as $i) {
                if ($this->request->getData($i)) {
                    if ($action) {
                        $this->Flash->error(__('richiesta non valida'));
                        return $this->redirect(['action' => 'index']);
                    }
                    $action = $i;
                }
            }

            if ($action) {
                // assumo sia già stato controllato se l'utente è admin...

                $selected = $this->request->getData('selection');
                if (!$selected) {
                    $this->Flash->error(__('nessun utente selezionato'));
                    return $this->redirect(['action' => 'index']);
                }

                foreach($selected as $user_id) {
                    $user = $this->Users->findById($user_id)
                        ->firstOrFail();
                    if ($action === 'clear_admin') {
                        if ($user['id'] === $this->user['id']) {
                            $this->Flash->error(__('Non puoi rimuovere te stesso dagli amministratori'));
                            continue;
                        }
                        if (!$user['admin']) {
                            $this->Flash->error(__('L\'utente {username} non è amministratore',['username' => $user['username']]));
                            continue;
                        }
                        $user['admin'] = false;
                        if (!$this->Users->save($user)) {
                            $this->Flash->error(__('Impossibile salvare il dato'));
                            continue;
                        }
                        $this->Flash->success(__('Rimosso utente {username} dagli amministratori', ['username' => $user['username']]));
                    } else if ($action === 'set_admin') {
                        if ($user['admin']) {
                            $this->Flash->error(__('L\'utente {username} è già amministratore', ['username' => $user['username']]));
                            continue;
                        }
                        $user['admin'] = true;
                        if (!$this->Users->save($user)) {
                            $this->Flash->error(__('Impossibile salvare il dato'));
                            continue;
                        }
                        $this->Flash->success(__('Aggiunto utente {username} agli amministratori', ['username' => $user['username']]));
                    } else if ($action === 'clear_supervisor') {
                        if (!$user['supervisor']) {
                            $this->Flash->error(__('L\'utente {username} non è supervisore',['username' => $user['username']]));
                            continue;
                        }
                        $user['supervisor'] = false;
                        if (!$this->Users->save($user)) {
                            $this->Flash->error(__('Impossibile salvare il dato'));
                            continue;
                        }
                        $this->Flash->success(__('Rimosso utente {username} dai supervisori', ['username' => $user['username']]));
                    } else if ($action === 'set_supervisor') {
                        if ($user['supervisor']) {
                            $this->Flash->error(__('L\'utente {username} è già supervisore', ['username' => $user['username']]));
                            continue;
                        }
                        $user['supervisor'] = true;
                        if (!$this->Users->save($user)) {
                            $this->Flash->error(__('Impossibile salvare il dato'));
                            continue;
                        }
                        $this->Flash->success(__('Aggiunto utente {username} ai supervisori', ['username' => $user['username']]));
                    }
                }
                return $this->redirect(['action' => 'index']);
            }
        }


        $this->set('filterForm', $filterForm);
        $this->set('users', $users);
        $this->viewBuilder()->setOption('serialize', [ 'users' ]);
        $this->set('paginated_users', $this->paginate($users->cleanCopy()));
    }

    private function login_user($authuser) {
        if ($authuser instanceof \App\Model\Entity\User) {
            $this->Authentication->setIdentity($authuser);
            Log::write('debug', 'Logged in local user ' . $authuser['username']);
            return;
        }

        // Try to find the user in the database
        $user = $this->Users->find()
            ->where([ 'username' => $authuser['username'] ])
            ->first();

        $isNewUser = ! $user;
        if ($isNewUser) {
            // ... otherwise create a new user
            $user = $this->Users->newEmptyEntity();
        }

        $patchData = [
            // 'name' => ucwords(strtolower($authuser['name'])),
            'username' => $authuser['username'],
            'number' => $authuser['number'],
            // 'surname' => $authuser['surname'],
            // 'givenname' => $authuser['givenname'],
            'email' => $authuser['email'],
            // Preserve locally granted privileges for existing users. New users
            // are non-admin unless the authentication provider explicitly says otherwise.
            'admin' => $isNewUser ? (bool)($authuser['admin'] ?? false) : (bool)$user['admin'],
        ];

        // If we get new data for givenname, surname, name, overwrite what we have in the database.
        if (isset($authuser['surname']) || isset($authuser['givenname']) || $user->isNew()) {
            $patchData['name'] = ucwords(strtolower($authuser['givenname'] . ' ' . $authuser['surname']));
        }
        if (isset($authuser['surname']) || $user->isNew()) {
            $patchData['surname'] = $authuser['surname'];
        }
        if (isset($authuser['givenname']) || $user->isNew()) {
            $patchData['givenname'] = $authuser['givenname'];
        }
        if (isset($authuser['number']) || $user->isNew()) {
            $patchData['number'] = $authuser['number'];
        }

        // We save the user data no matter what, just in case it has changed
        // since the last update.
        $user = $this->Users->patchEntity($user, $patchData);

        if ($this->Users->save($user)) {
            $this->Authentication->setIdentity($user);
            if ($user->isNew()) {
                Log::write('debug', 'Added user ' . $authuser['username'] . ' to the database');
            }
            else {
                Log::write('debug', 'Logged in user ' . $authuser['username']);
            }
        }
        else {
            Log::write('error',
                'Error adding or updating user ' . $authuser['username'] . ' in the database');
        }
    }

    public function login() {
        $this->viewBuilder()->disableAutoLayout();

        if ($this->request->is('post')) {
            $authuser = $this->Authentication->getIdentity();
            $this->debugLocalAuthenticationAttempt($authuser);

            if (! $authuser) {
                $this->Flash->error('Username o password non corretti');
                Log::write('debug',
                    'User ' . $this->request->getData('username') . ' failed to authenticate'
                );
            }
            else {
                $this->login_user($authuser); 
                
                // We redirect the user to the redirectUrl, if any. Otherwise, the user will be redirected again to
                // this page with a valid session, which will send him/her to the index or admin/index depending on
                // their status.
                return $this->redirect($this->localRedirect($this->Authentication->getLoginRedirect()));
            }
        }
        else {
            if ($this->Authentication->getIdentity()) {
                if ($this->user->isAdmin()) {
                    return $this->redirect([ 'controller' => 'dashboard' ]);
                } else if ($this->user->isAdminOrSupervisor()) {
                    return $this->redirect([ 'controller' => 'proposals' ]);
                } else {
                    return $this->redirect([ 'controller' => 'users', 'action' => 'view' ]);
                }
            }
            
            if ($this->request->getQuery('oauth2') == '1') {
                return $this->oauth2Login();
            }
        }

        $this->set('oauth2_enabled', $this->isOAuth2Enabled());
        $this->set('redirect', $this->request->getQuery(('redirect')));
    }

    /**
     * Only allow redirects to paths of this site. Browsers read `//host` and `/\host` as
     * another site, and ignore control characters inside URLs.
     */
    private function localRedirect(mixed $url): string
    {
        if (!is_string($url) || !preg_match('#\A/(?![/\\\\])[^\x00-\x1f\x7f]*\z#', $url)) {
            return '/';
        }

        return $url;
    }

    private function debugLocalAuthenticationAttempt($authuser): void
    {
        $username = (string)$this->request->getData('username', '');
        $password = (string)$this->request->getData('password', '');
        $result = $this->Authentication->getResult();
        $user = $username === ''
            ? null
            : $this->Users->find()
                ->where(['username' => $username])
                ->first();

        $debug = [
            'username' => $username,
            'has_password_in_request' => $password !== '',
            'authentication_result_status' => $result ? $result->getStatus() : null,
            'authentication_result_valid' => $result ? $result->isValid() : null,
            'authentication_result_errors' => $result ? $result->getErrors() : null,
            'identity_class' => is_object($authuser) ? get_class($authuser) : null,
            'identity_username' => $authuser ? ($authuser['username'] ?? null) : null,
            'local_user_found' => $user !== null,
            'local_user_id' => $user ? $user['id'] : null,
            'local_user_admin' => $user ? (bool)$user['admin'] : null,
            'local_password_hash_prefix' => ($user && $user['password'])
                ? substr($user['password'], 0, 7)
                : null,
            'local_password_hash_length' => ($user && $user['password'])
                ? strlen($user['password'])
                : null,
            'local_password_check' => ($user && $password !== '')
                ? $user->checkPassword($password)
                : null,
        ];

        Log::debug('Local authentication debug: ' . json_encode($debug));
    }

    private function isOAuth2Enabled() {
        return !!getenv('OAUTH2_APPID');
    }

    public function logout() {
        $this->Authentication->logout();
        return $this->redirect(
            [ 'controller' => 'users', 'action' => 'login' ]
        );
    }

    public function changePassword($id = null) {
        if ($id == null) $id = $this->user['id']; 
        if ($id != $this->user['id'] && !$this->user['admin']) {
            throw new ForbiddenException('Cannot change password of another user profile');
        }

        $user_entry = $this->Users->get($id);
        $this->set('user_entry', $user_entry);
        $data = $this->request->getData();

        if (isset($data['new_password'])) {
            if (isset($data['check_password']) && $data['check_password'] == $data['new_password']) {
                $user_entry->password = $data['new_password'];
                $this->Users->save($user_entry);
                $this->Flash->success(__('password modificata'));
                $this->redirect(['action' => 'view']);
            } else {
                $this->Flash->error(__('la password ripetuta non corrisponde'));
            }
        }
    }
        
    private function getOAuth2Client() {
        $appid = getenv('OAUTH2_APPID') ?? '';
        $client_secret = getenv('OAUTH2_CLIENT_SECRET') ?? '';

        if ($appid == "" || $client_secret == "") {
            return null;
        }

        return new GenericProvider([
            'clientId'                => $appid,
            'clientSecret'            => $client_secret,
            'redirectUri'             => Router::url([ 'controller' => 'users', 'action' => 'oauth2Callback' ], true),
            'urlAuthorize'            => getenv('OAUTH2_URL_AUTHORIZE'),
            'urlAccessToken'          => getenv('OAUTH2_URL_TOKEN'),
            'urlResourceOwnerDetails' => getenv('OAUTH2_URL_USERINFO'),
            'scopes'                  => 'openid profile email'
        ]);
    }

    public function oauth2Login() {
        $client = $this->getOAuth2Client();

        if (!$client) {
            $this->Flash->error('OAuth2 authentication is disabled');
            return $this->redirect([ 'action' => 'login' ]);
        }
    
        $authUrl = $client->getAuthorizationUrl();
        $this->getRequest()
            ->getSession()
            ->write('oauth-state', $client->getState());

        // Write the requested redrirect URL in the session, we will use it
        // later in the callback to redirect the user to the right page.
        $this->getRequest()->getSession()
            ->write('redirect', $this->localRedirect($this->request->getQuery('redirect')));

        return $this->redirect($authUrl);
    }

    public function oauth2Callback() {
        $session = $this->getRequest()->getSession();
        $expectedState = $session->read('oauth-state');
        $providedState = $this->request->getQuery('state');

        if (! $session->check('oauth-state')) {
            return $this->redirect([ 'controller' => 'users', 'action' => 'login' ]);
        }

        if ($providedState == null || $providedState != $expectedState) {
            $this->Flash->error('Mismatch in states during OAuth2');
            return $this->redirect([ 'controller' => 'users', 'action' => 'login' ]);
        }

        $authCode = $this->request->getQuery('code');
        $client = $this->getOAuth2Client();

        try {
            $accessToken = $client->getAccessToken('authorization_code', [
              'code' => $authCode
            ]);

            $resourceOwner = $client->getResourceOwner($accessToken);

            $data = $resourceOwner->toArray();
            $uid = explode('@', $data['sub'])[0];
            $fiscalNumber = $data['fiscalNumber'];

            // Query the UniPI API to obtain the user number ("matricola") 
            // of the current degree. 
            try {
                $request = $client->getAuthenticatedRequest(
                    'GET',
                    'https://api.unipi.it:443/authPds/api/Carriera/studente/cod_fiscale/' . $fiscalNumber, 
                    $accessToken,
                    [ 'headers' => [ 'accept' => 'application/json' ] ]
                );

                $api_data = $client->getParsedResponse($request);
                $course_name = getenv('CAPS_CORSO_STUDIO');
                $number = 0;
                if ($course_name) {
                    foreach ($api_data['Corsi'] as $c) {
                        if ($c["Corso_studio"] == $course_name) {
                            $number = $c['Matricola'];
                        }
                    }
                }
                if ($number == 0) {
                    $number = $api_data['Corsi'][0]['Matricola'];
                }                
            } catch (\Exception | \Error $e) {                
                $number = $uid;
            }

            // Make sure that if we have no information on the user id
            // in the system, we fall back to using the user id.
            $number = $number == "" ? null : $number;


            $given_name = $data['given_name'] ?? '';

            $authuser = [ 
                'username' => $uid,
                'givenname' => $data['given_name'],
                'surname' => $data['family_name'],
                'name' => $data['given_name'] . ' ' . $data['family_name'],
                'number' => $number,
                'admin' => false,
                'email' => $data['email']
            ];

            $this->login_user($authuser);

            $redirect = $this->getRequest()->getSession()->consume('redirect');

            return $this->redirect($this->localRedirect($redirect));
        }
        catch (IdentityProviderException $e) {
            $this->Flash->error('Error requesting the Access Token: ' . $e->getMessage());
            return $this->redirect([ 'action' => 'login' ]);
        }

        $this->Flash->error('You are not authorized to access this page directly');
        return $this->redirect([ 'action' => 'login' ]);
    }

}

?>
