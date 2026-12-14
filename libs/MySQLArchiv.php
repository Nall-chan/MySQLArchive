<?php

declare(strict_types=1);

namespace MySqlArchive;

/** MySQL Fehlernummer: Tabelle existiert nicht */
const TableNotFoundError = 1146;

/** MySQL Fehlernummern des Servers bei beendeter Verbindung (Server fährt herunter, Verbindung getrennt) */
const ConnectionLostErrors = [1053, 1927];

use mysqli_result;

eval('namespace MySqlArchive {?>' . file_get_contents(__DIR__ . '/../libs/helper/BufferHelper.php') . '}');
eval('namespace MySqlArchive {?>' . file_get_contents(__DIR__ . '/../libs/helper/DebugHelper.php') . '}');

/**
 * @addtogroup mysqlarchiv
 * @{
 *
 * @package       MySQLArchiv
 * @file          module.php
 * @author        Michael Tröger <nall4chan@gmail.com>
 * @copyright     2026 Michael Tröger
 * @license       Custom Non-Commercial Share-Alike License (see LICENSE)
 * @version       3.52
 */
trait Database
{
    /** @var ?\mysqli $DB */
    private ?\mysqli $DB = null;

    /** @var bool $isConnected */
    private bool $isConnected = false;

    /**
     * IsOpen
     *
     * @return bool True wenn die Verbindung durch den Nutzer aktiviert und ein Host eingetragen ist.
     */
    protected function IsOpen(): bool
    {
        return $this->ReadPropertyBoolean('Open') && ($this->ReadPropertyString('Host') != '');
    }

    /**
     * Login
     *
     * Bewusst keine persistente Verbindung ('p:'): Symcon gibt die PHP-Umgebung unbenutzter Threads wieder frei,
     * persistente Verbindungen können dabei auf dem Server offen bleiben, bis dieser keine weiteren mehr annimmt.
     *
     * @param  int $ReadTimeout Maximale Wartezeit auf eine Antwort in Sekunden, 0 = Standard von PHP
     * @return bool
     */
    protected function Login(int $ReadTimeout = 0): bool
    {
        /** @var array $_IPS */
        if (!$this->IsOpen()) {
            return false;
        }
        if (!$this->isConnected) {
            $this->SendDebug('Connect [' . $_IPS['THREAD'] . ']', 'Start ' . sprintf('%.3f', ((microtime(true) - $this->Runtime) * 1000)) . ' ms', 0);
            $this->DB = mysqli_init();
            $this->DB->options(MYSQLI_OPT_CONNECT_TIMEOUT, 2);
            if ($ReadTimeout > 0) {
                $this->DB->options(MYSQLI_OPT_READ_TIMEOUT, $ReadTimeout);
            }
            // Warnung unterdrücken, der Aufrufer meldet connect_error.
            @$this->DB->real_connect($this->ReadPropertyString('Host'), $this->ReadPropertyString('Username'), $this->ReadPropertyString('Password'));
            if ($this->DB->connect_errno == 0) {
                $this->isConnected = true;
                $this->SendDebug('Login [' . $_IPS['THREAD'] . ']', sprintf('%.3f', ((microtime(true) - $this->Runtime) * 1000)) . ' ms', 0);
                return true;
            }
            return false;
        }
        return true;
    }

    /**
     * GetQuotedDatabase
     *
     * Liefert den Datenbanknamen als korrekt gequoteten SQL-Bezeichner (Backticks).
     *
     * @return string
     */
    protected function GetQuotedDatabase(): string
    {
        return '`' . str_replace('`', '``', $this->ReadPropertyString('Database')) . '`';
    }

    /**
     * CreateDB
     *
     * @return bool
     */
    protected function CreateDB(): bool|\mysqli_result
    {
        if ($this->isConnected) {
            return $this->DB->query('CREATE DATABASE ' . $this->GetQuotedDatabase());
        }
        return false;
    }

    /**
     * SelectDB
     *
     * @return bool
     */
    protected function SelectDB(): bool
    {
        if ($this->isConnected) {
            return $this->DB->select_db($this->ReadPropertyString('Database'));
        }
        return false;
    }

    /**
     * Logout
     *
     * @return bool
     */
    protected function Logout(): bool
    {
        if ($this->isConnected) {
            $this->isConnected = false;
            return $this->DB->close();
        }
        return false;
    }

    /**
     * IsConnectionLost
     *
     * @return bool True wenn die letzte Abfrage an der Verbindung und nicht an der Abfrage selbst gescheitert ist.
     */
    protected function IsConnectionLost(): bool
    {
        $Error = $this->GetLastErrorNumber();
        return (($Error >= 2000) && ($Error < 3000)) || in_array($Error, \MySqlArchive\ConnectionLostErrors, true);
    }

    /**
     * GetLastError
     *
     * @return string Fehlertext der letzten Abfrage
     */
    protected function GetLastError(): string
    {
        return $this->DB->error;
    }

    /**
     * GetLastErrorNumber
     *
     * @return int Fehlernummer der letzten Abfrage, 0 = kein Fehler
     */
    protected function GetLastErrorNumber(): int
    {
        return $this->DB->errno;
    }

    /**
     * TableExists
     *
     * @param  int $VarId
     * @return bool
     */
    protected function TableExists(int $VarId): bool
    {
        if (!$this->isConnected) {
            return false;
        }
        $query = 'SHOW TABLES IN ' . $this->GetQuotedDatabase() . " LIKE 'var" . (string) $VarId . "';";
        $result = $this->DB->query($query);
        return ($result instanceof mysqli_result) && ($result->num_rows != 0);
    }

    /**
     * CreateTable
     *
     * @param  int $VarId
     * @param  int $VarTyp
     * @return bool
     */
    protected function CreateTable(int $VarId, int $VarTyp): bool|mysqli_result
    {
        if (!$this->isConnected) {
            return false;
        }
        switch ($VarTyp) {
            case VARIABLETYPE_INTEGER:
                $Typ = 'value INT SIGNED, ';
                break;
            case VARIABLETYPE_FLOAT:
                $Typ = 'value REAL, ';
                break;
            case VARIABLETYPE_BOOLEAN:
                $Typ = 'value BIT(1), ';
                break;
            case VARIABLETYPE_STRING:
                $Typ = 'value MEDIUMBLOB, ';
                break;
            default:
                return false;
        }
        $query = 'CREATE TABLE var' . (string) $VarId . ' (id BIGINT(20) UNSIGNED AUTO_INCREMENT PRIMARY KEY, ' . $Typ . 'timestamp DATETIME);';
        $result = $this->DB->query($query);
        $this->SendDebug('CreateTable', $result, 0);
        return $result;
    }

    /**
     * RenameTable
     *
     * @param  int $OldVariableID
     * @param  int $NewVariableID
     * @return bool
     */
    protected function RenameTable(int $OldVariableID, int $NewVariableID): bool|\mysqli_result
    {
        if (!$this->isConnected) {
            return false;
        }
        $query = 'RENAME TABLE ' . $this->GetQuotedDatabase() . '.var' . (string) $OldVariableID . ' TO ' . $this->GetQuotedDatabase() . '.var' . (string) $NewVariableID . ';';
        $result = $this->DB->query($query);
        $this->SendDebug('RenameTable', $result, 0);
        return $result;
    }

    /**
     * DeleteTable
     *
     * @param  int $VariableID
     * @return bool
     */
    protected function DeleteTable(int $VariableID): bool|\mysqli_result
    {
        if (!$this->isConnected) {
            return false;
        }
        $query = 'DROP TABLE ' . $this->GetQuotedDatabase() . '.var' . (string) $VariableID . ';';
        $result = $this->DB->query($query);
        $this->SendDebug('DeleteTable', $result, 0);
        return $result;
    }

    /**
     * DeleteData
     *
     * @param  int $VariableID
     * @param  int $Startzeit
     * @param  int $Endzeit
     * @return false
     */
    protected function DeleteData(int $VariableID, int $Startzeit, int $Endzeit): false|int
    {
        if (!$this->isConnected) {
            return false;
        }
        $query = 'DELETE FROM var' . (string) $VariableID . ' WHERE ((timestamp >= from_unixtime(' . (string) $Startzeit . ')) and (timestamp <= from_unixtime(' . (string) $Endzeit . ')));';
        $result = $this->DB->query($query);
        if ($result) {
            $result = $this->DB->affected_rows;
        }
        return $result;
    }

    /**
     * GetLoggedData
     *
     * @param  int $VariableID
     * @param  int $Startzeit
     * @param  int $Endzeit
     * @param  int $Limit
     * @return false
     */
    protected function GetLoggedData(int $VariableID, int $Startzeit, int $Endzeit, int $Limit): false|array
    {
        if (!$this->isConnected) {
            return false;
        }

        $query = 'SELECT  unix_timestamp(timestamp) AS \'TimeStamp\', value AS \'Value\' ' .
                'FROM  var' . (string) $VariableID . ' ' .
                'WHERE  ((timestamp >= from_unixtime(' . (string) $Startzeit . ')) ' .
                'and (timestamp <= from_unixtime(' . (string) $Endzeit . '))) ' .
                'ORDER BY timestamp DESC ' .
                'LIMIT ' . (string) $Limit;
        $result = $this->DB->query($query);
        return $result->fetch_all(MYSQLI_ASSOC);
    }

    /**
     * GetLoggedDataTyp
     *
     * @param  int $VariableID
     * @return false
     */
    protected function GetLoggedDataTyp(int $VariableID): false|int
    {
        $query = 'SELECT DATA_TYPE FROM INFORMATION_SCHEMA.COLUMNS ' .
                "WHERE ((TABLE_NAME = 'var" . (string) $VariableID . "') AND (COLUMN_NAME = 'value'))";
        $result = $this->DB->query($query);
        if ($result->num_rows == 0) {
            return false;
        }
        switch (strtolower($result->fetch_row()[0])) {
            case 'double':
            case 'real':
                return VARIABLETYPE_FLOAT;
            case 'int':
                return VARIABLETYPE_INTEGER;
            case 'bit':
                return VARIABLETYPE_BOOLEAN;
            default:
                return VARIABLETYPE_STRING;
        }
    }

    /**
     * GetAggregatedData
     *
     * @param  int $VariableID
     * @param  int $Typ
     * @param  int $Startzeit
     * @param  int $Endzeit
     * @param  int $Limit
     * @return array
     */
    protected function GetAggregatedData(int $VariableID, int $Typ, int $Startzeit, int $Endzeit, int $Limit): array
    {
        switch ($Typ) {
            case 0:
                $Time = 10000;
                $Half = 3000;
                break;
            case 1:
                // YYMMDDhhmmss
                $Time = 1000000;
                $Half = 120000;
                break;
            case 2:
                // YYMMDDhhmmss
                $Time = 7000000;
                $Half = 350000;
                break;
            case 3:
                //    YYMMDDhhmmss
                $Time = 100000000;
                $Half = 15000000;
                break;
            case 4:
                //     YYMMDDhhmmss
                $Time = 10000000000;
                $Half = 600000000;
                break;
            case 5: //5 min
                $Time = 500;
                $Half = 230;
                break;
            case 6: //1 min
                $Time = 100;
                $Half = 30;
                break;
        }
        $query = "SELECT MIN(value) AS 'Min', MAX(value) AS 'Max', AVG(value) AS 'Avg', " .
                'UNIX_TIMESTAMP(convert((min(timestamp) div ' . $Time . ')*' . $Time . ' + ' . $Half . ', datetime)) ' .
                "as 'TimeStamp' FROM var" . (string) $VariableID . ' ' .
                'WHERE timestamp BETWEEN from_unixtime(' . (string) $Startzeit . ') ' .
                'AND from_unixtime(' . (string) $Endzeit . ') GROUP BY timestamp div ' . $Time . ' ' .
                "ORDER BY 'TimeStamp' DESC " .
                'LIMIT ' . (string) $Limit;
        $result = $this->DB->query($query);
        return $result->fetch_all(MYSQLI_ASSOC);
    }

    /**
     * GetVariableTables
     *
     * @return array
     */
    protected function GetVariableTables(): array
    {
        if (!$this->isConnected) {
            return [];
        }
        $query = "SELECT substr(TABLE_NAME,4) AS VariableID FROM information_schema.TABLES WHERE table_schema = '" . $this->DB->real_escape_string($this->ReadPropertyString('Database')) . "' AND TABLE_NAME REGEXP '^var[0-9]+$' ORDER BY CAST(substr(TABLE_NAME,4) AS UNSIGNED) ASC";
        $result = $this->DB->query($query);
        if ($result === false) {
            return [];
        }
        $Result = $result->fetch_all(MYSQLI_ASSOC);
        foreach ($Result as &$Item) {
            $Item['VariableID'] = (int) $Item['VariableID'];
        }
        return $Result;
    }

    /**
     * GetSummary
     *
     * @param  int $VariableId
     * @return false
     */
    protected function GetSummary(int $VariableId): false|array
    {
        if (!$this->isConnected) {
            return false;
        }
        $query = 'SELECT unix_timestamp(MIN(timestamp)) AS "TimeStamp" FROM var' . (string) $VariableId . ';';
        $mysql_result = $this->DB->query($query);
        if ($mysql_result === false) {
            return false;
        }
        $Result = [];
        if ($mysql_result->num_rows == 0) {
            return false;
        }
        $Result['FirstTimestamp'] = (int) $mysql_result->fetch_row()[0];
        $query = 'SELECT unix_timestamp(MAX(timestamp)) AS "TimeStamp" FROM var' . (string) $VariableId . ';';
        $mysql_result = $this->DB->query($query);
        $Result['LastTimestamp'] = (int) $mysql_result->fetch_row()[0];
        $query = "SELECT count(*) AS 'Count' " .
                'FROM  var' . (string) $VariableId . ' ';
        $mysql_result = $this->DB->query($query);
        $Result['Count'] = (int) $mysql_result->fetch_row()[0];
        $query = "SELECT data_length AS 'Size' " .
                'FROM information_schema.TABLES ' .
                "WHERE table_schema = '" . $this->DB->real_escape_string($this->ReadPropertyString('Database')) . "' " .
                "AND table_name = 'var" . (string) $VariableId . "' ";
        $mysql_result = $this->DB->query($query);
        $Result['Size'] = (int) $mysql_result->fetch_row()[0];
        return $Result;
    }

    /**
     * WriteValue
     *
     * @param  mixed $Variable
     * @param  mixed $NewValue
     * @param  mixed $HasChanged
     * @param  mixed $Timestamp
     * @return bool
     */
    protected function WriteValue($Variable, $NewValue, $HasChanged, $Timestamp): bool
    {
        if (!$HasChanged) {
            $query = 'SELECT id,value FROM var' . $Variable . ' ORDER BY timestamp DESC LIMIT 2';
            $result = $this->DB->query($query);
            if ($result === false) {
                // Fehlende Tabelle (1146) meldet der Aufrufer nicht, er legt sie an und wiederholt.
                if (($this->GetLastErrorNumber() !== \MySqlArchive\TableNotFoundError) && !$this->IsConnectionLost()) {
                    echo $this->DB->error;
                }
                return false;
            }

            if ($result->num_rows === 2) {
                $ids = $result->fetch_all(MYSQLI_ASSOC);
                if ($ids[0]['value'] === $ids[1]['value']) {
                    $query = 'UPDATE var' . $Variable . ' SET timestamp=from_unixtime(' . $Timestamp . ') WHERE id=' . $ids[0]['id'];
                    $result = $this->DB->query($query);
                    if ($result === false) {
                        if (!$this->IsConnectionLost()) {
                            echo $this->DB->error;
                        }
                        return false;
                    }
                    return true;
                }
            }
        }
        $query = 'INSERT INTO var' . $Variable . ' (value,timestamp) VALUES(' . $NewValue . ',from_unixtime(' . $Timestamp . '));';
        $result = $this->DB->query($query);
        if ($result === false) {
            if (($this->GetLastErrorNumber() !== \MySqlArchive\TableNotFoundError) && !$this->IsConnectionLost()) {
                echo $this->DB->error;
            }
            return false;
        }
        return true;
    }
}

trait VariableWatch
{
    /**
     * Unregistriert eine Überwachung einer Variable.
     *
     * @param int $VarId IPS-ID der Variable.
     */
    protected function UnregisterVariableWatch($VarId)
    {
        if ($VarId == 0) {
            return;
        }

        $this->SendDebug('UnregisterVM', $VarId, 0);
        $this->UnregisterMessage($VarId, VM_DELETE);
        $this->UnregisterMessage($VarId, VM_UPDATE);
        $this->UnregisterReference($VarId);
    }

    /**
     * Registriert eine Überwachung einer Variable.
     * Wertänderungen werden nur bei aktivierter Verbindung empfangen.
     *
     * @param int $VarId IPS-ID der Variable.
     */
    protected function RegisterVariableWatch(int $VarId)
    {
        if ($VarId == 0) {
            return;
        }
        $this->SendDebug('RegisterVM', $VarId, 0);
        $this->RegisterReference($VarId);
        $this->RegisterMessage($VarId, VM_DELETE);
        if ($this->IsOpen()) {
            $this->RegisterMessage($VarId, VM_UPDATE);
        }
    }
}

/* @} */
