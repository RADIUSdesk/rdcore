<?php
declare(strict_types=1);

namespace App\Model\Table;

use Cake\ORM\Table;
use Cake\Validation\Validator;

class MduRevocationOperationsTable extends Table
{
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->setTable('mdu_revocation_operations');
        $this->setPrimaryKey('id');
        $this->addBehavior('Timestamp');

        $this->hasMany('MduRevocationTargets', [
            'foreignKey' => 'revocation_operation_id',
            'bindingKey' => 'operation_id',
        ]);
    }

    public function validationDefault(Validator $validator): Validator
    {
        $validator
            ->notEmptyString('operation_id')
            ->notEmptyString('occupancy_id')
            ->inList('revocation_scope', ['TERMINAL_OCCUPANCY', 'CORRECTIVE_CREDENTIAL'])
            ->inList('phase', ['PENDING', 'REVOKING_CREDENTIAL', 'REVOKING_SESSIONS', 'COMPLETED'])
            ->inList('execution_status', ['PENDING', 'RUNNING', 'WAITING', 'RETRY_PENDING', 'FAILED', 'SUCCEEDED'])
            ->inList('aggregate_status', ['PENDING', 'FAILED', 'COMPLETED']);

        return $validator;
    }
}
