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

namespace AthosCommerce\Feed\Test\Unit\Service\Log;

use AthosCommerce\Feed\Logger\AthosCommerceLogger;
use AthosCommerce\Feed\Service\Log\LogFileReader;
use Magento\Framework\Exception\FileSystemException;
use Magento\Framework\Filesystem\Driver\File;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class LogFileReaderTest extends TestCase
{
    /**
     * @var File|MockObject
     */
    private $fileDriverMock;

    /**
     * @var AthosCommerceLogger|MockObject
     */
    private $loggerMock;

    /**
     * @var LogFileReader
     */
    private $reader;

    /**
     * @var string
     */
    private $logFilePath;

    protected function setUp(): void
    {
        $logDir = sys_get_temp_dir() . '/athos-log-reader-test-' . uniqid('', true);
        if (!is_dir($logDir)) {
            mkdir($logDir, 0777, true);
        }
        $this->logFilePath = $logDir . '/athoscommerce_feed.log';

        $this->fileDriverMock = $this->createMock(File::class);
        $this->loggerMock = $this->createMock(AthosCommerceLogger::class);

        $this->fileDriverMock->method('fileOpen')
            ->willReturnCallback(static function (string $path, string $mode) {
                // phpcs:ignore Magento2.Functions.DiscouragedFunction.Discouraged
                return fopen($path, $mode);
            });
        $this->fileDriverMock->method('endOfFile')
            ->willReturnCallback(static function ($resource): bool {
                // phpcs:ignore Magento2.Functions.DiscouragedFunction.Discouraged
                return feof($resource);
            });
        // Like Magento's File driver: no line left (end of a file ending with a line break) throws.
        $this->fileDriverMock->method('fileReadLine')
            ->willReturnCallback(static function ($resource, int $length, ?string $ending = null): string {
                // phpcs:ignore Magento2.Functions.DiscouragedFunction.Discouraged
                $line = stream_get_line($resource, $length, $ending ?? "\n");
                if ($line === false) {
                    throw new FileSystemException(__('File cannot be read'));
                }
                return $line;
            });
        $this->fileDriverMock->method('fileClose')
            ->willReturnCallback(static function ($resource): bool {
                // phpcs:ignore Magento2.Functions.DiscouragedFunction.Discouraged
                return fclose($resource);
            });
        $this->fileDriverMock->method('fileSeek')
            ->willReturnCallback(static function ($resource, int $offset, int $whence = SEEK_SET): int {
                // phpcs:ignore Magento2.Functions.DiscouragedFunction.Discouraged
                return fseek($resource, $offset, $whence);
            });
        $this->fileDriverMock->method('fileTell')
            ->willReturnCallback(static function ($resource): int {
                // phpcs:ignore Magento2.Functions.DiscouragedFunction.Discouraged
                $position = ftell($resource);
                return $position === false ? 0 : $position;
            });
        $this->fileDriverMock->method('fileRead')
            ->willReturnCallback(static function ($resource, int $length): string {
                // phpcs:ignore Magento2.Functions.DiscouragedFunction.Discouraged
                $content = fread($resource, $length);
                return $content === false ? '' : $content;
            });

        $this->reader = new LogFileReader($this->fileDriverMock, $this->loggerMock);
    }

    protected function tearDown(): void
    {
        if (is_file($this->logFilePath)) {
            unlink($this->logFilePath);
        }
        $logDir = dirname($this->logFilePath);
        if (is_dir($logDir)) {
            rmdir($logDir);
        }
    }

    public function testReadReturnsLastLinesWithoutFilters(): void
    {
        $content = "Line 1\nLine 2\nLine 3\nLine 4\nLine 5\n";
        file_put_contents($this->logFilePath, $content);

        $result = $this->reader->read($this->logFilePath, false, 2);

        $this->assertSame("Line 4\nLine 5", $result);
    }

    public function testReadAppliesDateAndKeywordFilter(): void
    {
        $content = implode("\n", [
            '[2025-01-15T10:00:00+00:00] INFO start',
            '[2025-01-15T11:00:00+00:00] ERROR boom',
            '[2025-01-16T12:00:00+00:00] ERROR next day',
        ]);
        file_put_contents($this->logFilePath, $content);

        $result = $this->reader->read(
            $this->logFilePath,
            false,
            100,
            0,
            0,
            'ERROR',
            '2025-01-15',
            '2025-01-15'
        );

        $this->assertSame('[2025-01-15T11:00:00+00:00] ERROR boom', $result);
    }

    public function testReadCompressesOutputWhenRequested(): void
    {
        $content = 'sample log content';
        file_put_contents($this->logFilePath, $content);

        $result = $this->reader->read($this->logFilePath, true, 100);

        // phpcs:ignore Magento2.Functions.DiscouragedFunction.Discouraged
        $expected = rtrim(strtr(base64_encode(gzdeflate($content, 9)), '+/', '-_'), '=');
        $this->assertSame($expected, $result);
    }

    public function testReadReturnsEmptyAndLogsErrorOnFilesystemException(): void
    {
        $this->fileDriverMock = $this->createMock(File::class);
        $this->fileDriverMock->method('fileOpen')
            ->willThrowException(new FileSystemException(__('Cannot open file')));
        $this->loggerMock = $this->createMock(AthosCommerceLogger::class);
        $this->loggerMock->expects($this->once())
            ->method('error')
            ->with($this->stringContains('Error fetching log file:'));
        $this->reader = new LogFileReader($this->fileDriverMock, $this->loggerMock);

        $result = $this->reader->read($this->logFilePath);

        $this->assertSame('', $result);
    }

    /**
     * A huge lastLines is limited to maxLines, for the plain tail read and for a filtered read.
     */
    public function testLastLinesIsLimitedToMaxLines(): void
    {
        file_put_contents($this->logFilePath, $this->numberedLines(10, 'INFO'));
        $reader = $this->createReader(3, LogFileReader::DEFAULT_MAX_OUTPUT_BYTES);

        $this->assertSame("INFO 8\nINFO 9\nINFO 10", $reader->read($this->logFilePath, false, 1000000));
        $this->assertSame(
            "INFO 8\nINFO 9\nINFO 10",
            $reader->read($this->logFilePath, false, 1000000, 0, 0, 'INFO')
        );
    }

    /**
     * An open line range (endLine = 0) or a very wide one returns at most maxLines lines from its start.
     */
    public function testLineRangeIsLimitedToMaxLines(): void
    {
        file_put_contents($this->logFilePath, $this->numberedLines(10, 'INFO'));
        $reader = $this->createReader(3, LogFileReader::DEFAULT_MAX_OUTPUT_BYTES);

        $this->assertSame("INFO 2\nINFO 3\nINFO 4", $reader->read($this->logFilePath, false, 100, 2, 0));
        $this->assertSame("INFO 5\nINFO 6\nINFO 7", $reader->read($this->logFilePath, false, 100, 5, 1000000));
        $this->assertSame("INFO 1\nINFO 2", $reader->read($this->logFilePath, false, 100, 1, 2));
    }

    /**
     * The output size is limited too: a tail read keeps the newest lines, a line range the first ones.
     */
    public function testOutputIsLimitedToMaxOutputBytes(): void
    {
        // Every line is 7 bytes plus the line break, so 20 bytes fit 2 lines.
        file_put_contents($this->logFilePath, $this->numberedLines(9, 'ERROR'));
        $reader = $this->createReader(100, 20);

        $this->assertSame("ERROR 8\nERROR 9", $reader->read($this->logFilePath, false, 100));
        $this->assertSame("ERROR 8\nERROR 9", $reader->read($this->logFilePath, false, 100, 0, 0, 'ERROR'));
        $this->assertSame("ERROR 3\nERROR 4", $reader->read($this->logFilePath, false, 100, 3, 0));
    }

    /**
     * A single line longer than maxOutputBytes is cut to it, in every read mode, so the limit holds.
     */
    public function testSingleLineLongerThanMaxOutputBytesIsCut(): void
    {
        file_put_contents($this->logFilePath, "ERROR short\nERROR " . str_repeat('x', 50) . "\n");
        $reader = $this->createReader(100, 10);

        $this->assertSame('ERROR xxxx', $reader->read($this->logFilePath, false, 100));
        $this->assertSame('ERROR xxxx', $reader->read($this->logFilePath, false, 100, 0, 0, 'xxx'));
        $this->assertSame('ERROR xxxx', $reader->read($this->logFilePath, false, 100, 2, 0));
    }

    /**
     * A newest line longer than one tail read chunk (16 KB) and than maxOutputBytes is returned from
     * its start, with its timestamp and level, not as bytes from its middle or end.
     */
    public function testTailOfOversizedLastLineStartsAtLineBeginning(): void
    {
        $longLine = '[2026-01-01T00:00:00+00:00] athoscommerce.ERROR: ' . str_repeat('m', 40000) . 'END';
        file_put_contents($this->logFilePath, "[2026-01-01T00:00:00+00:00] athoscommerce.INFO: older\n" . $longLine . "\n");
        $reader = $this->createReader(100, 100);

        $result = $reader->read($this->logFilePath, false, 100);

        $this->assertSame(substr($longLine, 0, 100), $result);
    }

    /**
     * When the tail read stops on the byte limit inside an older line, that partial line is left
     * out instead of returned without its start.
     */
    public function testTailLeavesOutPartialOlderLine(): void
    {
        $olderLine = 'ERROR older ' . str_repeat('o', 40000);
        file_put_contents($this->logFilePath, $olderLine . "\nERROR newest\n");
        $reader = $this->createReader(100, 1000);

        $this->assertSame('ERROR newest', $reader->read($this->logFilePath, false, 100));
    }

    /**
     * A cut never splits a multi-byte character: the output stays valid UTF-8 within the limit.
     */
    public function testCutLineStaysValidUtf8(): void
    {
        // "ERROR " is 6 bytes, every "é" 2 bytes: 9 bytes fit "ERROR é" (8 bytes), not half of the next "é".
        file_put_contents($this->logFilePath, 'ERROR ' . str_repeat('é', 10) . "\n");
        $reader = $this->createReader(100, 9);

        $result = $reader->read($this->logFilePath, false, 100);

        $this->assertSame('ERROR é', $result);
        $this->assertTrue(mb_check_encoding($result, 'UTF-8'));
    }

    /**
     * A filtered read of a log ending with a line break (every Monolog file) returns the matches.
     */
    public function testFilteredReadOfFileEndingWithLineBreak(): void
    {
        file_put_contents($this->logFilePath, "[2025-01-15T10:00:00+00:00] INFO a\n[2025-01-15T11:00:00+00:00] ERROR b\n");
        $this->loggerMock->expects($this->never())->method('error');

        $this->assertSame('[2025-01-15T11:00:00+00:00] ERROR b', $this->reader->read($this->logFilePath, false, 100, 0, 0, 'ERROR'));
        $this->assertSame(
            "[2025-01-15T10:00:00+00:00] INFO a\n[2025-01-15T11:00:00+00:00] ERROR b",
            $this->reader->read($this->logFilePath, false, 100, 1, 0)
        );
    }

    /**
     * @param int $maxLines
     * @param int $maxOutputBytes
     * @return LogFileReader
     */
    private function createReader(int $maxLines, int $maxOutputBytes): LogFileReader
    {
        return new LogFileReader($this->fileDriverMock, $this->loggerMock, $maxLines, $maxOutputBytes);
    }

    /**
     * @param int $count
     * @param string $prefix
     * @return string
     */
    private function numberedLines(int $count, string $prefix): string
    {
        return implode("\n", array_map(static fn (int $number): string => $prefix . ' ' . $number, range(1, $count)))
            . "\n";
    }
}
