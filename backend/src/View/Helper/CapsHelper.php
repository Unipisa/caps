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

namespace App\View\Helper;

use App\Model\Entity\Form;
use Cake\Cache\Cache;
use Cake\Core\Configure;
use Cake\View\Helper;
use Cake\Chronos\Date;


class CapsHelper extends Helper {

    public function jsName() {
        return $this->computeAssetVersioning();
    }

    public function graphqlExplorerJsName(): string {
        return $this->readVersionedAsset(
            'graphql-explorer.js.version', 'graphql_explorer_js_name', 'graphql_explorer_js_time'
        ) ?? 'graphql-explorer.js';
    }

    public function graphqlExplorerCssName(): string {
        return $this->readVersionedAsset(
            'graphql-explorer.css.version', 'graphql_explorer_css_name', 'graphql_explorer_css_time'
        ) ?? 'graphql-explorer.css';
    }

    public function cssName() {
        return $this->readVersionedAsset("caps.css.version", "css_name", "css_time");
    }

    /**
     * Return an appropriate bootstrap color based on the proposal state. 
     * In particular, green if accepted, yellow for submission, red for 
     * rejected, gray otherwise. 
     */
    public function proposalColor($item) {
        switch ($item['state']) {
            case 'approved':
                return "success";
                break;
            case 'submitted':
                if ($item instanceof Form && !$item['form_template']['require_approval']) {
                    return "success";
                }
                return "warning";
                break;
            case 'rejected':
                return "danger";
                break;
            default:
                return 'secondary';
                break;
        }
    }

    public function badge($item, $class = "") {
        // $item can be a Proposal or Form instance
        $statusclass = $this->proposalColor($item);
        $status = [
            'draft' => 'Bozza',
            'submitted' => 'Inviato',
            'approved' => 'Approvato',
            'rejected' => 'Rifiutato'
        ][$item['state']];

        $cl = "badge" . " " . $class;
        return "<span class=\"$cl badge-$statusclass\">$status</span>";
    }

    public function proposalMessage($proposal) {
        switch ($proposal['state']) {
            case 'approved':
                return $proposal['curriculum']['degree']['approval_message'];
                break;
            case 'submitted':
                return $proposal['curriculum']['degree']['submission_message'];
                break;
            case 'rejected':
                return $proposal['curriculum']['degree']['rejection_message'];
                break;
            default:
                return "";
                break;
        }
    }

    // Format a date according the standard in Caps; if the data is null, just 
    // return the alternative string provided. 
    public function formatDate($d, $fallback = "nessuna data") {
      $Caps = Configure::read('Caps');

      if ($d instanceof \Cake\Chronos\ChronosDate) {
        return $d->setTimezone($Caps['timezone'])->i18nformat('dd/MM/yyyy');
      } 
      
      if ($d != null) {
        return $d->setTimezone($Caps['timezone'])->i18nformat('dd/MM/yyyy, HH:mm');
      } 

      return $fallback;
    }

        /**
     * Compute an MD5 sum of the static assets (JS and CSS) files that
     * will be served with the applications.
     *
     * Since these change frequently in production, we server them with
     * a short query string that forces a cache refresh when an update
     * is pushed.
     *
     * The information is cached, so this is only computed at the first
     * call to this function, or after the cache has been manually cleared.
     *
     * @return void
     */
    private function computeAssetVersioning()
    {
        $minified = $this->readVersionedAsset("caps.min.js.version", "js_min_name", "js_min_time");

        if (Configure::read('debug')) {
            // The Docker image only includes the production build: use it when the development one is missing
            return $this->readVersionedAsset("caps.js.version", "js_name", "js_time") ?? $minified ?? "caps.js";
        }

        return $minified ?? "caps.min.js";
    }

    private function readVersionedAsset($version_file, $name_cache_key, $time_cache_key)
    {
        $asset_name = Cache::read($name_cache_key);
        $asset_time = Cache::read($time_cache_key);

        $ver_file = WWW_ROOT . DS . "js" . DS . $version_file;

        if (! file_exists($ver_file)) {
            return null;
        }

        $ver_time = stat($ver_file)["mtime"];

        if ($asset_name == false || $ver_time > $asset_time) {
            $asset_name = file_get_contents($ver_file);
            Cache::write($name_cache_key, $asset_name);
            Cache::write($time_cache_key, $ver_time);
        }

        return $asset_name;
    }

}

?>
