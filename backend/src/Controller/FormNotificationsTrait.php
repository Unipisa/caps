<?php
declare(strict_types=1);

namespace App\Controller;

use Cake\Mailer\Mailer;
use Cake\Validation\Validation;

/** Emails sent to the owner of a form when its state changes; shared by the web and API controllers. */
trait FormNotificationsTrait
{
    private function get_form($id)
    {
        $form = $this->Forms->get($id, contain: [ 'Users', 'FormTemplates']);
        $form['data_expanded'] = (array)$form->decodedData();
        return $form;
    }

    private function createEmail($form)
    {
        $email = new Mailer('default');

        $form_data = (array)$form->decodedData();

        // Find the address that need to be notified in Cc, if any
        $cc_addresses = array_map(
            function ($address) use ($form_data) {
                $address = trim($address);

                if ($address && $address[0] == '$') {
                    // Try to find the field in the form data for the substituion
                    $key = substr($address, 1);
                    if (is_string($form_data[$key] ?? null)) {
                        return trim($form_data[$key]);
                    }
                }

                return $address;
            },
            explode(',', (string)$form['form_template']['notify_emails'])
        );

        // We only select valid email addresses, the remaining are ignored.
        $cc_addresses = array_filter($cc_addresses, function ($address) {
            return Validation::email($address);
        });

        if (count($cc_addresses) > 0) {
            $email->addCc($cc_addresses);
        }

        $email->setViewVars([ 'settings' => $this->getSettings(), 'form' => $form ])
            ->setEmailFormat('html');

        return $email;
    }

    private function notify($form_id, $template_name, $subject): bool
    {
        $form = $this->get_form($form_id);

        if ($form['user']['email'] == "" || $form['user']['email'] == null) {
            $this->log("User " . $form['user']['username'] . " has no email");
            return False;
        }
        $email = $this->createEmail($form)        
            ->setTo($form['user']['email'])
            ->setSubject($subject . ": " . $form['form_template']['name']);
        $email->viewBuilder()->setTemplate($template_name);
        try {
            $email->send();
            return True;
        } catch (\Exception $e) {
            $this->log("Could not send email: " . $e->getMessage());
            return False;
        }
    }

    private function notifySubmission($form_id): bool {
        return $this->notify($form_id, 'form_submission', 'Modulo inviato');
    }

    private function notifyApproval($form_id): bool {
        return $this->notify($form_id, 'form_approval', 'Richiesta approvata');
    }

    private function notifyRejection($form_id): bool {
        return $this->notify($form_id, 'form_rejection', 'Richiesta negata');
    }
}
