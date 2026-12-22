<?php
declare(strict_types=1);

use Phinx\Db\Adapter\MysqlAdapter;
use Phinx\Migration\AbstractMigration;

/**
 * Uploaded images a content block can point at (2026-12-22): the customer
 * logos of the landing page's logo band first. One row per upload, addressed
 * by a random `media_key` that a block stores as a plain string.
 *
 * The bytes live in the DB for the same reasons as `cms_legal_doc`: a handful
 * of small files (1 MB cap), no writable directory on the Plesk host, and no
 * drift against a deploy that resets the filesystem. A new upload gets a new
 * key, so a served image never changes under its address and can be cached
 * for good.
 *
 * Module-prefixed class name AND the `20260727*` version band this module owns
 * — every composed module shares one `phinxlog`, so both must be unique.
 */
final class CreateWebsiteCmsMedia extends AbstractMigration
{
    public function change(): void
    {
        $this->table('cms_media', [
            'id' => true,
            'engine' => 'InnoDB',
            'collation' => 'utf8mb4_unicode_ci',
        ])
            ->addColumn('site_id', 'integer', ['signed' => false])
            ->addColumn('media_key', 'string', ['limit' => 32])
            ->addColumn('filename', 'string', ['limit' => 255])
            ->addColumn('mime_type', 'string', ['limit' => 64])
            ->addColumn('size_bytes', 'integer', ['signed' => false, 'default' => 0])
            ->addColumn('content', 'blob', ['limit' => MysqlAdapter::BLOB_MEDIUM])
            ->addColumn('created_at', 'datetime', ['default' => 'CURRENT_TIMESTAMP'])
            ->addIndex(['media_key'], ['unique' => true, 'name' => 'uniq_cms_media_key'])
            ->addIndex(['site_id'], ['name' => 'idx_cms_media_site'])
            ->addForeignKey('site_id', 'cms_site', 'id', ['delete' => 'CASCADE'])
            ->create();
    }
}
