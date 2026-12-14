<?php

declare(strict_types=1);

namespace MySqlArchive;

/**
 * @addtogroup mysqlarchiv
 * @{
 *
 * @package       MySQLArchiv
 * @file          ValueBacklog.php
 * @author        Michael Tröger <nall4chan@gmail.com>
 * @copyright     2026 Michael Tröger
 * @license       Custom Non-Commercial Share-Alike License (see LICENSE)
 * @version       3.52
 */

/**
 * ValueBacklog
 *
 * Rückstand nicht geschriebener Werte als Liste komprimierter Blöcke (ältester zuerst).
 * Ohne Symcon-Abhängigkeit, das Modul speichert jeden Block in einem eigenen Instanz-Buffer.
 *
 * Aufbau eines Eintrags: [VariablenID, Wert, HatSichGeändert, Zeitstempel]
 */
class ValueBacklog
{
    /** Zielgröße eines Blocks in Byte. Klein gehalten, weil ein Block entpackt ein Vielfaches an Arbeitsspeicher belegt */
    public const BlockSize = 64000;

    /** Maximale Größe eines Blocks mit nur einem Eintrag, z.B. langer Text (Softlimit eines Instanz-Buffers: 256 kB) */
    public const MaxEntrySize = 256000;

    /** Maximale Größe aller Blöcke. Zusammen mit dem Eingangspuffer (256 kB) höchstens 1 MB je Instanz */
    public const MaxSize = 768000;

    /**
     * @param string[] $Blocks Komprimierte Blöcke, ältester zuerst
     */
    public function __construct(
        private array $Blocks = [],
        private readonly int $BlockSize = self::BlockSize,
        private readonly int $MaxSize = self::MaxSize
    ) {
        $this->Blocks = array_values(array_filter($Blocks, static fn ($Block) => is_string($Block) && ($Block !== '')));
    }

    /**
     * @return string[]
     */
    public function GetBlocks(): array
    {
        return $this->Blocks;
    }

    /**
     * @return bool True wenn kein Rückstand vorhanden ist.
     */
    public function IsEmpty(): bool
    {
        return $this->Blocks === [];
    }

    /**
     * Hängt Einträge an. Ist kein Platz mehr, werden die ältesten Blöcke verworfen.
     *
     * @param array $Entries
     * @return int Anzahl der verworfenen Einträge
     */
    public function Append(array $Entries): int
    {
        if ($Entries === []) {
            return 0;
        }
        $Last = array_key_last($this->Blocks);
        if ($Last !== null) {
            $Packed = self::Pack(self::Merge(self::Unpack($this->Blocks[$Last]), $Entries));
            if (strlen($Packed) <= $this->BlockSize) {
                $this->Blocks[$Last] = $Packed;
                return $this->DiscardOldest();
            }
        }
        $Entries = self::Merge([], $Entries);
        $Packed = self::Pack($Entries);
        if ((count($Entries) === 1) && (strlen($Packed) > self::MaxEntrySize)) {
            return 1; // Einzelner Wert ist zu groß für einen Buffer
        }
        if ((count($Entries) > 1) && (strlen($Packed) > $this->BlockSize)) {
            $Half = intdiv(count($Entries), 2);
            return $this->Append(array_slice($Entries, 0, $Half)) + $this->Append(array_slice($Entries, $Half));
        }
        $this->Blocks[] = $Packed;
        return $this->DiscardOldest();
    }

    /**
     * Liefert die Einträge des ältesten Blocks, ohne sie zu entfernen.
     *
     * @return array
     */
    public function First(): array
    {
        return $this->IsEmpty() ? [] : self::Unpack($this->Blocks[0]);
    }

    /**
     * Ersetzt den ältesten Block durch die noch nicht geschriebenen Einträge. Ein leeres Array entfernt ihn.
     *
     * @param array $Entries
     */
    public function ReplaceFirst(array $Entries): void
    {
        if ($Entries === []) {
            array_shift($this->Blocks);
            return;
        }
        $this->Blocks[0] = self::Pack($Entries);
    }

    /**
     * Verwirft die ältesten Blöcke, bis die maximale Größe eingehalten wird.
     *
     * @return int Anzahl der verworfenen Einträge
     */
    private function DiscardOldest(): int
    {
        $Discarded = 0;
        while ((count($this->Blocks) > 1) && (array_sum(array_map(strlen(...), $this->Blocks)) > $this->MaxSize)) {
            $Discarded += count(self::Unpack(array_shift($this->Blocks)));
        }
        return $Discarded;
    }

    /**
     * Fügt neue Einträge an vorhandene an.
     * Aufeinanderfolgende Aktualisierungen einer Variable ohne Wertänderung werden zusammengefasst. In der Datenbank
     * bleibt davon ohnehin nur der letzte Zeitstempel übrig (siehe WriteValue).
     *
     * @param array $Entries
     * @param array $New
     * @return array
     */
    private static function Merge(array $Entries, array $New): array
    {
        $LastIndex = [];
        foreach ($Entries as $Index => $Entry) {
            $LastIndex[$Entry[0]] = $Index;
        }
        foreach ($New as $Entry) {
            $Index = $LastIndex[$Entry[0]] ?? null;
            if (!$Entry[2] && ($Index !== null) && !$Entries[$Index][2]) {
                $Entries[$Index][3] = $Entry[3];
                continue;
            }
            $Entries[] = $Entry;
            $LastIndex[$Entry[0]] = array_key_last($Entries);
        }
        return $Entries;
    }

    /**
     * @param array $Entries
     * @return string
     */
    private static function Pack(array $Entries): string
    {
        return gzcompress(serialize($Entries), 1);
    }

    /**
     * @param string $Block
     * @return array Leeres Array bei einem defekten Block
     */
    private static function Unpack(string $Block): array
    {
        $Data = @gzuncompress($Block);
        if ($Data === false) {
            return [];
        }
        $Entries = @unserialize($Data, ['allowed_classes' => false]);
        return is_array($Entries) ? $Entries : [];
    }
}

/* @} */
