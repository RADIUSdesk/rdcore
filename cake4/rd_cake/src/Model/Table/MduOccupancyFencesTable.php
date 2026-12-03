<?php
declare(strict_types=1);

namespace App\Model\Table;

use Cake\ORM\Table;
use Cake\Validation\Validator;

class MduOccupancyFencesTable extends Table
{
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->setTable('mdu_occupancy_fences');
        $this->setPrimaryKey('id');
        $this->addBehavior('Timestamp');

        $this->belongsTo('Realms');
        $this->belongsTo('RealmVlans');
        $this->belongsTo('ActiveCredential', [
            'className' => 'MduCredentials',
            'foreignKey' => 'active_credential_id',
        ]);
    }

    public function validationDefault(Validator $validator): Validator
    {
        $validator
            ->notEmptyString('occupancy_id')
            ->inList('authorization_state', ['ABSENT', 'AUTHORIZED', 'REVOKED']);

        return $validator;
    }
}
