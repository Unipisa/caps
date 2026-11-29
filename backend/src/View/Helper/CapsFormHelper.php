<?php
declare(strict_types=1);

namespace App\View\Helper;

use Cake\View\Helper\FormHelper;

/**
 * Bootstrap defaults for form buttons, while allowing callers to override classes.
 */
class CapsFormHelper extends FormHelper
{
    public function button(string $title, array $options = []): string
    {
        $options += ['class' => 'btn btn-primary'];

        return parent::button($title, $options);
    }
}
