<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 lambda9 GmbH <support@lambda9.de>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\IntegrationSignd\Controller;

use OCA\IntegrationSignd\AppInfo\Application;
use OCA\IntegrationSignd\Service\TransferSync;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/** Admin-only settings and queue operations. */
class TransferController extends Controller {
    public function __construct(IRequest $request, private TransferSync $sync) {
        parent::__construct(Application::APP_ID, $request);
    }

    public function status(int $offset = 0): JSONResponse {
        return new JSONResponse($this->sync->status($offset));
    }

    public function save(bool $enabled, int $interval, string $folder, bool $includeRejected, string $mode, bool $backfill = false): JSONResponse {
        try {
            $this->sync->configure($enabled, $interval, $folder, $includeRejected, $mode, $backfill);
            return $this->status();
        } catch (\InvalidArgumentException) {
            return new JSONResponse(['errorCode' => 'TRANSFER_SETTINGS'], 400);
        } catch (\Exception) {
            return new JSONResponse(['errorCode' => 'TRANSFER_FAILED'], 502);
        }
    }

    public function retry(string $documentId = '', int $offset = 0): JSONResponse {
        if ($documentId === '') {
            $this->sync->run(true);
        } else {
            $this->sync->retry($documentId);
        }
        return $this->status($offset);
    }
}
