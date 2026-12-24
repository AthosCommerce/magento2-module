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

namespace AthosCommerce\Feed\Service\Log;

use AthosCommerce\Feed\Logger\AthosCommerceLogger;
use Magento\Framework\Exception\FileSystemException;
use Magento\Framework\Filesystem\Driver\File;

/**
 * Reads the module log files for the log API.
 *
 * The response is bounded: at most $maxLines lines and $maxOutputBytes bytes are returned, whatever
 * line range or lastLines the caller asks for, so one request cannot exhaust PHP memory on a large
 * log file. When a limit is reached, the newest lines are kept for a tail read and the first lines
 * for a line range.
 */
class LogFileReader
{
    /**
     * Maximum bytes to read per line chunk.
     */
    private const MAX_LINE_READ_BYTES = 1048576;

    /**
     * Chunk size used for reverse reads when retrieving only last lines.
     */
    private const TAIL_READ_CHUNK_BYTES = 16384;

    /**
     * Default maximum number of lines returned by one read.
     */
    public const DEFAULT_MAX_LINES = 10000;

    /**
     * Default maximum size of the returned log content (before compression).
     */
    public const DEFAULT_MAX_OUTPUT_BYTES = 5242880;

    /**
     * @var File
     */
    private $fileDriver;

    /**
     * @var AthosCommerceLogger
     */
    private $logger;

    /**
     * @var int
     */
    private $maxLines;

    /**
     * @var int
     */
    private $maxOutputBytes;

    /**
     * @param File $fileDriver
     * @param AthosCommerceLogger $logger
     * @param int $maxLines
     * @param int $maxOutputBytes
     */
    public function __construct(
        File $fileDriver,
        AthosCommerceLogger $logger,
        int $maxLines = self::DEFAULT_MAX_LINES,
        int $maxOutputBytes = self::DEFAULT_MAX_OUTPUT_BYTES
    ) {
        $this->fileDriver = $fileDriver;
        $this->logger = $logger;
        $this->maxLines = max(1, $maxLines);
        $this->maxOutputBytes = max(1, $maxOutputBytes);
    }

    /**
     * @param string $logFile
     * @param bool $compressOutput
     * @param int $lastLines
     * @param int $startLine
     * @param int $endLine
     * @param string $keyword
     * @param string $startDate
     * @param string $endDate
     * @return string
     */
    public function read(
        string $logFile,
        bool $compressOutput = false,
        int $lastLines = 100,
        int $startLine = 0,
        int $endLine = 0,
        string $keyword = '',
        string $startDate = '',
        string $endDate = ''
    ): string {
        try {
            $result = $this->readFilteredLogFile(
                $logFile,
                $lastLines,
                $startLine,
                $endLine,
                $keyword,
                $startDate,
                $endDate
            );

            return $result !== '' && $compressOutput
                ? $this->compressString($result)
                : $result;
        } catch (FileSystemException $e) {
            $this->logger->error('Error fetching log file: ' . $e->getMessage() . ' file ' . $logFile);
            return '';
        }
    }

    /**
     * @param string $logFile
     * @param int $lastLines
     * @param int $startLine
     * @param int $endLine
     * @param string $keyword
     * @param string $startDate
     * @param string $endDate
     * @return string
     */
    private function readFilteredLogFile(
        string $logFile,
        int $lastLines,
        int $startLine,
        int $endLine,
        string $keyword,
        string $startDate,
        string $endDate
    ): string {
        $lastLines = min(max(1, $lastLines), $this->maxLines);
        $hasDateFilter = $startDate !== '' || $endDate !== '';
        $hasLineRange = $startLine > 0 || $endLine > 0;
        if ($hasLineRange) {
            // An open or very wide range is limited to maxLines lines from its start.
            $startLine = max(1, $startLine);
            $lastRangeLine = $startLine + $this->maxLines - 1;
            $endLine = $endLine > 0 ? min($endLine, $lastRangeLine) : $lastRangeLine;
        }

        if (!$hasDateFilter && !$hasLineRange && $keyword === '') {
            return $this->readLastLinesFromEnd($logFile, $lastLines);
        }

        $startTs = 0;
        $endTs = PHP_INT_MAX;
        if ($hasDateFilter) {
            $startTs = $startDate !== '' ? (strtotime($startDate) ?: 0) : 0;
            if ($endDate !== '') {
                $endTs = preg_match('/^\d{4}-\d{2}-\d{2}$/', $endDate)
                    ? (strtotime($endDate . 'T23:59:59') ?: PHP_INT_MAX)
                    : (strtotime($endDate) ?: PHP_INT_MAX);
            }
        }

        $timestampPattern = '/^\[(\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[^\]]*)\]/';
        // Queue of matched lines: dropping the oldest line is O(1), unlike array_shift().
        $matchedLines = new \SplQueue();
        $matchedBytes = 0;
        $matchedLineNumber = 0;

        $handle = $this->fileDriver->fileOpen($logFile, 'rb');

        try {
            while (!$this->fileDriver->endOfFile($handle)) {
                $line = $this->readLine($handle);
                if ($line === null) {
                    break;
                }
                $line = rtrim($line, "\r\n");

                if (
                    $hasDateFilter &&
                    !$this->isLineWithinDateRange($line, $startTs, $endTs, $timestampPattern)
                ) {
                    continue;
                }

                if ($keyword !== '' && strpos($line, $keyword) === false) {
                    continue;
                }

                $matchedLineNumber++;
                $line = $this->fitLine($line);
                if ($hasLineRange) {
                    if ($matchedLineNumber < $startLine) {
                        continue;
                    }
                    // $matchedBytes counts each kept line plus its "\n" separator, so adding this
                    // line makes the response $matchedBytes + strlen($line) bytes long.
                    if ($matchedLineNumber > $endLine
                        || $matchedBytes + strlen($line) > $this->maxOutputBytes
                    ) {
                        break;
                    }
                    $matchedLines->enqueue($line);
                    $matchedBytes += strlen($line) + 1;
                    continue;
                }

                $matchedLines->enqueue($line);
                $matchedBytes += strlen($line) + 1;
                while ($matchedLines->count() > $lastLines
                    || ($matchedBytes > $this->maxOutputBytes && $matchedLines->count() > 1)
                ) {
                    $matchedBytes -= strlen($matchedLines->dequeue()) + 1;
                }
            }
        } finally {
            try {
                $this->fileDriver->fileClose($handle);
            } catch (FileSystemException $e) {
                $this->logger->error('Error closing log file: ' . $e->getMessage());
            }
        }

        return implode("\n", iterator_to_array($matchedLines, false));
    }

    /**
     * @param string $logFile
     * @param int $lastLines
     * @return string
     */
    private function readLastLinesFromEnd(string $logFile, int $lastLines): string
    {
        $lastLines = min(max(1, $lastLines), $this->maxLines);
        $handle = $this->fileDriver->fileOpen($logFile, 'rb');

        try {
            $this->fileDriver->fileSeek($handle, 0, SEEK_END);
            $fileSize = $this->fileDriver->fileTell($handle);
            if (!is_int($fileSize) || $fileSize <= 0) {
                return '';
            }

            $buffer = '';
            $position = $fileSize;
            $lineBreakCount = 0;

            while ($position > 0
                && $lineBreakCount <= $lastLines
                && strlen($buffer) <= $this->maxOutputBytes
            ) {
                $readSize = min(self::TAIL_READ_CHUNK_BYTES, $position);
                $position -= $readSize;

                $this->fileDriver->fileSeek($handle, $position, SEEK_SET);
                $chunk = $this->fileDriver->fileRead($handle, $readSize);
                if ($chunk === '') {
                    break;
                }

                $buffer = $chunk . $buffer;
                $lineBreakCount += substr_count($chunk, "\n");
            }

            $buffer = rtrim($buffer, "\r\n");
            if ($buffer === '') {
                return '';
            }

            $lines = preg_split('/\r\n|\n|\r/', $buffer) ?: [];
            if ($position > 0) {
                // The read stopped inside the file, so the oldest piece may start in the middle of a
                // line. Drop it; it never fits anyway: the read stops on the byte limit only once the
                // buffer is over it, and on the line count only with more lines than requested.
                if (count($lines) > 1) {
                    array_shift($lines);
                } else {
                    // Only the newest line was read and it is longer than maxOutputBytes: return its
                    // start, with the timestamp and level, not bytes from its middle.
                    return $this->readLineHead($handle, $position);
                }
            }
            if (count($lines) > $lastLines) {
                $lines = array_slice($lines, -$lastLines);
            }

            return $this->keepNewestWithinByteLimit($lines);
        } finally {
            try {
                $this->fileDriver->fileClose($handle);
            } catch (FileSystemException $e) {
                $this->logger->error('Error closing log file: ' . $e->getMessage());
            }
        }
    }

    /**
     * The first maxOutputBytes of the line that contains $position, read from the line's start.
     *
     * Reads back one chunk at a time to find the start, so memory stays bounded however long the
     * line is.
     *
     * @param resource $handle
     * @param int $position a byte offset inside the line
     * @return string
     * @throws FileSystemException
     */
    private function readLineHead($handle, int $position): string
    {
        $lineStart = 0;
        while ($position > 0) {
            $readSize = min(self::TAIL_READ_CHUNK_BYTES, $position);
            $position -= $readSize;
            $this->fileDriver->fileSeek($handle, $position, SEEK_SET);
            $chunk = $this->fileDriver->fileRead($handle, $readSize);
            $lineBreak = strrpos($chunk, "\n");
            if ($lineBreak !== false) {
                $lineStart = $position + $lineBreak + 1;
                break;
            }
        }

        $this->fileDriver->fileSeek($handle, $lineStart, SEEK_SET);
        // A few bytes more than the limit, so fitLine() can cut at a whole UTF-8 character
        // (at most 4 bytes long).
        $head = $this->fileDriver->fileRead($handle, $this->maxOutputBytes + 3);
        $head = preg_split('/\r\n|\n|\r/', $head, 2)[0];

        return $this->fitLine($head);
    }

    /**
     * Next line, or null at the end of the file.
     *
     * Magento's driver throws instead of returning false when no line is left; that happens on every
     * log file, because the last line ends with a line break and the end is only seen by a further read.
     *
     * @param resource $handle
     * @return string|null
     * @throws FileSystemException a read error before the end of the file
     */
    private function readLine($handle): ?string
    {
        try {
            return $this->fileDriver->fileReadLine($handle, self::MAX_LINE_READ_BYTES, "\n");
        } catch (FileSystemException $exception) {
            if ($this->fileDriver->endOfFile($handle)) {
                return null;
            }
            throw $exception;
        }
    }

    /**
     * Shorten a line longer than maxOutputBytes, so even a single line keeps the response within it.
     *
     * Cut at a byte limit without splitting a multi-byte UTF-8 character; the start of the line,
     * with its timestamp and level, is kept.
     *
     * @param string $line
     * @return string
     */
    private function fitLine(string $line): string
    {
        if (strlen($line) <= $this->maxOutputBytes) {
            return $line;
        }

        return mb_strcut($line, 0, $this->maxOutputBytes, 'UTF-8');
    }

    /**
     * Drop the oldest lines until the content fits maxOutputBytes; the newest line is always kept,
     * shortened to maxOutputBytes if it is longer.
     *
     * @param string[] $lines oldest first
     * @return string
     */
    private function keepNewestWithinByteLimit(array $lines): string
    {
        $bytes = 0;
        $kept = [];
        for ($index = count($lines) - 1; $index >= 0; $index--) {
            $line = $this->fitLine($lines[$index]);
            $bytes += strlen($line) + 1;
            if ($kept && $bytes > $this->maxOutputBytes) {
                break;
            }
            $kept[] = $line;
        }

        return implode("\n", array_reverse($kept));
    }

    /**
     * @param string $line
     * @param int $startTs
     * @param int $endTs
     * @param string $timestampPattern
     * @return bool
     */
    private function isLineWithinDateRange(string $line, int $startTs, int $endTs, string $timestampPattern): bool
    {
        if (!preg_match($timestampPattern, $line, $matches)) {
            return false;
        }

        $lineTs = strtotime($matches[1]);
        return $lineTs !== false && $lineTs >= $startTs && $lineTs <= $endTs;
    }

    /**
     * @param string $content
     * @return string
     */
    private function compressString(string $content): string
    {
        // phpcs:ignore Magento2.Functions.DiscouragedFunction.Discouraged
        $compressed = gzdeflate($content, 9);
        if ($compressed === false) {
            $this->logger->warning('Failed to compress log output');
            return '';
        }

        $encoded = base64_encode($compressed);
        return rtrim(strtr($encoded, '+/', '-_'), '=');
    }
}
