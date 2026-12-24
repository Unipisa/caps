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
<?php
$Caps = ($Caps ?? []) + ['timezone' => date_default_timezone_get()];
$settings ??= [];
$user ??= null;
?>

<script>
    (function () {
        const startCaps = function () {
            window.Caps = new CapsController(
                '<?= $this->Url->build('/') ?>', 
                '<?= $this->request->getParam('controller') ?>', 
                '<?= $this->request->getParam('action') ?>',
                <?= json_encode([
                    '_csrfToken' => $this->request->getAttribute('csrfToken'),
                    'pass' => $this->request->getParam('pass'),
                    '?' => $this->request->getQueryParams('?'),
                    'user' => $user,
                    'settings' => $settings,
                    'timezone' => $Caps['timezone'],
                    'caps' => [
                        'timezone' => $Caps['timezone'],
                        'adminToken' => isset($capsAdminToken) ? $capsAdminToken : null,
                    ],
                    'form_templates_enabled' => $form_templates_enabled ?? false,
                    'degree_sessions_enabled' => $degree_sessions_enabled ?? false,
                ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE)
                ?>);
        };

        if (window.CapsController) {
            startCaps();
        } else {
            window.addEventListener('caps:ready', startCaps, { once: true });
        }
    })();
</script>
