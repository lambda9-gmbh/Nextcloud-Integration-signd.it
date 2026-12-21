<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 lambda9 GmbH <support@lambda9.de>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\IntegrationSignd\Tests\Unit\Service;

use OCA\IntegrationSignd\Db\Transfer;
use OCA\IntegrationSignd\Db\TransferMapper;
use OCA\IntegrationSignd\Service\SignApiService;
use OCA\IntegrationSignd\Service\TransferService;
use OCA\IntegrationSignd\Service\TransferSync;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Lock\ILockingProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class TransferSyncTest extends TestCase {
    private TransferSync $sync;
    private SignApiService $api;
    private TransferMapper $mapper;
    private TransferService $transfers;
    private array $state = [];
    private array $calls = [];
    private array $pages = [];
    private array $saved = [];

    protected function setUp(): void {
        $this->api = $this->createMock(SignApiService::class);
        $this->api->method('getApiKey')->willReturn('key');
        $this->api->method('finishedDocuments')->willReturnCallback(function (...$args) {
            $this->calls[] = $args;
            return array_shift($this->pages) ?? throw new \RuntimeException('Offline');
        });
        $this->mapper = $this->createMock(TransferMapper::class);
        $this->mapper->method('instance')->willReturn('cloud');
        $this->mapper->method('state')->willReturnCallback(fn () => $this->state);
        $this->mapper->method('saveState')->willReturnCallback(function ($state) {
            $this->state = $state;
        });
        $this->mapper->method('savePage')->willReturnCallback(function ($items, $state) {
            $this->saved[] = $items;
            $this->state = $state;
        });
        $this->transfers = $this->createMock(TransferService::class);
        $clock = $this->createStub(ITimeFactory::class);
        $clock->method('getTime')->willReturn(10000);
        $this->sync = new TransferSync($this->api, $this->mapper, $this->transfers,
            $this->createMock(ILockingProvider::class), $clock, $this->createMock(LoggerInterface::class));
    }

    private function document(string $id, bool $rejected, string $instance = 'cloud'): array {
        return [
            'documentId' => $id, 'multiProcessKey' => 'group', 'hasRejections' => $rejected,
            'apiClientMetaData' => [
                'applicationName' => 'nextcloud-signd',
                'applicationMetaData' => ['ncUserId' => 'alice', 'ncFileId' => '42', 'ncInstanceId' => $instance],
            ],
        ];
    }

    public function testDisabledAndUnsafeFallbackDoNotPoll(): void {
        $this->sync->run(true);
        self::assertFalse($this->sync->status()['enabled']);
        self::assertSame([], $this->calls);
        $this->expectException(\InvalidArgumentException::class);
        $this->sync->configure(true, 5, '../outside', false, 'INDIVIDUAL', false);
    }

    public function testStatusIncludesQueuedScheduledAndBlockedDocuments(): void {
        $this->mapper->method('countPending')->willReturn(3);
        $this->mapper->expects(self::once())->method('pendingPage')->with(0, 50)->willReturn([
            Transfer::fromParams([
                'documentId' => 'queued', 'filename' => 'Contract.pdf', 'userId' => 'alice',
                'reservedPath' => '/alice/files/private', 'checksum' => 'private',
            ]),
            Transfer::fromParams([
                'documentId' => 'scheduled', 'attempts' => 2, 'errorCode' => 'TRANSFER_WRITE', 'nextTry' => 10600,
            ]),
            Transfer::fromParams([
                'documentId' => 'blocked', 'attempts' => 1, 'errorCode' => 'TRANSFER_GONE', 'nextTry' => Transfer::MANUAL_RETRY,
            ]),
        ]);
        $status = $this->sync->status();
        self::assertSame(3, $status['pending']);
        self::assertSame([
            'documentId' => 'queued', 'filename' => 'Contract.pdf', 'userId' => 'alice',
            'code' => null, 'attempts' => 0, 'nextTry' => 0,
        ], $status['transfers'][0]);
        self::assertSame('TRANSFER_WRITE', $status['transfers'][1]['code']);
        self::assertSame(2, $status['transfers'][1]['attempts']);
        self::assertSame(10600, $status['transfers'][1]['nextTry']);
        self::assertNull($status['transfers'][2]['nextTry']);
    }

    public function testRetryProcessesOnlySelectedDocumentAndClampsEmptyLastPage(): void {
        $this->pages = [['nextCursor' => 'start']];
        $this->sync->configure(true, 5, 'Final', false, 'INDIVIDUAL', false);
        $this->mapper->method('countPending')->willReturn(51, 50, 0);
        $this->mapper->expects(self::exactly(2))->method('pendingPage')->willReturn([]);
        self::assertSame(50, $this->sync->status(50)['offset']);
        $this->transfers->expects(self::once())->method('automatic')->with('selected', true);
        $this->sync->retry('selected');
        self::assertSame(0, $this->sync->status(50)['offset']);
        self::assertSame([], $this->sync->status()['transfers']);
        self::assertCount(1, $this->calls);
    }

    public function testBoundaryPagingGroupAndInterval(): void {
        $this->pages = [
            ['nextCursor' => 'start'],
            ['documents' => [$this->document('a', true)], 'nextCursor' => 'one', 'hasMore' => true],
            ['documents' => [$this->document('b', false)], 'nextCursor' => 'two', 'hasMore' => false],
            ['nextCursor' => 'changed'],
        ];
        $this->sync->configure(true, 5, 'Final', true, 'COMPLETE', false);
        $this->sync->run();
        $this->sync->run();
        self::assertSame(['LATEST', 'start', 'one'], array_column($this->calls, 3));
        self::assertSame(['cloud', true, 'COMPLETE', 'start'], $this->calls[1]);
        self::assertSame('group', $this->saved[0][0]->getProcessId());
        self::assertSame(1, $this->saved[0][0]->getRejected());
        self::assertSame(42, $this->saved[0][0]->getFileId());
        self::assertSame('b', $this->saved[1][0]->getDocumentId());
        self::assertSame(10000, $this->sync->status()['lastSuccess']);
        $this->sync->configure(true, 10, 'Other', true, 'COMPLETE', false);
        self::assertSame('two', $this->state['cursor']);
        $this->sync->configure(true, 10, 'Other', false, 'COMPLETE', false);
        self::assertSame('changed', $this->state['cursor']);
        self::assertArrayNotHasKey('source', $this->sync->status());
    }

    public function testBackfillAndOutageResumeAtLastCommittedPage(): void {
        $this->pages = [
            ['nextCursor' => 'now'],
            ['documents' => [$this->document('a', false)], 'nextCursor' => 'one', 'hasMore' => true],
        ];
        $this->mapper->method('due')->willReturn([Transfer::fromParams(['documentId' => 'queued'])], []);
        $this->transfers->expects(self::once())->method('automatic')->with('queued');
        $this->sync->configure(true, 5, 'Final', false, 'INDIVIDUAL', true);
        $this->sync->run();
        self::assertNull($this->calls[1][3]);
        self::assertSame('one', $this->state['cursor']);
        self::assertSame('TRANSFER_FAILED', $this->sync->status()['syncError']);
        $this->pages[] = ['documents' => [], 'nextCursor' => 'end', 'hasMore' => false];
        $this->sync->run(true);
        self::assertSame('one', $this->calls[3][3]);
        self::assertNull($this->sync->status()['syncError']);
    }

    public function testOptingInLaterRewindsOnceAndKeepsSubsequentChecksIncremental(): void {
        $this->pages = [
            ['nextCursor' => 'start'],
            ['documents' => [$this->document('older', false)], 'nextCursor' => 'caught-up', 'hasMore' => false],
            ['documents' => [], 'nextCursor' => 'later', 'hasMore' => false],
        ];
        $this->sync->configure(true, 5, 'Final', false, 'INDIVIDUAL', false);
        unset($this->state['backfill']); // Existing settings from before the option was stored.
        self::assertFalse($this->sync->status()['backfill']);

        $this->sync->configure(true, 5, 'Final', false, 'INDIVIDUAL', true);
        self::assertTrue($this->sync->status()['backfill']);
        self::assertNull($this->state['cursor']);
        $this->sync->run();
        self::assertSame('older', $this->saved[0][0]->getDocumentId());

        $this->sync->configure(true, 10, 'Other', false, 'INDIVIDUAL', true);
        self::assertSame('caught-up', $this->state['cursor']);
        $this->sync->run(true);
        self::assertSame(['LATEST', null, 'caught-up'], array_column($this->calls, 3));
        self::assertTrue($this->sync->status()['backfill']);

        $this->sync->configure(true, 10, 'Other', false, 'INDIVIDUAL', false);
        self::assertFalse($this->sync->status()['backfill']);
        self::assertSame('later', $this->state['cursor']);
    }

    public function testBackfillPreferenceAppliesToNewFiltersAndSurvivesPausing(): void {
        $this->pages = [
            ['nextCursor' => 'start'],
            ['documents' => [], 'nextCursor' => 'caught-up', 'hasMore' => false],
            ['nextCursor' => 'filtered'],
            ['nextCursor' => 'resumed'],
        ];
        $this->sync->configure(true, 5, 'Final', false, 'INDIVIDUAL', true);
        $this->sync->run();
        $this->sync->configure(true, 5, 'Final', true, 'COMPLETE', true);
        self::assertSame(['cloud', true, 'COMPLETE', 'LATEST'], $this->calls[2]);
        self::assertNull($this->state['cursor']);
        $this->sync->configure(false, 5, 'Final', true, 'COMPLETE', true);
        self::assertTrue($this->sync->status()['backfill']);
        $this->sync->configure(true, 5, 'Final', true, 'COMPLETE', true);
        self::assertNull($this->state['cursor']);
        self::assertTrue($this->sync->status()['backfill']);
    }

    public function testForeignInstanceCannotAdvanceCursor(): void {
        $this->pages = [
            ['nextCursor' => 'start'],
            ['documents' => [$this->document('a', false, 'other')], 'nextCursor' => 'unsafe', 'hasMore' => false],
        ];
        $this->sync->configure(true, 5, 'Final', false, 'INDIVIDUAL', false);
        $this->sync->run();
        self::assertSame([], $this->saved);
        self::assertSame('start', $this->state['cursor']);
        self::assertSame('TRANSFER_FAILED', $this->sync->status()['syncError']);
    }
}
