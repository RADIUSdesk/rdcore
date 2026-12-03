<?php
declare(strict_types=1);

namespace App\Service\Mdu;

/**
 * Abstraction for mapping NAS/AP targets to reachable enforcement endpoints,
 * dispatching targeted Disconnect-Requests (RFC 5176 or equivalent), and verifying
 * actual session closure / isolation independently of Disconnect-ACK alone.
 */
interface MduSessionEnforcementInterface
{
    /**
     * Resolve NAS/AP enforcement endpoint and verify current reachability.
     *
     * @param array $target Normalized target fields from mdu_revocation_targets
     * @return array{reachable:bool,deliveryMethod:string,endpoint:string,secret?:string,port?:int,reason?:string,details?:array}
     */
    public function resolveEndpoint(array $target): array;

    /**
     * Send a targeted disconnect for a single session/target.
     *
     * @param array $target Target fields
     * @param array $endpoint Resolved endpoint info from resolveEndpoint()
     * @return array{dispatched:bool,ack:bool,retryable:bool,error?:string,rawOutput?:string,details?:array}
     */
    public function dispatchDisconnect(array $target, array $endpoint): array;

    /**
     * Confirm actual enforcement (e.g. radacct.acctstoptime IS NOT NULL or verified isolation).
     * Disconnect-ACK alone is NOT confirmation.
     *
     * @param array $target Target fields
     * @return array{confirmed:bool,sessionClosed:bool,isolationVerified:bool,evidenceInvalidated:bool,reason:string,details?:array}
     */
    public function verifyEnforcement(array $target): array;
}
