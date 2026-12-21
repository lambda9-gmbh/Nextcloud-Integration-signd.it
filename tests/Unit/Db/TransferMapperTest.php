<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 lambda9 GmbH <support@lambda9.de>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\IntegrationSignd\Tests\Unit\Db;

use OCA\IntegrationSignd\Db\Transfer;
use OCA\IntegrationSignd\Db\TransferMapper;
use OCP\IConfig;
use OCP\IDBConnection;
use PHPUnit\Framework\TestCase;

class TransferMapperTest extends TestCase {
    private IDBConnection $db;
    private TransferMapper $mapper;

    protected function setUp(): void {
        $this->db = $this->createMock(IDBConnection::class);
        $this->mapper = $this->getMockBuilder(TransferMapper::class)
            ->setConstructorArgs([$this->db, $this->createStub(IConfig::class)])
            ->onlyMethods(['findDocument', 'insert', 'update', 'saveState'])->getMock();
    }

    public function testPageAdoptsPendingManualJobAndSkipsSavedAndDuplicateDocuments(): void {
        $this->db->expects(self::once())->method('beginTransaction');
        $this->db->expects(self::once())->method('commit');
        $saved = Transfer::fromParams(['documentId' => 'saved', 'savedPath' => '/alice/files/final.pdf']);
        $pending = Transfer::fromParams(['documentId' => 'pending']);
        $new = Transfer::fromParams(['documentId' => 'new', 'automatic' => 1]);
        $this->mapper->method('findDocument')->willReturn($saved, $pending, null, $new);
        $this->mapper->expects(self::once())->method('insert')->with($new)->willReturn($new);
        $this->mapper->expects(self::once())->method('update')->with($pending)->willReturn($pending);
        $this->mapper->expects(self::once())->method('saveState')->with(['cursor' => 'next']);
        $this->mapper->savePage([$saved, $pending, $new, $new], ['cursor' => 'next']);
        self::assertSame(1, $pending->getAutomatic());
    }

    public function testFailureWritingCursorRollsBackJobs(): void {
        $this->db->expects(self::once())->method('beginTransaction');
        $this->db->expects(self::never())->method('commit');
        $this->db->expects(self::once())->method('rollBack');
        $new = Transfer::fromParams(['documentId' => 'a']);
        $this->mapper->expects(self::once())->method('insert')->with($new)->willReturn($new);
        $this->mapper->method('saveState')->willThrowException(new \RuntimeException('write failed'));
        $this->expectException(\RuntimeException::class);
        $this->mapper->savePage([$new], ['cursor' => 'next']);
    }
}
