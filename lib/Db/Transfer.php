<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 lambda9 GmbH <support@lambda9.de>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\IntegrationSignd\Db;

use OCP\AppFramework\Db\Entity;

/**
 * @method string getInstanceId()
 * @method void setInstanceId(string $instanceId)
 * @method string getDocumentId()
 * @method void setDocumentId(string $documentId)
 * @method string getProcessId()
 * @method void setProcessId(string $processId)
 * @method string getUserId()
 * @method void setUserId(string $userId)
 * @method int getFileId()
 * @method void setFileId(int $fileId)
 * @method string|null getFilename()
 * @method void setFilename(?string $filename)
 * @method int getAutomatic()
 * @method void setAutomatic(int $automatic)
 * @method int getRejected()
 * @method void setRejected(int $rejected)
 * @method int getAttempts()
 * @method void setAttempts(int $attempts)
 * @method int getNextTry()
 * @method void setNextTry(int $nextTry)
 * @method string|null getErrorCode()
 * @method void setErrorCode(?string $errorCode)
 * @method string|null getReservedPath()
 * @method void setReservedPath(?string $reservedPath)
 * @method string|null getChecksum()
 * @method void setChecksum(?string $checksum)
 * @method int|null getSavedId()
 * @method void setSavedId(?int $savedId)
 * @method string|null getSavedPath()
 * @method void setSavedPath(?string $savedPath)
 */
class Transfer extends Entity {
    public const MANUAL_RETRY = 2147483647;

    protected string $instanceId = '';
    protected string $documentId = '';
    protected string $processId = '';
    protected string $userId = '';
    protected int $fileId = 0;
    protected ?string $filename = null;
    protected int $automatic = 0;
    protected int $rejected = 0;
    protected int $attempts = 0;
    protected int $nextTry = 0;
    protected ?string $errorCode = null;
    protected ?string $reservedPath = null;
    protected ?string $checksum = null;
    protected ?int $savedId = null;
    protected ?string $savedPath = null;

    public function __construct() {
        foreach (['fileId', 'automatic', 'rejected', 'attempts', 'nextTry', 'savedId'] as $field) {
            $this->addType($field, 'integer');
        }
    }
}
