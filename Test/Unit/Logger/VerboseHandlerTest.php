<?php
/**
 * Copyright (C) 2025 AthosCommerce <https://athoscommerce.com>
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, version 3 of the License.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program. If not, see <http://www.gnu.org/licenses/>.
 */

declare(strict_types=1);

namespace AthosCommerce\Feed\Test\Unit\Logger;

use AthosCommerce\Feed\Logger\VerboseHandler;
use AthosCommerce\Feed\Model\Config as ConfigModel;
use Magento\Framework\Filesystem\Driver\File;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use Monolog\Logger;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class VerboseHandlerTest extends TestCase
{
    /**
     * @var string[]
     */
    private array $filesToDelete = [];

    public function testIsHandlingReturnsFalseWhenDebugIsDisabled(): void
    {
        $handler = $this->createHandler(false);

        $this->assertFalse($handler->isHandling($this->createRecord(Logger::DEBUG, 'debug message')));
    }

    public function testHandleWritesDebugRecordsWhenDebugIsEnabled(): void
    {
        $handler = $this->createHandler(true);
        $record = $this->createRecord(Logger::DEBUG, 'debug message');

        $this->assertTrue($handler->isHandling($record));
        $this->assertFalse($handler->handle($record));
        $handler->_resetState();

        $this->assertStringContainsString('debug message', $this->readLogFile($handler));
    }

    public function testHandleSkipsInfoRecordsEvenWhenDebugIsEnabled(): void
    {
        $handler = $this->createHandler(true);
        $record = $this->createRecord(Logger::INFO, 'info message');

        $this->assertFalse($handler->handle($record));
        $handler->_resetState();
        $this->assertSame('', $this->readLogFile($handler));
    }

    public function testDebugStateIsCheckedForStoreFromRecordContext(): void
    {
        /** @var ConfigModel&MockObject $configModel */
        $configModel = $this->createMock(ConfigModel::class);
        $configModel->expects($this->once())
            ->method('isDebugLogEnabled')
            ->with(3)
            ->willReturn(true);

        $handler = $this->createHandlerWithConfig($configModel, 1);
        $record = $this->createRecord(Logger::DEBUG, 'store message', ['store_id' => '3']);

        $this->assertTrue($handler->isHandling($record));
    }

    public function testDebugStateFallsBackToCurrentStore(): void
    {
        /** @var ConfigModel&MockObject $configModel */
        $configModel = $this->createMock(ConfigModel::class);
        $configModel->expects($this->once())
            ->method('isDebugLogEnabled')
            ->with(2)
            ->willReturn(false);

        $handler = $this->createHandlerWithConfig($configModel, 2);

        $this->assertFalse($handler->isHandling($this->createRecord(Logger::DEBUG, 'debug message')));
    }

    protected function tearDown(): void
    {
        foreach ($this->filesToDelete as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }

        parent::tearDown();
    }

    private function createHandler(bool $isDebugEnabled): VerboseHandler
    {
        /** @var ConfigModel&MockObject $configModel */
        $configModel = $this->createMock(ConfigModel::class);
        $configModel->method('isDebugLogEnabled')->willReturn($isDebugEnabled);

        return $this->createHandlerWithConfig($configModel, 1);
    }

    /**
     * @param ConfigModel&MockObject $configModel
     * @param int $currentStoreId
     * @return VerboseHandler
     */
    private function createHandlerWithConfig(ConfigModel $configModel, int $currentStoreId): VerboseHandler
    {
        $store = $this->createMock(StoreInterface::class);
        $store->method('getId')->willReturn($currentStoreId);
        /** @var StoreManagerInterface&MockObject $storeManager */
        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($store);

        $fileName = 'athos-verbose-handler-' . uniqid('', true) . '.log';
        $filePath = sys_get_temp_dir() . DIRECTORY_SEPARATOR;
        $fullPath = $filePath . $fileName;
        $this->filesToDelete[] = $fullPath;

        return new VerboseHandler($configModel, $storeManager, new File(), $filePath, $fileName);
    }

    /**
     * @param int $level
     * @param string $message
     * @param array $context
     * @return array|\Monolog\LogRecord
     */
    private function createRecord(int $level, string $message, array $context = [])
    {
        if (class_exists(\Monolog\LogRecord::class)) {
            return new \Monolog\LogRecord(
                new \DateTimeImmutable(),
                'athos-test',
                Logger::toMonologLevel($level),
                $message,
                $context
            );
        }

        return [
            'message' => $message,
            'context' => $context,
            'level' => $level,
            'level_name' => Logger::getLevelName($level),
            'channel' => 'athos-test',
            'datetime' => new \DateTimeImmutable(),
            'extra' => [],
        ];
    }

    private function readLogFile(VerboseHandler $handler): string
    {
        $debugInfo = $handler->__debugInfo();
        $fileName = $debugInfo['fileName'] ?? '';
        $fullPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . ltrim((string)$fileName, DIRECTORY_SEPARATOR);

        if (!is_file($fullPath)) {
            return '';
        }

        return (string)file_get_contents($fullPath);
    }
}
