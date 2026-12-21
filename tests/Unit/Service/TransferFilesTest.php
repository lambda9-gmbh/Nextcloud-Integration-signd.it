<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 lambda9 GmbH <support@lambda9.de>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\IntegrationSignd\Tests\Unit\Service;

use OCA\IntegrationSignd\Db\Process;
use OCA\IntegrationSignd\Db\Transfer;
use OCA\IntegrationSignd\Db\TransferMapper;
use OCA\IntegrationSignd\Service\TransferFiles;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\NotPermittedException;
use OCP\IUserManager;
use OCP\Lock\ILockingProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class TransferFilesTest extends TestCase {
    private TransferFiles $files;
    private Process $process;
    private Folder $home;
    private TransferMapper $mapper;

    protected function setUp(): void {
        $this->mapper = $this->createMock(TransferMapper::class);
        $this->files = new TransferFiles(
            $this->createMock(IRootFolder::class), $this->createMock(IUserManager::class),
            $this->mapper, $this->createMock(ILockingProvider::class), $this->createMock(LoggerInterface::class)
        );
        $this->process = Process::fromParams([
            'fileId' => 11, 'folderId' => 12, 'originalName' => 'Contract.pdf', 'processId' => 'group',
        ]);
        $this->home = $this->createMock(Folder::class);
    }

    public static function placements(): array {
        return [
            'unchanged' => ['original', true, 'original'],
            'moved' => ['current', true, 'current'],
            'moved and original directory deleted' => ['current', false, 'current'],
            'deleted source' => [null, true, 'original'],
            'both deleted' => [null, false, 'fallback'],
            'ambiguous source' => ['multiple', true, 'fallback'],
            'read-only target' => ['read-only', true, 'fallback'],
        ];
    }

    #[DataProvider('placements')]
    public function testDestination(?string $location, bool $originalExists, string $expected): void {
        $folders = [];
        foreach (['original', 'current', 'fallback', 'read-only'] as $name) {
            $folders[$name] = $this->createMock(Folder::class);
            $folders[$name]->method('isCreatable')->willReturn($name !== 'read-only');
        }
        $file = $this->createMock(File::class);
        $file->method('isReadable')->willReturn(true);
        $file->method('getParent')->willReturn($folders[$location ?? 'original'] ?? $folders['original']);
        $matches = match ($location) {
            null => [], 'multiple' => [$file, $file], default => [$file],
        };
        $this->home->method('getById')->willReturnMap([
            [11, $matches], [12, $originalExists ? [$folders['original']] : []],
        ]);
        $this->home->expects($expected === 'fallback' ? self::once() : self::never())
            ->method('newFolder')->with('Fallback')->willReturn($folders['fallback']);
        self::assertSame($folders[$expected], $this->files->destination($this->home, $this->process, 'Fallback'));
    }

    public function testCannotUseHomeOrLeavePersonalFiles(): void {
        foreach (['', '.', '..', '/shared', 'dir/../x', 'dir//test', 'dir\\test', 'a/ ', "dir\0"] as $path) {
            self::assertFalse(TransferFiles::validFolder($path));
        }
        self::assertTrue(TransferFiles::validFolder('Contracts/Finished'));
        $this->home->method('getById')->willReturn([]);
        $this->expectException(NotPermittedException::class);
        $this->files->destination($this->home, $this->process, '');
    }

    public function testGroupCollisionReservationAndRecovery(): void {
        $item = Transfer::fromParams(['processId' => 'group', 'documentId' => '123456789', 'rejected' => 1]);
        $folder = $this->createMock(Folder::class);
        $folder->method('getPath')->willReturn('/alice/files/Current');
        $folder->method('isCreatable')->willReturn(true);
        $folder->method('nodeExists')->willReturnCallback(fn ($name) => $name === 'Contract_rejected_12345678.pdf');
        $this->home->method('getById')->willReturnMap([[11, []], [12, [$folder]]]);
        $file = $this->createMock(File::class);
        $name = 'Contract_rejected_12345678_1.pdf';
        $pdf = '%PDF-sample';
        $this->mapper->expects(self::once())->method('update')->with($item)->willReturn($item);
        $folder->expects(self::once())->method('newFile')->with($name, $pdf)
            ->willReturnCallback(function () use ($item, $file, $name) {
                self::assertSame('/alice/files/Current/' . $name, $item->getReservedPath());
                return $file;
            });
        self::assertSame($file, $this->files->save($this->home, $this->process, $item, $pdf, 'Fallback'));
        $this->home->method('getRelativePath')->willReturn('Current/' . $name);
        $this->home->method('get')->willReturn($file);
        $file->method('isReadable')->willReturn(true);
        $file->method('getContent')->willReturn('unrelated', $pdf);
        self::assertNull($this->files->recover($this->home, $item));
        self::assertSame($file, $this->files->recover($this->home, $item));
    }
}
