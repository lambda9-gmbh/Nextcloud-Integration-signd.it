<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 lambda9 GmbH <support@lambda9.de>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\IntegrationSignd\Controller;

use OCA\IntegrationSignd\AppInfo\Application;
use OCA\IntegrationSignd\Db\ProcessMapper;
use OCA\IntegrationSignd\Service\SignApiService;
use OCA\IntegrationSignd\Service\TransferService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\Files\IRootFolder;
use OCP\IRequest;
use OCP\IConfig;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

class OverviewController extends Controller {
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
     * List processes from sign API, scoped to this NC instance.
     *
     * @NoAdminRequired
     */
    public function list(
        string $status = 'ALL',
        int $limit = 25,
        int $offset = 0,
        string $searchQuery = '',
        string $dateFrom = '',
        string $dateTo = '',
        string $sortCriteria = '',
        string $sortOrder = '',
        bool $onlyMine = false,
    ): JSONResponse {
        try {
            $instanceId = $this->config->getSystemValue('instanceid');

            // Build metadataSearch — always scope to this NC instance
            $metadataSearch = [
                'applicationMetaData.ncInstanceId' => $instanceId,
            ];

            // Filter to current user if requested
            if ($onlyMine) {
                $user = $this->userSession->getUser();
                if ($user !== null) {
                    $metadataSearch['applicationMetaData.ncUserId'] = $user->getUID();
                }
            }

            $params = [
                'status' => $status,
                'limit' => $limit,
                'offset' => $offset,
                'metadataSearch' => json_encode($metadataSearch),
            ];

            if ($searchQuery !== '') {
                $params['searchQuery'] = $searchQuery;
                $params['searchMatchType'] = 'LIKE';
            }

            if ($dateFrom !== '') {
                $params['dateFrom'] = $dateFrom;
            }

            if ($dateTo !== '') {
                $params['dateTo'] = $dateTo;
            }

            if ($sortCriteria !== '') {
                $params['sortCriteria'] = $sortCriteria;
            }

            if ($sortOrder !== '') {
                $params['sortOrder'] = $sortOrder;
            }

            $result = $this->signApiService->listProcesses($params);

            // Enrich processes with _ncFileExists flag
            $user = $this->userSession->getUser();
            if ($user !== null && !empty($result['processes'])) {
                $userFolder = $this->rootFolder->getUserFolder($user->getUID());

                // Decode apiClientMetaData (signd returns it as JSON string)
                foreach ($result['processes'] as $i => $proc) {
                    if (isset($proc['apiClientMetaData']) && is_string($proc['apiClientMetaData'])) {
                        $result['processes'][$i]['apiClientMetaData'] = json_decode($proc['apiClientMetaData'], true) ?? [];
                    }
                }

                // Collect all ncFileId values and batch-check existence
                $fileExistsMap = [];
                foreach ($result['processes'] as $proc) {
                    $fileId = $proc['apiClientMetaData']['applicationMetaData']['ncFileId'] ?? null;
                    if ($fileId !== null && !isset($fileExistsMap[$fileId])) {
                        $fileExistsMap[$fileId] = !empty($userFolder->getById((int) $fileId));
                    }
                }

                // Set _ncFileExists on each process
                foreach ($result['processes'] as $i => $proc) {
                    $fileId = $proc['apiClientMetaData']['applicationMetaData']['ncFileId'] ?? null;
                    if ($fileId !== null) {
                        $result['processes'][$i]['apiClientMetaData']['applicationMetaData']['_ncFileExists'] = $fileExistsMap[$fileId];
                    }
                }
            }

            // Enrich with local DB data (finished PDF info)
            if (!empty($result['processes'])) {
                $localProcesses = $this->processMapper->findAll();
                $localByProcessId = [];
                foreach ($localProcesses as $lp) {
                    $localByProcessId[$lp->getProcessId()] = $lp;
                }

                foreach ($result['processes'] as $i => $proc) {
                    $docId = $proc['documentId'] ?? $proc['multiProcessKey'] ?? null;
                    $result['processes'][$i]['_canSave'] = false;
                    if ($docId === null || !isset($localByProcessId[$docId])) {
                        continue;
                    }
                    $localProc = $localByProcessId[$docId];
                    $locations = $user ? $this->transfers->locations($localProc, $user->getUID()) : [];
                    $result['processes'][$i]['_canSave'] = $user?->getUID() === $localProc->getUserId();
                    if (!empty($proc['multiProcessKey'])) {
                        $result['processes'][$i]['_documents'] = array_values($locations);
                        continue;
                    }
                    if (isset($locations[$docId])) {
                        foreach ($locations[$docId] as $key => $value) {
                            $result['processes'][$i]['_' . $key] = $value;
                        }
                        continue;
                    }
                }
            }

            return new JSONResponse($result);
        } catch (\Exception $e) {
            $this->logger->error('Failed to list processes', ['exception' => $e]);
            return SignApiService::apiErrorResponse($e, 'Failed to list processes');
        }
    }

    /**
     * Cancel a signing process.
     *
     * @NoAdminRequired
     */
    public function cancel(string $processId, string $reason = ''): JSONResponse {
        try {
            $this->signApiService->cancelProcess($processId, $reason);
            return new JSONResponse(['status' => 'ok']);
        } catch (\Exception $e) {
            $this->logger->error('Failed to cancel process', [
                'processId' => $processId,
                'exception' => $e,
            ]);
            return SignApiService::apiErrorResponse($e, 'Failed to cancel process');
        }
    }
}
