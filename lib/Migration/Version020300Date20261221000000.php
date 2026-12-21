<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 lambda9 GmbH <support@lambda9.de>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\IntegrationSignd\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

class Version020300Date20261221000000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        $processes = $schema->getTable('integration_signd_processes');
        if (!$processes->hasColumn('folder_id')) {
            $processes->addColumn('folder_id', Types::BIGINT, ['notnull' => false]);
            $processes->addColumn('original_name', Types::STRING, ['length' => 255, 'notnull' => false]);
        }

        if (!$schema->hasTable('signd_sync')) {
            $sync = $schema->createTable('signd_sync');
            $sync->addColumn('instance_id', Types::STRING, ['length' => 64]);
            $sync->addColumn('settings', Types::TEXT);
            $sync->setPrimaryKey(['instance_id']);
        }

        if (!$schema->hasTable('signd_transfers')) {
            $table = $schema->createTable('signd_transfers');
            $table->addColumn('id', Types::INTEGER, ['autoincrement' => true]);
            foreach (['instance_id', 'document_id', 'process_id'] as $name) {
                $table->addColumn($name, Types::STRING, ['length' => 64]);
            }
            $table->addColumn('user_id', Types::STRING, ['length' => 64, 'default' => '']);
            $table->addColumn('file_id', Types::BIGINT, ['default' => 0]);
            $table->addColumn('filename', Types::STRING, ['length' => 255, 'notnull' => false]);
            foreach (['automatic', 'rejected', 'attempts', 'next_try'] as $name) {
                $table->addColumn($name, Types::INTEGER, ['default' => 0]);
            }
            $table->addColumn('error_code', Types::STRING, ['length' => 64, 'notnull' => false]);
            $table->addColumn('reserved_path', Types::TEXT, ['notnull' => false]);
            $table->addColumn('checksum', Types::STRING, ['length' => 64, 'notnull' => false]);
            $table->addColumn('saved_id', Types::BIGINT, ['notnull' => false]);
            $table->addColumn('saved_path', Types::TEXT, ['notnull' => false]);
            $table->setPrimaryKey(['id']);
            $table->addUniqueIndex(['instance_id', 'document_id'], 'signd_doc_unique');
            $table->addIndex(['instance_id', 'automatic', 'next_try'], 'signd_pending');
            $table->addIndex(['process_id'], 'signd_transfer_proc');
        }

        return $schema;
    }
}
