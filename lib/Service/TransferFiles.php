<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 lambda9 GmbH <support@lambda9.de>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\IntegrationSignd\Service;

use OCA\IntegrationSignd\Db\Process;
use OCA\IntegrationSignd\Db\Transfer;
use OCA\IntegrationSignd\Db\TransferMapper;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\IUserManager;
use OCP\Lock\ILockingProvider;
use Psr\Log\LoggerInterface;

class TransferFiles {
    public function __construct(
        private IRootFolder $root,
        private IUserManager $users,
        private TransferMapper $transfers,
        private ILockingProvider $locks,
        private LoggerInterface $logger,
    ) {
    }

    public static function validFolder(string $path): bool {
        if (trim($path) === '' || strlen($path) > 1024 || preg_match('/[\\\\\x00-\x1f]/', $path)) {
            return false;
        }
        foreach (explode('/', $path) as $part) {
            if (strlen($part) > 255 || trim($part) === '' || trim($part) !== $part || $part === '.' || $part === '..') {
                return false;
            }
        }
        return true;
    }

    public function home(string $uid): Folder {
        $user = $this->users->get($uid);
        if (!$user || !$user->isEnabled() || $user->getUID() !== $uid) {
            throw new \DomainException('TRANSFER_OWNER');
        }
        return $this->root->getUserFolder($uid);
    }

    public function destination(Folder $home, Process $process, string $fallback): Folder {
        $files = array_values($home->getById($process->getFileId()));
        $target = null;
        if (count($files) === 1 && $files[0] instanceof File && $files[0]->isReadable()) {
            $target = $files[0]->getParent();
        } elseif (!$files && $process->getFolderId()) {
            $folders = array_values($home->getById($process->getFolderId()));
            if (count($folders) === 1) {
                $target = $folders[0];
            }
        }
        if ($target instanceof Folder && $target->isCreatable()) {
            return $target;
        }

        $this->logger->warning('Using fallback for {process}: {reason}', [
            'process' => $process->getProcessId(),
            'reason' => $target ? 'not writable' : 'missing or ambiguous source',
        ]);
        if (!self::validFolder($fallback)) {
            throw new NotPermittedException();
        }
        $folder = $home;
        foreach (explode('/', $fallback) as $part) {
            $folder = $folder->nodeExists($part) ? $folder->get($part) : $folder->newFolder($part);
            if (!$folder instanceof Folder) {
                throw new NotPermittedException();
            }
        }
        if (!$folder->isCreatable()) {
            throw new NotPermittedException();
        }
        return $folder;
    }

    public function existing(Folder $home, ?int $id, ?string $path): ?File {
        if ($id) {
            $matches = array_values($home->getById($id));
            $node = count($matches) === 1 ? $matches[0] : null;
        } else {
            $relative = $path ? $home->getRelativePath($path) : null;
            if (!$relative) {
                return null;
            }
            try {
                $node = $home->get($relative);
            } catch (NotFoundException) {
                return null;
            }
        }
        return $node instanceof File && $node->isReadable() ? $node : null;
    }

    public function recover(Folder $home, Transfer $transfer): ?File {
        if (!$transfer->getReservedPath() || !$transfer->getChecksum()) {
            return null;
        }
        $file = $this->existing($home, null, $transfer->getReservedPath());
        return $file && hash_equals($transfer->getChecksum(), hash('sha256', $file->getContent())) ? $file : null;
    }

    public function save(Folder $home, Process $process, Transfer $transfer, string $pdf, string $fallback): File {
        $folder = $this->destination($home, $process, $fallback);
        $name = $process->getOriginalName() ?: $transfer->getFilename();
        $stem = pathinfo(str_replace('\\', '/', (string)$name), PATHINFO_FILENAME);
        $stem = trim(preg_replace('/[\x00-\x1f:*?"<>|]/', '_', $stem), '. ') ?: $transfer->getDocumentId();
        $stem = mb_strcut($stem, 0, 210, 'UTF-8') . ($transfer->getRejected() ? '_rejected' : '_signed');
        if ($transfer->getProcessId() !== $transfer->getDocumentId()) {
            $stem .= '_' . substr($transfer->getDocumentId(), 0, 8);
        }

        $lock = 'signd-folder-' . $folder->getId();
        $this->locks->acquireLock($lock, ILockingProvider::LOCK_EXCLUSIVE);
        try {
            $filename = $stem . '.pdf';
            for ($n = 1; $folder->nodeExists($filename); $n++) {
                $filename = $stem . '_' . $n . '.pdf';
            }
            // Persist the intended path before writing. A retry can verify an interrupted write.
            $transfer->setReservedPath($folder->getPath() . '/' . $filename);
            $transfer->setChecksum(hash('sha256', $pdf));
            $this->transfers->update($transfer);
            // Another client may have created a file while we persisted the reservation.
            if ($folder->nodeExists($filename)) {
                throw new \OCP\Files\AlreadyExistsException();
            }
            return $folder->newFile($filename, $pdf);
        } finally {
            $this->locks->releaseLock($lock, ILockingProvider::LOCK_EXCLUSIVE);
        }
    }
}
