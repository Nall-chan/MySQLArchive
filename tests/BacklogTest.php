<?php

declare(strict_types=1);

include_once __DIR__ . '/stubs/autoload.php';
include_once __DIR__ . '/../ArchiveControlMySQL/module.php';

use MySqlArchive\ValueBacklog;
use PHPUnit\Framework\TestCase;

/**
 * Ersatz für mysqli: merkt sich geschriebene Werte, Verbindungsabbruch nach einer Anzahl von INSERTs einstellbar.
 */
class BacklogFakeMysqli extends mysqli
{
    /** @var string[] Abgeschlossene INSERTs */
    public array $Inserts = [];

    /** @var string[] INSERTs der offenen Transaktion */
    public array $Pending = [];
    public bool $InTransaction = false;

    /** @var int Anzahl INSERTs bis zum Verbindungsabbruch, -1 = nie */
    public int $FailAfter = -1;
    public bool $IsLost = false;

    public function __construct()
    {
        // Bewusst ohne parent::__construct(): keine echte Verbindung.
    }

    public function query(string $query, int $result_mode = MYSQLI_STORE_RESULT): mysqli_result|bool
    {
        if ($this->FailAfter === 0) {
            $this->IsLost = true;
            $this->Pending = [];
            return false;
        }
        $this->FailAfter--;
        if ($this->InTransaction) {
            $this->Pending[] = $query;
        } else {
            $this->Inserts[] = $query;
        }
        return true;
    }

    public function begin_transaction(int $flags = 0, ?string $name = null): bool
    {
        $this->InTransaction = true;
        return true;
    }

    public function commit(int $flags = 0, ?string $name = null): bool
    {
        array_push($this->Inserts, ...$this->Pending);
        $this->Pending = [];
        $this->InTransaction = false;
        return true;
    }
}

/**
 * Testmodul ohne echte Verbindung.
 */
class BacklogTestModule extends ArchiveControlMySQL
{
    public bool $Reachable = true;
    public int $Logins = 0;
    public ?Closure $OnLogin = null;
    public ?BacklogFakeMysqli $Fake = null;

    public function ResetRetryTime(): void
    {
        $this->RetryTime = 1;
    }

    public function GetState(): array
    {
        return ['Retry' => $this->RetryTime, 'Blocks' => $this->BacklogCount, 'Buffer' => count($this->Buffer), 'Writer' => $this->WriterSince];
    }

    public function SetWriterSince(int $Time): void
    {
        $this->WriterSince = $Time;
    }

    public function SetVariablesAttribute(array $Variables): void
    {
        $this->WriteAttributeString('Variables', json_encode($Variables));
        $this->Vars = array_column($Variables, 'IgnoreZeros', 'VariableId');
    }

    public function CallListRow(int $VariableID, bool $UseDB, bool $HasTable): array
    {
        $Call = fn () => $this->GetListRow($VariableID, false, false, $UseDB, $HasTable);
        return Closure::bind($Call, $this, ArchiveControlMySQL::class)();
    }

    protected function Login(int $ReadTimeout = 0): bool
    {
        $this->Logins++;
        $Fake = $this->Fake;
        $Fake->IsLost = false;
        $Fake->InTransaction = false;
        $Set = function () use ($Fake): void
        {
            $this->DB = $Fake;
        };
        Closure::bind($Set, $this, ArchiveControlMySQL::class)();
        if ($this->OnLogin) {
            ($this->OnLogin)();
        }
        return $this->Reachable;
    }

    protected function SelectDB(): bool
    {
        return true;
    }

    protected function Logout(): bool
    {
        return true;
    }

    protected function GetLastErrorNumber(): int
    {
        return $this->Fake->IsLost ? 2006 : 0;
    }

    protected function GetLastError(): string
    {
        return $this->Fake->IsLost ? 'gone away' : '';
    }
}

/**
 * Tests des Puffers für nicht geschriebene Werte.
 */
class BacklogTest extends TestCase
{
    private int $InstanceID;
    private int $VariableID;

    protected function setUp(): void
    {
        IPS\Kernel::reset();
        parent::setUp();
        // $_IPS ist nur in Symcon ein Superglobal, die Warnungen dazu aus den Debug-Ausgaben ignorieren.
        set_error_handler(static function (int $Level, string $Message): bool
        {
            return str_contains($Message, '$_IPS') || str_contains($Message, 'array offset on null');
        }, E_WARNING);
        $this->VariableID = IPS_CreateVariable(VARIABLETYPE_INTEGER);
        $this->InstanceID = IPS\ObjectManager::registerObject(OBJECTTYPE_INSTANCE);
        IPS\InstanceManager::createInstance($this->InstanceID, [
            'ModuleID'   => '{FDCB334A-AFFF-4785-9596-D380252CEE4E}',
            'ModuleName' => 'Archive Control MySQL',
            'ModuleType' => MODULETYPE_DEVICE,
            'Class'      => BacklogTestModule::class
        ]);
        $Module = $this->Module();
        $Module->Fake = new BacklogFakeMysqli();
        $Module->Vars = [$this->VariableID => false];
        IPS_SetProperty($this->InstanceID, 'Host', 'localhost');
        $Module->ApplyChanges();
        $Module->Vars = [$this->VariableID => false];
        $Module->Logins = 0;
    }

    protected function tearDown(): void
    {
        restore_error_handler();
        parent::tearDown();
    }

    public function testBacklogKeepsOrderAndContent(): void
    {
        $Backlog = new ValueBacklog();
        $Entries = [[1, 1.5, true, 10], [2, "Text\x00\xff", true, 11], [1, false, true, 12]];
        $this->assertSame(0, $Backlog->Append($Entries));
        $Backlog = new ValueBacklog($Backlog->GetBlocks());
        $this->assertSame($Entries, $Backlog->First());
        $Backlog->ReplaceFirst(array_slice($Entries, 2));
        $this->assertSame([[1, false, true, 12]], $Backlog->First());
        $Backlog->ReplaceFirst([]);
        $this->assertTrue($Backlog->IsEmpty());
    }

    public function testBacklogMergesUnchangedUpdates(): void
    {
        $Backlog = new ValueBacklog();
        $Backlog->Append([[1, 5, true, 10], [1, 5, false, 11], [2, 7, true, 11], [1, 5, false, 12]]);
        $Backlog->Append([[1, 5, false, 13], [1, 6, true, 14], [1, 6, false, 15]]);
        $this->assertSame(
            [[1, 5, true, 10], [1, 5, false, 13], [2, 7, true, 11], [1, 6, true, 14], [1, 6, false, 15]],
            $Backlog->First()
        );
    }

    public function testBacklogDiscardsOldestAndRespectsLimit(): void
    {
        $Backlog = new ValueBacklog([], 2000, 10000);
        $Discarded = 0;
        for ($i = 0; $i < 200; $i++) {
            $Discarded += $Backlog->Append([[$i, bin2hex(random_bytes(100)), true, $i]]);
        }
        $this->assertLessThanOrEqual(10000, array_sum(array_map('strlen', $Backlog->GetBlocks())));
        $this->assertGreaterThan(0, $Discarded);
        $this->assertSame($Discarded, $Backlog->First()[0][0], 'Die ältesten Werte müssen verworfen werden');
    }

    public function testBacklogDiscardsTooLargeValue(): void
    {
        $Backlog = new ValueBacklog();
        $this->assertSame(1, $Backlog->Append([[1, 1, true, 1], [1, random_bytes(300000), true, 2]]));
        $this->assertSame([[1, 1, true, 1]], $Backlog->First());
    }

    public function testBacklogWithBrokenBlock(): void
    {
        $this->assertSame([], (new ValueBacklog(['kaputt']))->First());
    }

    public function testValuesAreKeptWhileDatabaseIsNotReachable(): void
    {
        $Module = $this->Module();
        $Module->Reachable = false;
        $this->Send(1, 3);
        $this->LogData();
        $State = $Module->GetState();
        $this->assertGreaterThan(time(), $State['Retry']);
        $this->assertSame([1, 0, 0], [$State['Blocks'], $State['Buffer'], $State['Writer']]);

        // Vor Ablauf der Wartezeit kein weiterer Verbindungsversuch
        $this->Send(4, 5);
        $this->LogData();
        $this->assertSame(1, $Module->Logins);

        $Module->Reachable = true;
        $Module->ResetRetryTime();
        $this->Send(6, 6);
        $this->LogData();
        $this->assertSame([1, 2, 3, 4, 5, 6], $this->WrittenValues());
        $this->assertSame(['Retry' => 0, 'Blocks' => 0, 'Buffer' => 0, 'Writer' => 0], $Module->GetState());
    }

    public function testConnectionLostWhileWritingLosesAndDuplicatesNothing(): void
    {
        $Module = $this->Module();
        $Module->Fake->FailAfter = 250; // zweite Transaktion bricht ab
        $this->Send(1, 450);
        $this->LogData();
        $this->assertSame(range(1, 200), $this->WrittenValues());
        $this->assertSame(1, $Module->GetState()['Blocks']);

        $Module->Fake->FailAfter = -1;
        $Module->ResetRetryTime();
        $this->LogData();
        $this->assertSame(range(1, 450), $this->WrittenValues());
    }

    public function testOnlyOneWriter(): void
    {
        $Module = $this->Module();
        $this->Send(1, 1);
        $Module->SetWriterSince(time());
        $this->LogData();
        $this->assertSame(0, $Module->Logins);
        // Abgebrochener Thread darf nicht dauerhaft blockieren
        $Module->SetWriterSince(time() - 120);
        $this->LogData();
        $this->assertSame([1], $this->WrittenValues());
    }

    public function testReactivatedVariableIsLogged(): void
    {
        $Module = $this->Module();
        $Module->SetVariablesAttribute([['VariableId' => $this->VariableID, 'Active' => true, 'IgnoreZeros' => true]]);
        $Module->SetLoggingStatus($this->VariableID, false);
        $this->assertFalse($Module->GetLoggingStatus($this->VariableID));
        $Module->SetLoggingStatus($this->VariableID, true);
        $this->assertSame([$this->VariableID => true], $Module->Vars, 'Option IgnoreZeros muss erhalten bleiben');
    }

    public function testDisabledConnectionDiscardsAndIgnoresValues(): void
    {
        $Module = $this->Module();
        $this->Send(1, 2);
        IPS_SetProperty($this->InstanceID, 'Open', false);
        $Module->ApplyChanges();
        $this->LogData();
        $this->assertSame(IS_INACTIVE, IPS_GetInstance($this->InstanceID)['InstanceStatus']);
        $this->Send(3, 4);
        $this->assertSame(0, $Module->Logins);
        $this->assertSame(['Retry' => 0, 'Blocks' => 0, 'Buffer' => 0, 'Writer' => 0], $Module->GetState());

        IPS_SetProperty($this->InstanceID, 'Open', true);
        $Module->ApplyChanges();
        $Module->Vars = [$this->VariableID => false];
        $this->Send(5, 5);
        $this->LogData();
        $this->assertSame([5], $this->WrittenValues());
    }

    public function testApplyChangesKeepsValuesUnlessHostChanges(): void
    {
        $Module = $this->Module();
        $Module->Reachable = false;
        $this->Send(1, 3);
        $this->LogData();
        $this->Send(4, 4);
        $Module->Reachable = true;
        IPS_SetProperty($this->InstanceID, 'Username', 'neu');
        $Module->ApplyChanges();
        $this->assertSame(1, $Module->GetState()['Blocks']);
        $this->assertSame(1, $Module->GetState()['Buffer']);
        $Module->Vars = [$this->VariableID => false];
        $this->LogData();
        $this->assertSame([1, 2, 3, 4], $this->WrittenValues());

        $Module->Reachable = false;
        $this->Send(5, 6);
        $this->LogData();
        $this->assertSame(1, $Module->GetState()['Blocks']);
        IPS_SetProperty($this->InstanceID, 'Host', 'neuerhost');
        ob_start();
        $Module->ApplyChanges();
        ob_end_clean();
        $this->assertSame(['Retry' => 0, 'Blocks' => 0, 'Buffer' => 0, 'Writer' => 0], $Module->GetState());
    }

    public function testRunningWriterDoesNotRestoreDiscardedValues(): void
    {
        $Module = $this->Module();
        $Module->Reachable = false;
        $this->Send(1, 3);
        // Während des Verbindungsversuches wird der Host geändert und danach ein neuer Wert empfangen.
        $Module->OnLogin = function () use ($Module): void
        {
            $Module->OnLogin = null;
            $Module->Reachable = true;
            IPS_SetProperty($this->InstanceID, 'Host', 'neuerhost');
            $Module->ApplyChanges();
            $Module->Vars = [$this->VariableID => false];
            $this->Send(4, 4);
            $Module->Reachable = false;
        };
        $this->LogData();
        $this->assertSame(0, $Module->GetState()['Blocks']);
        $Module->Reachable = true;
        $this->LogData();
        $this->assertSame([4], $this->WrittenValues());
    }

    public function testListRowColors(): void
    {
        $Module = $this->Module();
        $this->assertArrayNotHasKey('rowColor', $Module->CallListRow($this->VariableID, true, true));
        $this->assertSame('#FFFFC0', $Module->CallListRow(59999, true, true)['rowColor']);
        $this->assertSame('#FFC0C0', $Module->CallListRow(59999, true, false)['rowColor']);
        $this->assertSame('#FFFFC0', $Module->CallListRow(59999, false, false)['rowColor'], 'Ohne Verbindung ist der Datenbestand unbekannt');
    }

    public function testNoPersistentConnection(): void
    {
        $this->assertStringNotContainsString("real_connect('p:'", file_get_contents(__DIR__ . '/../libs/MySQLArchiv.php'));
    }

    private function Module(): BacklogTestModule
    {
        return IPS\InstanceManager::getInstanceInterface($this->InstanceID);
    }

    private function Send(int $From, int $To): void
    {
        for ($Value = $From; $Value <= $To; $Value++) {
            $this->Module()->MessageSink(time(), $this->VariableID, VM_UPDATE, [$Value, true, $Value - 1, 1797150000 + $Value]);
        }
    }

    private function LogData(): void
    {
        ob_start();
        $this->Module()->RequestAction('LogData', '');
        ob_end_clean();
    }

    /**
     * @return int[]
     */
    private function WrittenValues(): array
    {
        return array_map(static fn ($Query) => (int) preg_replace('/^.*VALUES\((-?\d+),.*$/', '$1', $Query), $this->Module()->Fake->Inserts);
    }
}
