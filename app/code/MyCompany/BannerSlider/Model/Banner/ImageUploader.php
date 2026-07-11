<?php

/**
 * Copyright © MyCompany. All rights reserved.
 */

declare(strict_types=1);

namespace MyCompany\BannerSlider\Model\Banner;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Filesystem;
use Magento\Framework\Filesystem\Directory\WriteInterface;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\MediaStorage\Helper\File\Storage\Database;
use Magento\MediaStorage\Model\File\UploaderFactory;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

class ImageUploader
{
    private const ALLOWED_MIME_PREFIXES = ['image/'];

    private const MAX_FILE_SIZE = 4 * 1024 * 1024;

    private WriteInterface $mediaDirectory;

    /**
     * @param Database $coreFileStorageDatabase
     * @param Filesystem $filesystem
     * @param UploaderFactory $uploaderFactory
     * @param StoreManagerInterface $storeManager
     * @param LoggerInterface $logger
     * @param string $baseTmpPath
     * @param string $basePath
     * @param string[] $allowedExtensions
     */
    public function __construct(
        private readonly Database $coreFileStorageDatabase,
        private readonly Filesystem $filesystem,
        private readonly UploaderFactory $uploaderFactory,
        private readonly StoreManagerInterface $storeManager,
        private readonly LoggerInterface $logger,
        private string $baseTmpPath = 'mycompany/bannerslider/tmp',
        private string $basePath = 'mycompany/bannerslider',
        private array $allowedExtensions = ['jpg', 'jpeg', 'gif', 'png', 'webp']
    ) {
        $this->mediaDirectory = $filesystem->getDirectoryWrite(DirectoryList::MEDIA);
    }

    /**
     * @return string
     */
    public function getBaseTmpPath(): string
    {
        return $this->baseTmpPath;
    }

    /**
     * @return string
     */
    public function getBasePath(): string
    {
        return $this->basePath;
    }

    /**
     * @param string $imageName
     * @return string
     * @throws LocalizedException
     */
    public function moveFileFromTmp(string $imageName): string
    {
        $imageName   = basename($imageName);
        $baseTmpPath = $this->getBaseTmpPath();
        $basePath    = $this->getBasePath();

        $baseImagePath    = $this->getFilePath($basePath, $imageName);
        $baseTmpImagePath = $this->getFilePath($baseTmpPath, $imageName);

        try {
            $this->coreFileStorageDatabase->copyFile($baseTmpImagePath, $baseImagePath);
            $this->mediaDirectory->renameFile($baseTmpImagePath, $baseImagePath);
        } catch (\Exception $e) {
            $this->logger->error('BannerSlider image move failed', ['exception' => $e]);
            throw new LocalizedException(
                __('Something went wrong while saving the file(s).'),
                $e
            );
        }

        return $imageName;
    }

    /**
     * @param string $fileId
     * @return array{name: string, type: string, tmp_name: string, error: int, size: int, url: string}
     * @throws LocalizedException
     */
    public function saveFileToTmpDir(string $fileId): array
    {
        $baseTmpPath = $this->getBaseTmpPath();

        /** @var \Magento\MediaStorage\Model\File\Uploader $uploader */
        $uploader = $this->uploaderFactory->create(['fileId' => $fileId]);
        $uploader->setAllowedExtensions($this->allowedExtensions);
        $uploader->setAllowRenameFiles(true);
        $uploader->setFilesDispersion(false);

        $uploader->addValidateCallback(
            'mime_type',
            $this,
            'validateMimeType'
        );

        $result = $uploader->save($this->mediaDirectory->getAbsolutePath($baseTmpPath));

        if (!$result) {
            throw new LocalizedException(__('File could not be saved to the temporary directory.'));
        }

        $savedFilePath = ($result['path'] ?? '') . '/' . ($result['file'] ?? '');
        if (is_file($savedFilePath) && filesize($savedFilePath) > self::MAX_FILE_SIZE) {
            @unlink($savedFilePath);
            throw new LocalizedException(__('The file exceeds the maximum allowed size of 4 MB.'));
        }

        unset($result['path']);

        $result['tmp_name'] = $result['tmp_name'] ?? '';
        $result['url']      = $this->storeManager
                ->getStore()
                ->getBaseUrl(\Magento\Framework\UrlInterface::URL_TYPE_MEDIA)
            . $this->getFilePath($baseTmpPath, $result['file']);
        $result['name']     = $result['file'];

        if (isset($result['file'])) {
            try {
                $relativePath = rtrim($baseTmpPath, '/') . '/' . ltrim($result['file'], '/');
                $this->coreFileStorageDatabase->saveFile($relativePath);
            } catch (\Exception $e) {
                $this->logger->critical($e);
            }
        }

        return $result;
    }

    /**
     * @param string $filePath
     * @return void
     * @throws LocalizedException
     */
    public function validateMimeType(string $filePath): void
    {
        $mimeType = mime_content_type($filePath);

        if ($mimeType === false) {
            throw new LocalizedException(__('Unable to determine the MIME type of the uploaded file.'));
        }

        foreach (self::ALLOWED_MIME_PREFIXES as $prefix) {
            if (str_starts_with($mimeType, $prefix)) {
                return;
            }
        }

        throw new LocalizedException(
            __('The file "%1" is not a valid image. Only image files are allowed.', basename($filePath))
        );
    }

    /**
     * @param string $path
     * @param string $imageName
     * @return string
     */
    private function getFilePath(string $path, string $imageName): string
    {
        return rtrim($path, '/') . '/' . ltrim($imageName, '/');
    }
}
