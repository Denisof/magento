<?php

/**
 * Copyright © 2026 MyCompany. All rights reserved.
 */

declare(strict_types=1);

namespace MyCompany\BannerSlider\Setup\Patch\Schema;

use Magento\Framework\Setup\Patch\SchemaPatchInterface;
use Magento\Framework\Setup\SchemaSetupInterface;

class AddBannerCompositeIndex implements SchemaPatchInterface
{
    public function __construct(private readonly SchemaSetupInterface $schemaSetup)
    {
    }

    public function apply(): void
    {
        $this->schemaSetup->startSetup();
        $connection = $this->schemaSetup->getConnection();
        $tableName = $this->schemaSetup->getTable('mycompany_bannerslider_banner');

        $indexName = $this->schemaSetup->getIdxName(
            'mycompany_bannerslider_banner',
            ['slider_id', 'status', 'sort_order', 'banner_id']
        );

        if (!$connection->isTableExists($tableName)) {
            $this->schemaSetup->endSetup();
            return;
        }

        $connection->addIndex($tableName, $indexName, ['slider_id', 'status', 'sort_order', 'banner_id']);

        // Remove the now-redundant single-column slider_id index
        $oldIndexName = $this->schemaSetup->getIdxName('mycompany_bannerslider_banner', ['slider_id']);
        $existingIndexes = $connection->getIndexList($tableName);
        if (isset($existingIndexes[strtoupper($oldIndexName)])) {
            $connection->dropIndex($tableName, $oldIndexName);
        }

        $this->schemaSetup->endSetup();
    }

    /**
     * @return string[]
     */
    public static function getDependencies(): array
    {
        return [CreateBannerTable::class];
    }

    /**
     * @return string[]
     */
    public function getAliases(): array
    {
        return [];
    }
}
