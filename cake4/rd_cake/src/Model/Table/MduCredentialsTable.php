<?php
declare(strict_types=1);

namespace App\Model\Table;

use Cake\ORM\Table;
use Cake\Validation\Validator;

class MduCredentialsTable extends Table
{
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->setTable('mdu_credentials');
        $this->setPrimaryKey('id');
        $this->addBehavior('Timestamp');

        $this->belongsTo('PermanentUsers');
        $this->belongsTo('Realms');
        $this->belongsTo('RealmVlans');
    }

    public function validationDefault(Validator $validator): Validator
    {
        $validator
            ->notEmptyString('credential_ref')
            ->notEmptyString('occupancy_id')
            ->notEmptyString('username')
            ->inList('status', ['ACTIVE', 'DISABLED', 'REVOKED']);

        return $validator;
    }
}
