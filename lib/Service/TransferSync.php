<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 lambda9 GmbH <support@lambda9.de>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\IntegrationSignd\Service;

use OCA\IntegrationSignd\Db\Transfer;
use OCA\IntegrationSignd\Db\TransferMapper;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Lock\ILockingProvider;
use Psr\Log\LoggerInterface;

class TransferSync {
    private const PAGE_SIZE = 50;
    private const DEFAULTS = [
        'enabled' => false, 'interval' => 5, 'folder' => '',
        'includeRejected' => false, 'mode' => 'INDIVIDUAL', 'backfill' => false,
        'lastSuccess' => null, 'syncError' => null,
    ];

    public function __construct(
        private SignApiService $api,
        private TransferMapper $mapper,
        private TransferService $transfers,
        private ILockingProvider $locks,
        private ITimeFactory $time,
        private LoggerInterface $logger,
    ) {
    }

    private function source(): string {
        return hash('sha256', $this->api->getApiUrl() . "\n" . $this->api->getApiKey());
    }

    public function status(int $offset = 0): array {
        $state = $this->mapper->state() + self::DEFAULTS;
        if ($state['enabled'] && $state['source'] !== $this->source()) {
            $state['syncError'] = 'TRANSFER_SOURCE';
        }
        $pending = $this->mapper->countPending();
        // A successful retry can remove the last item on the current page.
        $lastPage = intdiv(max(0, $pending - 1), self::PAGE_SIZE);
        $offset = min($lastPage, intdiv(max(0, $offset), self::PAGE_SIZE)) * self::PAGE_SIZE;
        $items = $pending ? $this->mapper->pendingPage($offset, self::PAGE_SIZE) : [];
        return array_intersect_key($state, self::DEFAULTS) + [
            'pending' => $pending,
            'offset' => $offset,
            'limit' => self::PAGE_SIZE,
            'transfers' => array_map(static fn (Transfer $item) => [
                'documentId' => $item->getDocumentId(),
                'filename' => $item->getFilename(),
                'userId' => $item->getUserId(),
                'code' => $item->getErrorCode(),
                'attempts' => $item->getAttempts(),
                'nextTry' => $item->getNextTry() === Transfer::MANUAL_RETRY ? null : $item->getNextTry(),
            ], $items),
        ];
    }

    public function configure(bool $enabled, int $interval, string $folder, bool $includeRejected, string $mode, bool $backfill): void {
        $this->exclusive(function () use ($enabled, $interval, $folder, $includeRejected, $mode, $backfill) {
            $old = $this->mapper->state() + self::DEFAULTS;
            if (!$enabled) {
                $old['enabled'] = false;
                $old['backfill'] = $backfill;
                $old['syncError'] = null;
                $this->mapper->saveState($old);
                return;
            }
            if ($interval < 1 || $interval > 1440 || !TransferFiles::validFolder($folder)
                || !in_array($mode, ['INDIVIDUAL', 'COMPLETE'], true) || !$this->api->getApiKey()) {
                throw new \InvalidArgumentException('Invalid transfer settings');
            }
            $state = compact('enabled', 'interval', 'folder', 'includeRejected', 'mode', 'backfill')
                + ['source' => $this->source(), 'lastAttempt' => 0] + $old;
            if (!$old['enabled'] || $old['mode'] !== $mode || $old['includeRejected'] !== $includeRejected
                || $old['source'] !== $state['source']) {
                // Capture the boundary now, not at the first (possibly much later) cron run.
                $latest = $this->api->finishedDocuments($this->mapper->instance(), $includeRejected, $mode, 'LATEST');
                $state['cursor'] = $backfill ? null : $latest['nextCursor'];
                $state['lastSuccess'] = null;
                $state['syncError'] = null;
            } elseif ($backfill && !$old['backfill']) {
                // Opting in later rewinds the current selection only once.
                $state['cursor'] = null;
            }
            $this->mapper->saveState($state);
        });
    }

    public function run(bool $force = false): void {
        $this->exclusive(function () use ($force) {
            $state = $this->mapper->state() + self::DEFAULTS;
            $now = $this->time->getTime();
            if (!$state['enabled'] || $state['source'] !== $this->source()
                || (!$force && $now < $state['lastAttempt'] + $state['interval'] * 60)) {
                return;
            }
            $state['lastAttempt'] = $now;
            try {
                for ($pageNumber = 0; $pageNumber < 5; $pageNumber++) {
                    $page = $this->api->finishedDocuments($this->mapper->instance(), $state['includeRejected'], $state['mode'], $state['cursor']);
                    $items = array_map($this->fromDocument(...), $page['documents']);
                    $next = ['cursor' => $page['nextCursor'], 'lastSuccess' => $now, 'syncError' => null] + $state;
                    $this->mapper->savePage($items, $next);
                    $state = $next;
                    if (!$page['hasMore']) {
                        break;
                    }
                }
            } catch (\Exception $e) {
                // Keep the last committed cursor and still try previously queued PDFs.
                $state['syncError'] = TransferService::errorCode($e);
                $this->mapper->saveState($state);
                $this->logger->warning('Failed to sync finished documents', ['exception' => $e]);
            }
        });

        $state = $this->mapper->state();
        if (!empty($state['enabled']) && $state['source'] === $this->source()) {
            foreach ($this->mapper->due($this->time->getTime()) as $job) {
                try {
                    $this->transfers->automatic($job->getDocumentId());
                } catch (\Exception $e) {
                    $this->logger->warning('Unable to process queued PDF', ['exception' => $e]);
                }
            }
        }
    }

    public function retry(string $documentId): void {
        $state = $this->mapper->state();
        if (!empty($state['enabled']) && $state['source'] === $this->source()) {
            $this->transfers->automatic($documentId, true);
        }
    }

    private function fromDocument(mixed $item): Transfer {
        $metadata = $item['apiClientMetaData'] ?? [];
        $origin = $metadata['applicationMetaData'] ?? [];
        $id = $item['documentId'] ?? '';
        $process = $item['multiProcessKey'] ?? $id;
        $instance = $this->mapper->instance();
        if (!is_array($item) || !is_string($id) || !is_string($process) || !is_string($item['filename'] ?? '')
            || ($metadata['applicationName'] ?? '') !== 'nextcloud-signd'
            || ($origin['ncInstanceId'] ?? '') !== $instance
            || !is_bool($item['hasRejections'] ?? null)
            || !preg_match('/^[a-zA-Z0-9_-]{1,64}$/D', $id)
            || !preg_match('/^[a-zA-Z0-9_-]{1,64}$/D', $process)) {
            throw new \UnexpectedValueException('Unexpected document in synchronization page');
        }
        $uid = $origin['ncUserId'] ?? '';
        $filename = is_string($origin['ncFileName'] ?? null) ? $origin['ncFileName'] : ($item['filename'] ?? '');
        return Transfer::fromParams([
            'instanceId' => $instance, 'documentId' => $id, 'processId' => $process,
            'userId' => is_string($uid) && strlen($uid) <= 64 ? $uid : '',
            'fileId' => (int)filter_var($origin['ncFileId'] ?? null, FILTER_VALIDATE_INT),
            'filename' => mb_substr($filename, 0, 255),
            'automatic' => 1, 'rejected' => (int)$item['hasRejections'],
        ]);
    }

    private function exclusive(callable $action): void {
        $key = 'signd-sync-' . $this->mapper->instance();
        $this->locks->acquireLock($key, ILockingProvider::LOCK_EXCLUSIVE);
        try {
            $action();
        } finally {
            $this->locks->releaseLock($key, ILockingProvider::LOCK_EXCLUSIVE);
        }
    }
}
