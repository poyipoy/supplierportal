<?php

namespace App\Services\LocalInvoice;

use OpenSpout\Reader\Exception\SharedStringNotFoundException;
use OpenSpout\Reader\XLSX\Manager\SharedStringsCaching\CachingStrategyFactoryInterface;
use OpenSpout\Reader\XLSX\Manager\SharedStringsCaching\CachingStrategyInterface;
use OpenSpout\Reader\XLSX\Manager\SharedStringsCaching\FileBasedStrategy;
use OpenSpout\Reader\XLSX\Manager\WorkbookRelationshipsManager;
use ZipArchive;

/**
 * Keeps the shared strings of a PO/GR workbook in memory when that is safe.
 *
 * OpenSpout budgets 12 KB per string, so a 70,000-row file falls back to its
 * file cache. That cache reloads a whole 10,000-string file whenever a cell
 * refers to another file, which costs minutes of CPU when GR numbers and
 * descriptions alternate. The real size of the part is the honest measure.
 */
final class ImportSharedStringsCacheFactory implements CachingStrategyFactoryInterface
{
    public const MAX_STRINGS = 500_000;

    public const MAX_BYTES = 64 * 1024 * 1024;

    /** `<si/>`, the shortest possible entry. */
    private const MIN_ENTRY_BYTES = 5;

    private const STRINGS_PER_FILE = 10_000;

    /** 'memory' or 'file': the last choice in this process, for the stage log. */
    public static ?string $lastChoice = null;

    public function __construct(private readonly string $path) {}

    public function createBestCachingStrategy(?int $sharedStringsUniqueCount, string $tempFolder): CachingStrategyInterface
    {
        // uniqueCount is written by whoever made the file. It only selects memory
        // when the real part can hold that many entries and stays under the ceiling.
        $bytes = $this->sharedStringsBytes();
        $inMemory = $sharedStringsUniqueCount !== null && $sharedStringsUniqueCount >= 0
            && $sharedStringsUniqueCount <= self::MAX_STRINGS
            && $sharedStringsUniqueCount * self::MIN_ENTRY_BYTES <= $bytes
            && $bytes <= self::MAX_BYTES;

        self::$lastChoice = $inMemory ? 'memory' : 'file';

        return $inMemory ? $this->memoryStrategy($tempFolder) : new FileBasedStrategy($tempFolder, self::STRINGS_PER_FILE);
    }

    private function sharedStringsBytes(): int
    {
        $part = ltrim((new WorkbookRelationshipsManager($this->path))->getSharedStringsXMLFilePath(), '/');
        $zip = new ZipArchive;
        if ($zip->open($this->path, ZipArchive::RDONLY) !== true) {
            return 0;
        }
        try {
            return (int) ($zip->statName($part)['size'] ?? 0);
        } finally {
            $zip->close();
        }
    }

    /**
     * Grows with the strings actually read, so an overstated uniqueCount reserves
     * nothing. A file that holds more strings than it declared moves to the file
     * cache at the same ceiling instead of growing without a bound.
     */
    private function memoryStrategy(string $tempFolder): CachingStrategyInterface
    {
        return new class($tempFolder, self::MAX_STRINGS, self::STRINGS_PER_FILE) implements CachingStrategyInterface
        {
            private array $strings = [];

            private ?FileBasedStrategy $overflow = null;

            public function __construct(private readonly string $tempFolder, private readonly int $limit, private readonly int $perFile) {}

            public function addStringForIndex(string $sharedString, int $sharedStringIndex): void
            {
                if ($sharedStringIndex < $this->limit) {
                    $this->strings[$sharedStringIndex] = $sharedString;

                    return;
                }
                $this->overflow ??= new FileBasedStrategy($this->tempFolder, $this->perFile);
                $this->overflow->addStringForIndex($sharedString, $sharedStringIndex);
            }

            public function closeCache(): void
            {
                $this->overflow?->closeCache();
            }

            public function getStringAtIndex(int $sharedStringIndex): string
            {
                return $this->strings[$sharedStringIndex] ?? $this->overflow?->getStringAtIndex($sharedStringIndex)
                    ?? throw new SharedStringNotFoundException("Shared string not found for index: {$sharedStringIndex}");
            }

            public function clearCache(): void
            {
                $this->strings = [];
                $this->overflow?->clearCache();
                $this->overflow = null;
            }
        };
    }
}
