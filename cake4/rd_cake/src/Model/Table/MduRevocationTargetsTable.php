<?php
declare(strict_types=1);

namespace App\Model\Table;

use Cake\ORM\Table;
use Cake\Validation\Validator;

class MduRevocationTargetsTable extends Table
{
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->setTable('mdu_revocation_targets');
        $this->setPrimaryKey('id');
        $this->addBehavior('Timestamp');

        $this->belongsTo('MduRevocationOperations', [
            'foreignKey' => 'revocation_operation_id',
            'bindingKey' => 'operation_id',
        ]);
    }

    public function validationDefault(Validator $validator): Validator
    {
        $validator
            ->notEmptyString('revocation_operation_id')
            ->notEmptyString('target_correlation')
            ->notEmptyString('occupancy_id')
            ->inList('status', ['PENDING', 'WAITING_OFFLINE', 'DISCONNECT_SENT', 'CONFIRMED', 'FAILED']);

        return $validator;
    }
}
