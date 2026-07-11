<?php

/**
 * Copyright © 2026 MyCompany. All rights reserved.
 */

declare(strict_types=1);

namespace MyCompany\BannerSlider\Setup\Patch\Schema;

use Magento\Framework\DB\Ddl\Table;
use Magento\Framework\Setup\Patch\SchemaPatchInterface;
use Magento\Framework\Setup\SchemaSetupInterface;

class CreateBannerTable implements SchemaPatchInterface
{
    public function __construct(private readonly SchemaSetupInterface $schemaSetup)
    {
    }

    public function apply(): void
    {
        $this->schemaSetup->startSetup();
        $connection = $this->schemaSetup->getConnection();
        $tableName = $this->schemaSetup->getTable('mycompany_bannerslider_banner');

        if (!$connection->isTableExists($tableName)) {
            $table = $connection->newTable($tableName)
                ->addColumn('banner_id', Table::TYPE_INTEGER, null, [
                    'identity' => true,
                    'unsigned' => true,
                    'nullable' => false,
                    'primary'  => true,
                ], 'Banner ID')
                ->addColumn('slider_id', Table::TYPE_INTEGER, null, [
                    'unsigned' => true,
                    'nullable' => false,
                ], 'Slider ID')
                ->addColumn('title', Table::TYPE_TEXT, 255, [
                    'nullable' => false,
                ], 'Title')
                ->addColumn('subtitle', Table::TYPE_TEXT, 255, [
                    'nullable' => true,
                    'default'  => null,
                ], 'Subtitle')
                ->addColumn('image', Table::TYPE_TEXT, 512, [
                    'nullable' => false,
                ], 'Image Path')
                ->addColumn('link_url', Table::TYPE_TEXT, 2048, [
                    'nullable' => true,
                    'default'  => null,
                ], 'Link URL')
                ->addColumn('link_target', Table::TYPE_TEXT, 16, [
                    'nullable' => false,
                    'default'  => '_self',
                ], 'Link Target')
                ->addColumn('alt_text', Table::TYPE_TEXT, 255, [
                    'nullable' => false,
                ], 'Alt Text')
                ->addColumn('sort_order', Table::TYPE_INTEGER, null, [
                    'unsigned' => true,
                    'nullable' => false,
                    'default'  => '0',
                ], 'Sort Order')
                ->addColumn('status', Table::TYPE_SMALLINT, null, [
                    'nullable' => false,
                    'default'  => '1',
                ], 'Status')
                ->addColumn('created_at', Table::TYPE_TIMESTAMP, null, [
                    'nullable' => false,
                    'default'  => Table::TIMESTAMP_INIT,
                ], 'Created At')
                ->addColumn('updated_at', Table::TYPE_TIMESTAMP, null, [
                    'nullable' => false,
                    'default'  => Table::TIMESTAMP_INIT_UPDATE,
                ], 'Updated At')
                ->addIndex(
                    $this->schemaSetup->getIdxName('mycompany_bannerslider_banner', ['slider_id']),
                    ['slider_id']
                )
                ->addIndex(
                    $this->schemaSetup->getIdxName('mycompany_bannerslider_banner', ['status', 'sort_order']),
                    ['status', 'sort_order']
                )
                ->addForeignKey(
                    $this->schemaSetup->getFkName(
                        'mycompany_bannerslider_banner',
                        'slider_id',
                        'mycompany_bannerslider_slider',
                        'slider_id'
                    ),
                    'slider_id',
                    $this->schemaSetup->getTable('mycompany_bannerslider_slider'),
                    'slider_id',
                    Table::ACTION_CASCADE
                )
                ->setComment('BannerSlider Banner Table')
                ->setOption('charset', 'utf8mb4')
                ->setOption('collate', 'utf8mb4_unicode_ci');

            $connection->createTable($table);
        }

        $this->schemaSetup->endSetup();
    }

    /**
     * @return string[]
     */
    public static function getDependencies(): array
    {
        return [CreateSliderTable::class];
    }

    /**
     * @return string[]
     */
    public function getAliases(): array
    {
        return [];
    }
}
