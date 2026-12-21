<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 lambda9 GmbH <support@lambda9.de>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\IntegrationSignd\Controller;

use OCA\IntegrationSignd\AppInfo\Application;
use OCA\IntegrationSignd\Db\Process;
use OCA\IntegrationSignd\Db\ProcessMapper;
use OCA\IntegrationSignd\Service\SignApiService;
use OCA\IntegrationSignd\Service\TransferService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\Files\IRootFolder;
use OCP\IRequest;
use OCP\IConfig;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

class ProcessController extends Controller {
    public function __construct(
        IRequest $request,
        private SignApiService $signApiService,
        private ProcessMapper $processMapper,
        private IRootFolder $rootFolder,
        private IUserSession $userSession,
        private IConfig $config,
        private LoggerInterface $logger,
        private TransferService $transfers,
    ) {
        parent::__construct(Application::APP_ID, $request);
    }

    /**
     * Get current user's display name and email
     *
     * @NoAdminRequired
     */
    public function currentUser(): JSONResponse {
        $user = $this->userSession->getUser();
        if ($user === null) {
            return new JSONResponse(['error' => 'Not authenticated'], Http::STATUS_UNAUTHORIZED);
        }

        return new JSONResponse([
            'displayName' => $user->getDisplayName(),
            'email' => $user->getEMailAddress() ?? '',
        ]);
    }

    /**
     * Get all processes for a file
     *
     * @NoAdminRequired
     */
    public function getByFileId(int $fileId): JSONResponse {
        try {
            $processes = $this->processMapper->findByFileId($fileId);
            $result = [];

            foreach ($processes as $process) {
                $baseData = $this->processToArray($process);

                $viewer = $this->userSession->getUser()?->getUID();
                $locations = $viewer ? $this->transfers->locations($process, $viewer) : [];
                $baseData = ($locations[$process->getProcessId()] ?? []) + $baseData;
                $baseData['canSave'] = $viewer === $process->getUserId();

                // Try to fetch meta from sign API
                try {
                    $meta = $this->signApiService->getMeta($process->getProcessId());

                    // Draft: wizard started but not completed
                    if (!empty($meta['drafts'])) {
                        $draft = $meta['drafts'][0];
                        $data = $baseData;
                        $data['isDraft'] = true;
                        $data['meta'] = [
                            'draftId' => $draft['draftId'] ?? null,
                            'name' => $draft['name'] ?? null,
                            'created' => $draft['created'] ?? null,
                            'filename' => $draft['filename'] ?? null,
                        ];
                        $result[] = $data;
                    }

                    // All completed/active processes
                    if (!empty($meta['processes'])) {
                        foreach ($meta['processes'] as $processMeta) {
                            // Decode apiClientMetaData (signd returns it as JSON string)
                            if (isset($processMeta['apiClientMetaData']) && is_string($processMeta['apiClientMetaData'])) {
                                $processMeta['apiClientMetaData'] = json_decode($processMeta['apiClientMetaData'], true) ?? [];
                            }
                            $docId = $processMeta['documentId'] ?? $process->getProcessId();
                            $data = ($locations[$docId] ?? []) + $baseData;
                            $data['processId'] = $docId;
                            $data['meta'] = $processMeta;
                            $result[] = $data;
                        }
                    }

                    // No drafts and no processes — include base entry without meta
                    if (empty($meta['drafts']) && empty($meta['processes'])) {
                        $result[] = $baseData;
                    }
                } catch (\Exception $e) {
                    $this->logger->debug('Failed to fetch meta for process', [
                        'processId' => $process->getProcessId(),
                        'exception' => $e,
                    ]);
                    $result[] = $baseData;
                }
            }

            return new JSONResponse($result);
        } catch (\Exception $e) {
            $this->logger->error('Failed to get processes for file', [
                'fileId' => $fileId,
                'exception' => $e,
            ]);
            return SignApiService::apiErrorResponse($e, 'Failed to load processes');
        }
    }

    /**
     * Start a new signing wizard
     *
     * @NoAdminRequired
     */
    public function startWizard(int $fileId, bool $notifyInitiator = true, string $initiatorEmail = ''): JSONResponse {
        $user = $this->userSession->getUser();
        if ($user === null) {
            return new JSONResponse(['error' => 'Not authenticated'], Http::STATUS_UNAUTHORIZED);
        }

        $userId = $user->getUID();

        try {
            // Get the file from NC storage
            $userFolder = $this->rootFolder->getUserFolder($userId);
            $files = $userFolder->getById($fileId);

            if (empty($files)) {
                return new JSONResponse(['error' => 'File not found'], Http::STATUS_NOT_FOUND);
            }

            $file = $files[0];

            if (!($file instanceof \OCP\Files\File)) {
                return new JSONResponse(['error' => 'Not a file'], Http::STATUS_BAD_REQUEST);
            }

            // Read file content and encode as base64
            $content = $file->getContent();
            $base64Content = base64_encode($content);

            // Build the request for sign API
            $instanceId = $this->config->getSystemValue('instanceid');
            $wizardData = [
                'pdfFilename' => $file->getName(),
                'pdfData' => $base64Content,
                'name' => $file->getName(),
                'initiatorName' => $user->getDisplayName(),
                'apiClientMetaData' => json_encode([
                    'applicationName' => 'nextcloud-signd',
                    'applicationMetaData' => [
                        'ncFileId' => (string) $fileId,
                        'ncFilePath' => $file->getPath(),
                        'ncFileName' => $file->getName(),
                        'ncUserId' => $userId,
                        'ncInstanceId' => $instanceId,
                    ],
                ]),
            ];

            // Initiator email: disabled, custom, or fallback to NC user email
            if (!$notifyInitiator) {
                $wizardData['initiatorEmail'] = '';
            } elseif ($initiatorEmail !== '') {
                $wizardData['initiatorEmail'] = $initiatorEmail;
            } else {
                $userEmail = $user->getEMailAddress();
                if ($userEmail !== null && $userEmail !== '') {
                    $wizardData['initiatorEmail'] = $userEmail;
                }
            }

            // Call sign API
            $result = $this->signApiService->startWizard($wizardData);

            if (!isset($result['processId']) || !isset($result['wizardUrl'])) {
                return new JSONResponse(
                    ['error' => 'Invalid response from sign API'],
                    Http::STATUS_INTERNAL_SERVER_ERROR
                );
            }

            // Save to our database
            $process = new Process();
            $process->setFileId($fileId);
            $process->setProcessId($result['processId']);
            $process->setUserId($userId);
            $parent = $file->getParent();
            $process->setTargetDir($parent->getPath());
            $process->setFolderId($parent->getId());
            $process->setOriginalName($file->getName());
            $this->processMapper->insert($process);

            return new JSONResponse([
                'wizardUrl' => $result['wizardUrl'],
                'processId' => $result['processId'],
            ]);
        } catch (\Exception $e) {
            $this->logger->error('Failed to start wizard', [
                'fileId' => $fileId,
                'exception' => $e,
            ]);
            return SignApiService::apiErrorResponse($e, 'Failed to start signing process');
        }
    }

    /**
     * Refresh a process status
     *
     * @NoAdminRequired
     */
    public function refresh(string $processId): JSONResponse {
        try {
            $process = $this->processMapper->findByProcessId($processId);
        } catch (DoesNotExistException) {
            return new JSONResponse(['error' => 'Process not found'], Http::STATUS_NOT_FOUND);
        }

        try {
            $meta = $this->signApiService->getMeta($processId);

            $viewer = $this->userSession->getUser()?->getUID();
            $locations = $viewer ? $this->transfers->locations($process, $viewer) : [];
            $data = ($locations[$processId] ?? []) + $this->processToArray($process);
            $data['canSave'] = $viewer === $process->getUserId();
            if (isset($meta['processes'][0])) {
                $data['meta'] = $meta['processes'][0];
            }

            return new JSONResponse($data);
        } catch (\Exception $e) {
            $this->logger->error('Failed to refresh process', [
                'processId' => $processId,
                'exception' => $e,
            ]);
            return SignApiService::apiErrorResponse($e, 'Failed to refresh process status');
        }
    }

    /**
     * Download signed PDF and save to NC
     *
     * @NoAdminRequired
     */
    public function download(string $processId): JSONResponse {
        $user = $this->userSession->getUser();
        if ($user === null) {
            return new JSONResponse(['error' => 'Not authenticated'], Http::STATUS_UNAUTHORIZED);
        }

        try {
            return new JSONResponse($this->transfers->manual($processId, $user->getUID()));
        } catch (DoesNotExistException) {
            return new JSONResponse(['errorCode' => 'TRANSFER_GONE'], Http::STATUS_NOT_FOUND);
        } catch (\Exception $e) {
            $code = TransferService::errorCode($e);
            $status = match ($code) {
                'TRANSFER_OWNER' => Http::STATUS_FORBIDDEN,
                'TRANSFER_WRITE', 'TRANSFER_SPACE' => Http::STATUS_INSUFFICIENT_STORAGE,
                'PDF_NOT_READY' => Http::STATUS_LOCKED,
                'TRANSFER_GONE' => Http::STATUS_NOT_FOUND,
                default => Http::STATUS_BAD_GATEWAY,
            };
            return new JSONResponse(['errorCode' => $code], $status);
        }
    }

    /**
     * Resume an unfinished wizard (draft)
     *
     * @NoAdminRequired
     */
    public function resumeWizard(string $processId): JSONResponse {
        try {
            $this->processMapper->findByProcessId($processId);
        } catch (DoesNotExistException) {
            return new JSONResponse(['error' => 'Process not found'], Http::STATUS_NOT_FOUND);
        }

        try {
            $result = $this->signApiService->resumeWizard($processId);
            return new JSONResponse(['wizardUrl' => $result['wizardUrl'] ?? '']);
        } catch (\Exception $e) {
            $this->logger->error('Failed to resume wizard', [
                'processId' => $processId,
                'exception' => $e,
            ]);
            return SignApiService::apiErrorResponse($e, 'Failed to resume wizard');
        }
    }

    /**
     * Cancel an unfinished wizard (draft)
     *
     * @NoAdminRequired
     */
    public function cancelWizard(string $processId): JSONResponse {
        try {
            $process = $this->processMapper->findByProcessId($processId);
        } catch (DoesNotExistException) {
            return new JSONResponse(['error' => 'Process not found'], Http::STATUS_NOT_FOUND);
        }

        try {
            $this->signApiService->cancelWizard($processId);
            $this->processMapper->delete($process);
            return new JSONResponse(['status' => 'ok']);
        } catch (\Exception $e) {
            $this->logger->error('Failed to cancel wizard', [
                'processId' => $processId,
                'exception' => $e,
            ]);
            return SignApiService::apiErrorResponse($e, 'Failed to cancel wizard');
        }
    }

    /**
     * Proxy for signature image from signd
     *
     * @NoAdminRequired
     * @NoCSRFRequired
     */
    public function signatureImage(string $signatureKey): DataDownloadResponse|JSONResponse {
        try {
            $imageData = $this->signApiService->getSignatureImage($signatureKey);
            $response = new DataDownloadResponse($imageData, 'signature.gif', 'image/gif');
            $response->addHeader('Cache-Control', 'public, max-age=86400, immutable');
            return $response;
        } catch (\Exception $e) {
            $this->logger->error('Failed to fetch signature image', [
                'signatureKey' => $signatureKey,
                'exception' => $e,
            ]);
            return new JSONResponse(['error' => 'Failed to load signature image'], Http::STATUS_BAD_GATEWAY);
        }
    }

    private function processToArray(Process $process): array {
        return [
            'id' => $process->getId(),
            'fileId' => $process->getFileId(),
            'processId' => $process->getProcessId(),
            'userId' => $process->getUserId(),
            'targetDir' => $process->getTargetDir(),
            'finishedPdfPath' => null,
        ];
    }
}
