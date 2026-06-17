<?php

declare(strict_types=1);

namespace OCA\PhotoSort\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

class Version1000Date20260617000000 extends SimpleMigrationStep {

    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();

        if (!$schema->hasTable('photosort_jobs')) {
            $table = $schema->createTable('photosort_jobs');

            $table->addColumn('id', 'bigint', [
                'autoincrement' => true,
                'notnull' => true,
            ]);
            $table->addColumn('user_id', 'string', [
                'notnull' => true,
                'length' => 64,
            ]);
            $table->addColumn('source', 'string', [
                'notnull' => true,
                'length' => 2048,
            ]);
            $table->addColumn('destination', 'string', [
                'notnull' => true,
                'length' => 2048,
            ]);
            $table->addColumn('date_format', 'string', [
                'notnull' => true,
                'length' => 64,
                'default' => '%Y/%Y-%m/%Y-%m-%d',
            ]);
            $table->addColumn('priority', 'string', [
                'notnull' => true,
                'length' => 128,
                'default' => 'exif,filename,created,modified',
            ]);
            $table->addColumn('proximity_window', 'integer', [
                'notnull' => true,
                'default' => 30,
            ]);
            $table->addColumn('date_first', 'boolean', [
                'notnull' => false,
                'default' => false,
            ]);
            $table->addColumn('workers', 'integer', [
                'notnull' => true,
                'default' => 1,
            ]);
            $table->addColumn('dry_run', 'boolean', [
                'notnull' => false,
                'default' => true,
            ]);
            $table->addColumn('status', 'string', [
                'notnull' => true,
                'length' => 16,
                'default' => 'queued',
            ]);
            $table->addColumn('progress', 'integer', [
                'notnull' => true,
                'default' => 0,
            ]);
            $table->addColumn('stage', 'string', [
                'notnull' => false,
                'length' => 191,
            ]);
            $table->addColumn('processed', 'integer', [
                'notnull' => true,
                'default' => 0,
            ]);
            $table->addColumn('total', 'integer', [
                'notnull' => true,
                'default' => 0,
            ]);
            $table->addColumn('summary', 'text', [
                'notnull' => false,
            ]);
            $table->addColumn('error', 'text', [
                'notnull' => false,
            ]);
            $table->addColumn('created_at', 'bigint', [
                'notnull' => true,
                'default' => 0,
            ]);
            $table->addColumn('updated_at', 'bigint', [
                'notnull' => true,
                'default' => 0,
            ]);

            $table->setPrimaryKey(['id']);
            $table->addIndex(['user_id', 'status'], 'phs_user_status_idx');
        }

        return $schema;
    }
}
