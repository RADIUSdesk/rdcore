<?php
declare(strict_types=1);

namespace App\Model\Table;

use Cake\ORM\Table;
use Cake\Validation\Validator;

class MduPpskOperationsTable extends Table
{
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->setTable('mdu_ppsk_operations');
        $this->setPrimaryKey('id');
        $this->addBehavior('Timestamp');

        $this->belongsTo('MduCredentials', [
            'foreignKey' => 'credential_id',
        ]);
        $this->belongsTo('Realms');
        $this->belongsTo('RealmVlans');
    }

    public function validationDefault(Validator $validator): Validator
    {
        $validator
            ->notEmptyString('operation_id')
            ->notEmptyString('occupancy_id')
            ->inList('operation_type', ['ENSURE_ACTIVE', 'REPLACE'])
            ->inList('logical_result', ['SUCCEEDED', 'PENDING_UNKNOWN', 'DEFINITIVE_FAILURE', 'REJECTED']);

        return $validator;
    }
}
