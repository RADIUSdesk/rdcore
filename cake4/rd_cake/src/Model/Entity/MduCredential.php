<?php
declare(strict_types=1);

namespace App\Model\Entity;

use Cake\ORM\Entity;

class MduCredential extends Entity
{
    protected $_hidden = ['ppsk_ciphertext', 'ppsk_iv', 'ppsk_tag', 'ppsk_hmac'];
}
