<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 lambda9 GmbH <support@lambda9.de>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\IntegrationSignd\Db;

use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IConfig;
use OCP\IDBConnection;

/** @extends QBMapper<Transfer> */
class TransferMapper extends QBMapper {
    public function __construct(IDBConnection $db, private IConfig $config) {
        parent::__construct($db, 'signd_transfers', Transfer::class);
    }

    public function instance(): string {
        $id = (string)$this->config->getSystemValue('instanceid', '');
        if ($id === '') {
            throw new \RuntimeException('Missing Nextcloud instance ID');
        }
        return $id;
    }

    private function query(string $table = 'signd_transfers'): IQueryBuilder {
        $qb = $this->db->getQueryBuilder();
        return $qb->select('*')->from($table)
            ->where($qb->expr()->eq('instance_id', $qb->createNamedParameter($this->instance())));
    }

    public function state(): array {
        $result = $this->query('signd_sync')->executeQuery();
        $row = $result->fetch();
        $result->closeCursor();
        return $row ? json_decode($row['settings'], true, flags: JSON_THROW_ON_ERROR) : [];
    }

    public function saveState(array $state): void {
        // Writers hold the instance lock. Avoid insert-on-conflict exceptions inside a PG transaction.
        $qb = $this->db->getQueryBuilder();
        $id = $qb->createNamedParameter($this->instance());
        $json = $qb->createNamedParameter(json_encode($state, JSON_THROW_ON_ERROR));
        if ($this->state()) {
            $qb->update('signd_sync')->set('settings', $json)->where($qb->expr()->eq('instance_id', $id));
        } else {
            $qb->insert('signd_sync')->values(['instance_id' => $id, 'settings' => $json]);
        }
        $qb->executeStatement();
    }

    public function findDocument(string $documentId): ?Transfer {
        $qb = $this->query();
        $qb->andWhere($qb->expr()->eq('document_id', $qb->createNamedParameter($documentId)));
        return $this->findEntities($qb)[0] ?? null;
    }

    /** @return Transfer[] */
    public function forProcess(string $processId): array {
        $qb = $this->query();
        $qb->andWhere($qb->expr()->eq('process_id', $qb->createNamedParameter($processId)));
        return $this->findEntities($qb);
    }

    private function pending(): IQueryBuilder {
        $qb = $this->query();
        return $qb->andWhere($qb->expr()->eq('automatic', $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->isNull('saved_path'));
    }

    /** @return Transfer[] */
    public function due(int $now): array {
        $qb = $this->pending();
        $qb->andWhere($qb->expr()->lte('next_try', $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT)))
            ->orderBy('next_try', 'ASC')->addOrderBy('id', 'ASC')->setMaxResults(25);
        return $this->findEntities($qb);
    }

    public function summary(int $offset = 0): array {
        $qb = $this->pending();
        $qb->select($qb->func()->count('id'));
        $count = (int)$qb->executeQuery()->fetchOne();
        $qb = $this->pending();
        $qb->andWhere($qb->expr()->isNotNull('error_code'))->orderBy('id', 'ASC')
            ->setFirstResult(max(0, $offset))->setMaxResults(51);
        $failed = $this->findEntities($qb);
        $errors = [];
        foreach (array_slice($failed, 0, 50) as $transfer) {
            $errors[] = ['documentId' => $transfer->getDocumentId(), 'code' => $transfer->getErrorCode(),
                'attempts' => $transfer->getAttempts()];
        }
        return ['pending' => $count, 'errors' => $errors, 'moreErrors' => count($failed) > 50];
    }

    /** Each cursor is durable only together with every job on its page. */
    public function savePage(array $items, array $state): void {
        $this->db->beginTransaction();
        try {
            foreach ($items as $item) {
                $existing = $this->findDocument($item->getDocumentId());
                if (!$existing) {
                    $this->insert($item);
                } elseif (!$existing->getAutomatic() && !$existing->getSavedPath()) {
                    $existing->setAutomatic(1);
                    $this->update($existing);
                }
            }
            $this->saveState($state);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }
}
