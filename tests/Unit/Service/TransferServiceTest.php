<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 lambda9 GmbH <support@lambda9.de>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\IntegrationSignd\Tests\Unit\Service;

use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use OCA\IntegrationSignd\Db\Process;
use OCA\IntegrationSignd\Db\ProcessMapper;
use OCA\IntegrationSignd\Db\Transfer;
use OCA\IntegrationSignd\Db\TransferMapper;
use OCA\IntegrationSignd\Service\SignApiService;
use OCA\IntegrationSignd\Service\TransferFiles;
use OCA\IntegrationSignd\Service\TransferService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\NotPermittedException;
use OCP\Lock\ILockingProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class TransferServiceTest extends TestCase {
    private SignApiService $api;
    private TransferMapper $mapper;
    private TransferFiles $files;
    private TransferService $service;
    private ?Transfer $job;
    private Process $process;

    protected function setUp(): void {
        $this->api = $this->createMock(SignApiService::class);
        $this->mapper = $this->createMock(TransferMapper::class);
        $this->files = $this->createMock(TransferFiles::class);
        $this->files->method('home')->willReturn($this->createStub(Folder::class));
        $this->job = Transfer::fromParams([
            'userId' => 'alice', 'processId' => 'group', 'documentId' => 'child', 'fileId' => 42, 'automatic' => 1,
        ]);
        $this->process = Process::fromParams(['userId' => 'alice', 'processId' => 'group', 'fileId' => 42]);
        $this->mapper->method('findDocument')->willReturnCallback(fn () => $this->job);
        $this->mapper->method('update')->willReturnArgument(0);
        $this->mapper->method('state')->willReturn(['folder' => 'Final']);
        $processes = $this->createMock(ProcessMapper::class);
        $processes->method('findByProcessId')->with('group')->willReturn($this->process);
        $clock = $this->createStub(ITimeFactory::class);
        $clock->method('getTime')->willReturn(1000);
        $this->service = new TransferService($this->api, $this->mapper, $processes, $this->files,
            $this->createMock(ILockingProvider::class), $clock, $this->createMock(LoggerInterface::class));
    }

    private function pdf(): File {
        $pdf = $this->createStub(File::class);
        $pdf->method('getId')->willReturn(17);
        $pdf->method('getPath')->willReturn('/alice/files/Final/Result.pdf');
        return $pdf;
    }

    public function testAutomaticThenManualDoesNotDuplicate(): void {
        $file = $this->pdf();
        $this->files->method('recover')->willReturn(null);
        $this->api->expects(self::once())->method('getFinishedPdf')->with('child')->willReturn('%PDF-data');
        $this->files->expects(self::once())->method('save')
            ->with(self::anything(), $this->process, $this->job, '%PDF-data', 'Final')->willReturn($file);
        $this->files->method('existing')->willReturn($file);
        $this->service->automatic('child');
        $this->service->automatic('child', true);
        self::assertSame(17, $this->service->manual('child', 'alice')['fileId']);
        self::assertNull($this->process->getFinishedPdfPath());
    }

    public function testManualGroupDownloadResolvesChildAndRejectionFromServer(): void {
        $this->job = null;
        $this->api->method('getMeta')->willReturn(['processes' => [
            ['documentId' => 'other'],
            ['documentId' => 'child', 'multiProcessKey' => 'group', 'signersRejected' => [['id' => 1]]],
        ]]);
        $this->mapper->expects(self::once())->method('insert')->willReturnCallback(function ($item) {
            $this->job = $item;
            return $item;
        });
        $this->api->expects(self::once())->method('getFinishedPdf')->with('child')->willReturn('%PDF-data');
        $this->files->method('save')->willReturn($this->pdf());
        self::assertSame(17, $this->service->manual('child', 'alice')['fileId']);
        self::assertSame(1, $this->job->getRejected());
        self::assertSame('group', $this->job->getProcessId());
    }

    public function testRecoveredWriteAndDeletedResultAreNotFetchedAgain(): void {
        $this->api->expects(self::never())->method('getFinishedPdf');
        $this->files->expects(self::once())->method('recover')->willReturn($this->pdf());
        $this->service->automatic('child');
        self::assertSame(17, $this->job->getSavedId());
        $this->files->method('existing')->willReturn(null);
        $this->mapper->method('forProcess')->willReturn([$this->job]);
        self::assertTrue($this->service->locations($this->process, 'alice')['child']['finishedPdfDeleted']);
        self::assertSame([], $this->service->locations($this->process, 'bob'));
        $this->service->automatic('child', true);
    }

    public function testMissingLegacyFileRemainsDeletedUntilExplicitRequest(): void {
        $this->job->setDocumentId('group');
        $this->process->setFinishedPdfPath('/alice/files/old.pdf');
        $this->files->method('existing')->willReturn(null);
        $this->api->expects(self::once())->method('getFinishedPdf')->willReturn('%PDF-data');
        $this->files->method('save')->willReturn($this->pdf());
        $this->service->automatic('group');
        self::assertSame('/alice/files/old.pdf', $this->job->getSavedPath());
        self::assertSame(17, $this->service->manual('group', 'alice')['fileId']);
    }

    public function testWrongOwnerCannotSave(): void {
        $this->api->expects(self::never())->method('getFinishedPdf');
        $this->expectException(\DomainException::class);
        $this->service->manual('child', 'bob');
    }

    public function testWrongFileIdIsBlockedWithoutDownload(): void {
        $this->job->setFileId(99);
        $this->api->expects(self::never())->method('getFinishedPdf');
        $this->service->automatic('child');
        self::assertSame('TRANSFER_OWNER', $this->job->getErrorCode());
        self::assertSame(Transfer::MANUAL_RETRY, $this->job->getNextTry());
    }

    public function testBackoffAndForcedRetry(): void {
        $this->api->expects(self::exactly(3))->method('getFinishedPdf')->willReturn('%PDF-data');
        $this->files->method('save')->willReturnCallback(function () {
            if ($this->job->getAttempts() < 2) {
                throw new NotPermittedException();
            }
            return $this->pdf();
        });
        $this->service->automatic('child');
        self::assertSame('TRANSFER_WRITE', $this->job->getErrorCode());
        self::assertSame(1300, $this->job->getNextTry());
        $this->service->automatic('child');
        self::assertSame(1, $this->job->getAttempts());
        $this->service->automatic('child', true);
        self::assertSame(1600, $this->job->getNextTry());
        $this->service->automatic('child', true);
        self::assertNull($this->job->getErrorCode());
        self::assertSame(17, $this->job->getSavedId());
    }

    public function testUnavailablePdfIsReported(): void {
        $this->api->method('getFinishedPdf')->willThrowException(
            new ClientException('Gone', new Request('GET', '/finished'), new Response(410))
        );
        $this->service->automatic('child');
        self::assertSame('TRANSFER_GONE', $this->job->getErrorCode());
    }

    public function testInsufficientSpaceHasItsOwnErrorCode(): void {
        self::assertSame('TRANSFER_SPACE', TransferService::errorCode(new \OCP\Files\NotEnoughSpaceException()));
    }
}
