<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 lambda9 GmbH <support@lambda9.de>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\IntegrationSignd\Service;

use GuzzleHttp\Exception\ClientException;
use OCA\IntegrationSignd\Db\Process;
use OCA\IntegrationSignd\Db\ProcessMapper;
use OCA\IntegrationSignd\Db\Transfer;
use OCA\IntegrationSignd\Db\TransferMapper;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\File;
use OCP\Files\NotPermittedException;
use OCP\Lock\ILockingProvider;
use Psr\Log\LoggerInterface;

class TransferService {
    public function __construct(
        private SignApiService $api,
        private TransferMapper $transfers,
        private ProcessMapper $processes,
        private TransferFiles $files,
        private ILockingProvider $locks,
        private ITimeFactory $time,
        private LoggerInterface $logger,
    ) {
    }

    /** The caller supplies only the document ID. Resolve group, outcome and owner server-side. */
    public function manual(string $id, string $uid): array {
        return $this->locked($id, function () use ($id, $uid) {
            $transfer = $this->transfers->findDocument($id);
            if (!$transfer) {
                $meta = $this->api->getMeta($id);
                $document = null;
                foreach ($meta['processes'] ?? [] as $item) {
                    if (($item['documentId'] ?? null) === $id && empty($item['cancelled'])) {
                        $document = $item;
                        break;
                    }
                }
                if (!$document) {
                    throw new DoesNotExistException('Unknown document');
                }
                $process = $this->processes->findByProcessId($document['multiProcessKey'] ?? $id);
                if ($process->getUserId() !== $uid) {
                    throw new \DomainException('TRANSFER_OWNER');
                }
                $metadata = $document['apiClientMetaData'] ?? [];
                if (is_string($metadata)) {
                    $metadata = json_decode($metadata, true);
                }
                $originalName = $metadata['applicationMetaData']['ncFileName'] ?? $document['filename'] ?? null;
                $transfer = Transfer::fromParams([
                    'instanceId' => $this->transfers->instance(),
                    'documentId' => $id,
                    'processId' => $process->getProcessId(),
                    'userId' => $uid,
                    'fileId' => $process->getFileId(),
                    'filename' => is_string($originalName) ? mb_substr($originalName, 0, 255) : null,
                    'rejected' => (int)!empty($document['signersRejected']),
                ]);
                $this->transfers->insert($transfer);
            }
            if ($uid !== $transfer->getUserId()) {
                throw new \DomainException('TRANSFER_OWNER');
            }
            return $this->store($transfer, true);
        });
    }

    public function automatic(string $id, bool $retry = false): void {
        $this->locked($id, function () use ($id, $retry) {
            $transfer = $this->transfers->findDocument($id);
            if (!$transfer || !$transfer->getAutomatic() || $transfer->getSavedPath()
                || (!$retry && $transfer->getNextTry() > $this->time->getTime())) {
                return;
            }
            try {
                $this->store($transfer, false);
            } catch (\Exception $e) {
                $code = self::errorCode($e);
                $attempts = $transfer->getAttempts() + 1;
                $blocked = in_array($code, ['TRANSFER_OWNER', 'TRANSFER_GONE', 'SIGND_UNAUTHORIZED'], true);
                $transfer->setErrorCode($code);
                $transfer->setAttempts($attempts);
                $transfer->setNextTry($blocked ? Transfer::MANUAL_RETRY : $this->time->getTime() + min(86400, 300 * 2 ** min(9, $attempts - 1)));
                $this->transfers->update($transfer);
                $this->logger->warning('Transfer {id} failed: {code}', ['id' => $id, 'code' => $code]);
            }
        });
    }

    public static function errorCode(\Exception $e): string {
        if ($e instanceof ClientException) {
            return match ($e->getResponse()->getStatusCode()) {
                401, 403 => 'SIGND_UNAUTHORIZED',
                404, 410 => 'TRANSFER_GONE',
                423 => 'PDF_NOT_READY',
                default => 'TRANSFER_FAILED',
            };
        }
        return match (true) {
            $e instanceof DoesNotExistException, $e instanceof \DomainException => 'TRANSFER_OWNER',
            $e instanceof NotPermittedException => 'TRANSFER_WRITE',
            $e instanceof \OCP\Files\NotEnoughSpaceException => 'TRANSFER_SPACE',
            default => 'TRANSFER_FAILED',
        };
    }

    private function locked(string $id, callable $action): mixed {
        if (!preg_match('/^[a-zA-Z0-9_-]{1,64}$/D', $id)) {
            throw new DoesNotExistException('Invalid document ID');
        }
        $key = 'signd-doc-' . $id;
        $this->locks->acquireLock($key, ILockingProvider::LOCK_EXCLUSIVE);
        try {
            return $action();
        } finally {
            $this->locks->releaseLock($key, ILockingProvider::LOCK_EXCLUSIVE);
        }
    }

    private function store(Transfer $transfer, bool $manual): array {
        $process = $this->processes->findByProcessId($transfer->getProcessId());
        $uid = $transfer->getUserId();
        if ($uid === '' || $process->getUserId() !== $uid || $process->getFileId() !== $transfer->getFileId()) {
            throw new \DomainException('TRANSFER_OWNER');
        }
        $home = $this->files->home($uid);
        $single = $transfer->getProcessId() === $transfer->getDocumentId();
        $previous = $transfer->getSavedPath() ?: ($single ? $process->getFinishedPdfPath() : null);
        if ($previous) {
            $existing = $this->files->existing($home, $transfer->getSavedId(), $previous);
            if ($existing || !$manual) {
                // A missing legacy download is still a completed transfer.
                $transfer->setSavedPath($existing?->getPath() ?? $previous);
                $transfer->setSavedId($existing?->getId());
                $transfer->setErrorCode(null);
                $this->transfers->update($transfer);
                return ['path' => $transfer->getSavedPath(), 'fileId' => $transfer->getSavedId()];
            }
        }

        $file = $this->files->recover($home, $transfer);
        if (!$file) {
            $pdf = $this->api->getFinishedPdf($transfer->getDocumentId());
            if (!str_starts_with($pdf, '%PDF-')) {
                throw new \UnexpectedValueException('Invalid PDF response');
            }
            $folder = $this->transfers->state()['folder'] ?? '';
            $file = $this->files->save($home, $process, $transfer, $pdf, $folder ?: 'signd.it');
        }
        $transfer->setSavedId($file->getId());
        $transfer->setSavedPath($file->getPath());
        $transfer->setReservedPath(null);
        $transfer->setChecksum(null);
        $transfer->setErrorCode(null);
        $this->transfers->update($transfer);
        return [
            'path' => $file->getPath(), 'name' => $file->getName(), 'fileId' => $file->getId(),
            'size' => $file->getSize(), 'mtime' => $file->getMTime(), 'owner' => $uid,
        ];
    }

    /** Resolve saved IDs in the viewer's namespace, including files moved since transfer. */
    public function locations(Process $process, string $viewer): array {
        $locations = [];
        $jobs = $this->transfers->forProcess($process->getProcessId());
        if (!$jobs && $process->getFinishedPdfPath() && $viewer === $process->getUserId()) {
            // Downloads before 2.3 had a path but no file ID.
            $jobs[] = Transfer::fromParams([
                'documentId' => $process->getProcessId(), 'userId' => $viewer,
                'savedPath' => $process->getFinishedPdfPath(),
            ]);
        }
        $home = null;
        foreach ($jobs as $job) {
            if (!$job->getSavedPath()) {
                continue;
            }
            $home ??= $this->files->home($viewer);
            $file = $this->files->existing($home, $job->getSavedId(), $job->getSavedPath());
            if ($file || $viewer === $job->getUserId()) {
                $locations[$job->getDocumentId()] = [
                    'documentId' => $job->getDocumentId(),
                    'finishedPdfPath' => $file?->getPath(),
                    'finishedPdfFileId' => $file?->getId(),
                    'finishedPdfDeleted' => !$file,
                ];
            }
        }
        return $locations;
    }
}
