<?php
declare(strict_types=1);

namespace App\Model\Entity;

use Cake\ORM\Entity;

final class GraphqlToken extends Entity
{
    protected array $_accessible = ['*' => false];
    protected array $_hidden = ['token_hash'];
}
