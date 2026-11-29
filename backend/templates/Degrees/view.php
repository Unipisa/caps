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
?>
<h1><?= $degree->academic_years() . ": " . $degree['name'] ?></h1>

<?= $this->element('card-start'); ?>
    <div class="d-flex mb-2">
        <a href="<?= $this->Url->build(['action' => 'index']) ?>" class="mr-2">
            <button type="button" class="btn btn-sm btn-primary"><i class="fas fa-arrow-left mr-2"></i>Tutti i corsi di laurea</button>
        </a>
        <a href="<?= $this->Url->build(['action' => 'edit', $degree['id']]) ?>" class="mr-2">
            <button type="button" class="btn btn-sm btn-primary">Modifica</button>
        </a>
        <?= $this->Form->postButton('Elimina', ['action' => 'delete', $degree['id']], [
            'class' => 'btn btn-sm btn-danger mr-2',
            'form' => ['class' => 'd-inline'],
            'confirm' => 'Sei sicuro di voler cancellare questo corso?',
        ]) ?>
    </div>

    <table class="table">
        <tr>
            <th>Nome</th>
            <td><?php echo h($degree['name']); ?></td>
        </tr>
        <tr>
            <th>Anno accademico</th>
            <td><?php echo $degree->academic_years(); ?></td>
        </tr>
        <tr>
            <th>Anni</th>
            <td><?php echo $degree['years']; ?></td>
        </tr>
        <tr>
            <th>Attivato</th>
            <td><?= $degree['enabled'] ? 'Attivo' : 'Non attivo' ?></td>
        </tr>
        <tr>
            <th>Richiesta parere</th>
            <td><?=  $degree->sharingMode(); ?></td>
        </tr>
        <tr>
            <th>Gruppo esami per la scelta libera</th>
            <td><?= $degree['default_group_id'] ? $degree['default_group']['name'] : "tutti gli esami" ?></td>
        </tr>
    </table>

<?= $this->element('card-end'); ?>

<?= $this->element('card-start', [
    'header' => 'Messaggi'
]); ?>

    <p>Questi messaggi vengono mostrati allo studente che visualizza il piano.
    Possono essere personalizzati per indicare le procedure da seguire nei vari casi. 
    </p>
      

    <table class="table">
        <tr>
            <th>Accettazione</th>
            <td><?= $degree['approval_message'] ?></td>
        </tr>
        <tr>
            <th>Sottomissione</th>
            <td><?= $degree['submission_message'] ?></td>
        </tr>
        <tr>
            <th>Rifiuto</th>
            <td><?= $degree['rejection_message'] ?></td>
        </tr>
        <tr>
            <th>Esami a scelta</th>
            <td><?= $degree['free_choice_message'] ?></td>
        </tr>
    </table>
<?= $this->element('card-end'); ?>

<?= $this->element('card-start', [ 'header' => 'E-mail' ]) ?>
  <p>L'accettazione, sottomissione, e rifiuto di un piano di studi possono essere comuncati 
    via e-mail allo studente e agli indirizzi specificati nelle 
    <?= $this->Html->link('impostazioni', [ 'controller' => 'settings', 'action' => 'index' ]) ?>.
    Questo avviene 
    solo per gli eventi selezionati qui. 
    </p>
      
    <table class="table">
        <tr>
            <th>Accettazione</th>
            <td><?= $degree['approval_confirmation'] ? 'E-mail abilitata' : 'E-mail disabilitata' ?></td>
        </tr>
        <tr>
            <th>Sottomissione</th>
            <td><?= $degree['submission_confirmation'] ? 'E-mail abilitata' : 'E-mail disabilitata' ?></td>
        </tr>
        <tr>
            <th>Rifiuto</th>
            <td><?= $degree['rejection_confirmation'] ? 'E-mail abilitata' : 'E-mail disabilitata' ?></td>
        </tr>
        <tr>
            <th>Commenti e allegati</th>
            <td><?= $degree['attachment_confirmation'] ? 'E-mail abilitata' : 'E-mail disabilitata' ?></td>
        </tr>
    </table>
<?= $this->element('card-end'); ?>

<?= $this->element('card-start', [ 'header' => 'Nota nel piano di studi' ]) ?>
    <table class="table">
        <p>Il piano di studi può contenere una nota, che viene mostrata allo studente quando visualizza il piano.
        Se il paragrafo descrittivo è vuoto, la nota non viene mostrata. Altrimenti, viene mostrato un blocco "Nota" con il testo del paragrafo descrittivo, seguito da un campo di testo contenente il testo precompilato, che lo studente può modificare. 
        </p>
        <tr>
            <th>Paragrafo descrittivo</th>
            <td><?= $degree['note_label'] ?></td>
        </tr>
        <tr>
            <th>Testo precompilato</th>
            <td style="white-space: pre-wrap;"><?= h($degree['note_default']) ?></td>
        </tr>
    </table>
<?= $this->element('card-end'); ?>


