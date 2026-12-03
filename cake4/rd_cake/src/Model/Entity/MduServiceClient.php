<?php
declare(strict_types=1);

namespace App\Model\Entity;

use Cake\ORM\Entity;

class MduServiceClient extends Entity
{
    protected $_hidden = ['token_hash'];

    public function getScopeList(): array
    {
        if (empty($this->scopes)) {
            return [];
        }
        $decoded = json_decode((string)$this->scopes, true);
        if (is_array($decoded)) {
            return array_values(array_filter(array_map('strval', $decoded)));
        }

        return array_values(array_filter(array_map('trim', explode(',', (string)$this->scopes))));
    }
}
