<?php
declare(strict_types=1);

namespace App\Controller\Api\V1;

use App\Controller\AppController;
use App\Service\Mdu\MduPpskService;
use App\Service\Mdu\MduRevocationService;
use App\Service\Mdu\MduServiceAuth;
use Cake\Http\Response;

/**
 * Authenticated service-to-service REST API for MDU PPSK provisioning,
 * read-only operation reconciliation, asynchronous revocation, and active secret retrieval.
 */
class PpskController extends AppController
{
    private MduServiceAuth $serviceAuth;
    private MduPpskService $ppskService;
    private MduRevocationService $revocationService;

    public function initialize(): void
    {
        parent::initialize();
        $this->Authentication->allowUnauthenticated([
            'ensureActive',
            'replace',
            'revoke',
            'operationStatus',
            'retryRevocation',
            'credentialSecret',
        ]);

        $this->serviceAuth = new MduServiceAuth();
        $this->ppskService = new MduPpskService();
        $this->revocationService = new MduRevocationService(null, null, $this->ppskService);
    }

    public function ensureActive(): Response
    {
        $this->request->allowMethod(['post']);
        $auth = $this->serviceAuth->authorizeRequest($this->request, MduServiceAuth::SCOPE_WRITE);
        if (!$auth['authorized']) {
            return $this->jsonResponse((int)$auth['status'], [
                'success' => false,
                'errorCode' => $auth['errorCode'],
                'message' => $auth['message'],
            ]);
        }

        $payload = $this->extractJsonPayload();
        $result = $this->ppskService->ensureActive($payload, $auth['client']);

        return $this->jsonResponse($result['status'], $result['body']);
    }

    public function replace(): Response
    {
        $this->request->allowMethod(['post']);
        $auth = $this->serviceAuth->authorizeRequest($this->request, MduServiceAuth::SCOPE_WRITE);
        if (!$auth['authorized']) {
            return $this->jsonResponse((int)$auth['status'], [
                'success' => false,
                'errorCode' => $auth['errorCode'],
                'message' => $auth['message'],
            ]);
        }

        $payload = $this->extractJsonPayload();
        $result = $this->ppskService->replace($payload, $auth['client']);

        return $this->jsonResponse($result['status'], $result['body']);
    }

    public function revoke(): Response
    {
        $this->request->allowMethod(['post']);
        $auth = $this->serviceAuth->authorizeRequest($this->request, MduServiceAuth::SCOPE_REVOKE);
        if (!$auth['authorized']) {
            return $this->jsonResponse((int)$auth['status'], [
                'success' => false,
                'errorCode' => $auth['errorCode'],
                'message' => $auth['message'],
            ]);
        }

        $payload = $this->extractJsonPayload();
        $result = $this->revocationService->initiateRevocation($payload, $auth['client']);

        return $this->jsonResponse($result['status'], $result['body']);
    }

    public function operationStatus(string $operationId): Response
    {
        $this->request->allowMethod(['get']);
        $auth = $this->serviceAuth->authorizeRequest($this->request, MduServiceAuth::SCOPE_READ);
        if (!$auth['authorized']) {
            return $this->jsonResponse((int)$auth['status'], [
                'success' => false,
                'errorCode' => $auth['errorCode'],
                'message' => $auth['message'],
            ]);
        }

        $query = $this->request->getQueryParams();
        $options = [
            'diagnostics' => filter_var($query['diagnostics'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'occupancyId' => $query['occupancyId'] ?? '',
        ];
        $result = $this->ppskService->getOperationStatus($operationId, $options, $auth['client']);

        return $this->jsonResponse($result['status'], $result['body']);
    }

    public function retryRevocation(string $operationId): Response
    {
        $this->request->allowMethod(['post']);
        $auth = $this->serviceAuth->authorizeRequest($this->request, MduServiceAuth::SCOPE_REVOKE);
        if (!$auth['authorized']) {
            return $this->jsonResponse((int)$auth['status'], [
                'success' => false,
                'errorCode' => $auth['errorCode'],
                'message' => $auth['message'],
            ]);
        }

        $result = $this->revocationService->retryRevocation($operationId, $auth['client']);

        return $this->jsonResponse($result['status'], $result['body']);
    }

    public function credentialSecret(string $credentialRef): Response
    {
        $this->request->allowMethod(['get']);
        $auth = $this->serviceAuth->authorizeRequest($this->request, MduServiceAuth::SCOPE_SECRET_READ);
        if (!$auth['authorized']) {
            return $this->jsonResponse((int)$auth['status'], [
                'success' => false,
                'errorCode' => $auth['errorCode'],
                'message' => $auth['message'],
            ]);
        }

        $result = $this->ppskService->getCredentialSecret($credentialRef, $auth['client']);

        return $this->jsonResponse($result['status'], $result['body']);
    }

    private function extractJsonPayload(): array
    {
        $data = $this->request->getData();
        if (is_array($data) && $data !== []) {
            return $data;
        }
        $raw = (string)$this->request->getBody();
        if ($raw !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        return [];
    }

    private function jsonResponse(int $status, array $body): Response
    {
        return $this->response
            ->withStatus($status)
            ->withType('application/json')
            ->withHeader('Cache-Control', 'no-store, no-cache, must-revalidate')
            ->withHeader('Pragma', 'no-cache')
            ->withStringBody((string)json_encode($body, JSON_UNESCAPED_SLASHES));
    }
}
