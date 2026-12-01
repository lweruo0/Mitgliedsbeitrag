<?php
/**
 ***********************************************************************************************
 * Stornorechnungen (Tabelle <prefix>_plugin_membershipfee_cancellations)
 *
 * Eine Zeile je Stornorechnung: eigener Beleg mit eigener Nummer (2027-BS-0001, 2025-ADS-0001) zu einer
 * ausgestellten Rechnung, die selbst unveraendert bleibt. Welche Positionen storniert wurden, steht an den
 * Positionen (mfb_cancel_no). Siehe docs/konzept-stornorechnungen.md.
 *
 * @copyright The Admidio Team
 * @see https://www.admidio.org/
 * @license https://www.gnu.org/licenses/gpl-2.0.html GNU General Public License v2.0 only
 ***********************************************************************************************
 */

namespace Plugins\MembershipFee\classes\Invoices;

use Plugins\MembershipFee\classes\Bookings\BookingStore;

class CancellationStore
{
    /** Spalten, die ueber insert()/update() gesetzt werden duerfen */
    private const COLUMNS = array(
        'mfc_usr_id', 'mfc_kind', 'mfc_year', 'mfc_seq', 'mfc_number', 'mfc_invoice_no', 'mfc_date',
        'mfc_reason', 'mfc_amount', 'mfc_pdf_file'
    );

    private static bool $tableChecked = false;

    public static function table(): string
    {
        return TABLE_PREFIX . '_plugin_membershipfee_cancellations';
    }

    /**
     * Legt die Tabelle an (MySQL/MariaDB und PostgreSQL), falls sie fehlt.
     */
    public static function ensureTable(): void
    {
        global $gDb;

        if (self::$tableChecked) {
            return;
        }
        BookingStore::ensureTables();
        if ($gDb->queryPrepared('SELECT 1 FROM ' . self::table() . ' WHERE 1 = 0', array(), false) === false) {
            if (defined('DB_ENGINE') && DB_ENGINE === 'pgsql') {
                $gDb->queryPrepared('CREATE TABLE ' . self::table() . ' (
                    mfc_id                 serial        PRIMARY KEY,
                    mfc_org_id             integer       NOT NULL,
                    mfc_usr_id             integer       NOT NULL,
                    mfc_kind               varchar(2)    NOT NULL,
                    mfc_year               integer       NOT NULL,
                    mfc_seq                integer       NOT NULL,
                    mfc_number             varchar(20)   NOT NULL,
                    mfc_invoice_no         varchar(20)   NOT NULL,
                    mfc_date               date          NOT NULL,
                    mfc_reason             varchar(100),
                    mfc_amount             decimal(10,2) NOT NULL DEFAULT 0,
                    mfc_pdf_file           varchar(100),
                    mfc_usr_id_create      integer,
                    mfc_timestamp_create   timestamp     NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    mfc_usr_id_change      integer,
                    mfc_timestamp_change   timestamp
                )');
                $gDb->queryPrepared('CREATE UNIQUE INDEX ' . self::table() . '_uq_no ON ' . self::table() . ' (mfc_org_id, mfc_number)');
                $gDb->queryPrepared('CREATE UNIQUE INDEX ' . self::table() . '_uq_seq ON ' . self::table() . ' (mfc_org_id, mfc_year, mfc_kind, mfc_seq)');
                $gDb->queryPrepared('CREATE INDEX ' . self::table() . '_idx_invoice ON ' . self::table() . ' (mfc_org_id, mfc_invoice_no)');
            } else {
                $gDb->queryPrepared('CREATE TABLE ' . self::table() . ' (
                    mfc_id                 integer unsigned NOT NULL AUTO_INCREMENT,
                    mfc_org_id             integer unsigned NOT NULL,
                    mfc_usr_id             integer unsigned NOT NULL,
                    mfc_kind               varchar(2)    NOT NULL,
                    mfc_year               integer       NOT NULL,
                    mfc_seq                integer       NOT NULL,
                    mfc_number             varchar(20)   NOT NULL,
                    mfc_invoice_no         varchar(20)   NOT NULL,
                    mfc_date               date          NOT NULL,
                    mfc_reason             varchar(100),
                    mfc_amount             decimal(10,2) NOT NULL DEFAULT 0,
                    mfc_pdf_file           varchar(100),
                    mfc_usr_id_create      integer unsigned,
                    mfc_timestamp_create   timestamp     NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    mfc_usr_id_change      integer unsigned,
                    mfc_timestamp_change   timestamp     NULL DEFAULT NULL,
                    PRIMARY KEY (mfc_id),
                    UNIQUE INDEX uq_mfc_no (mfc_org_id, mfc_number),
                    UNIQUE INDEX uq_mfc_seq (mfc_org_id, mfc_year, mfc_kind, mfc_seq),
                    INDEX idx_mfc_invoice (mfc_org_id, mfc_invoice_no)
                ) ENGINE = InnoDB DEFAULT CHARACTER SET = utf8mb4 COLLATE = utf8mb4_unicode_ci');
            }
        }
        self::$tableChecked = true;
    }

    /**
     * Naechste laufende Nummer je Jahr und Buchungskreis.
     */
    public static function nextSeq(int $year, string $kind): int
    {
        global $gDb, $gCurrentOrgId;
        self::ensureTable();

        $max = $gDb->queryPrepared('SELECT MAX(mfc_seq) FROM ' . self::table() . ' WHERE mfc_org_id = ? AND mfc_year = ? AND mfc_kind = ?',
            array((int) $gCurrentOrgId, $year, $kind))->fetchColumn();
        return (int) $max + 1;
    }

    /**
     * @param array<string, mixed> $data
     * @return int|null neue ID, null wenn die Nummer inzwischen vergeben ist
     */
    public static function insert(array $data): ?int
    {
        global $gDb, $gCurrentOrgId;
        self::ensureTable();

        $columns = array('mfc_org_id', 'mfc_usr_id_create', 'mfc_timestamp_create');
        $values = array((int) $gCurrentOrgId, self::currentUserId(), DATETIME_NOW);
        foreach (self::COLUMNS as $column) {
            if (array_key_exists($column, $data)) {
                $columns[] = $column;
                $values[] = self::prepareValue($column, $data[$column]);
            }
        }
        $result = $gDb->queryPrepared('INSERT INTO ' . self::table() . ' (' . implode(', ', $columns) . ')
            VALUES (' . implode(', ', array_fill(0, count($columns), '?')) . ')', $values, false);
        if ($result === false) {
            return null;
        }
        return (int) $gDb->lastInsertId();
    }

    /**
     * Nur die Ablage (Dateiname) ist aenderbar; Nummer, Betrag und Datum bleiben wie vergeben.
     *
     * @param array<string, mixed> $data
     */
    public static function update(string $number, array $data): void
    {
        global $gDb, $gCurrentOrgId;
        self::ensureTable();

        if (!array_key_exists('mfc_pdf_file', $data)) {
            return;
        }
        $gDb->queryPrepared('UPDATE ' . self::table() . ' SET mfc_pdf_file = ?, mfc_usr_id_change = ?, mfc_timestamp_change = ?
            WHERE mfc_org_id = ? AND mfc_number = ?',
            array(self::prepareValue('mfc_pdf_file', $data['mfc_pdf_file']), self::currentUserId(), DATETIME_NOW, (int) $gCurrentOrgId, $number));
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function find(string $number): ?array
    {
        $rows = self::search(array('number' => $number));
        return $rows[0] ?? null;
    }

    /**
     * Stornorechnungen zu einer Rechnung, aelteste zuerst.
     *
     * @return list<array<string, mixed>>
     */
    public static function byInvoice(string $invoiceNo): array
    {
        return $invoiceNo === '' ? array() : self::search(array('invoice_no' => $invoiceNo));
    }

    /**
     * @param array{number?: string, invoice_no?: string, invoice_nos?: array<int, string>, usr_ids?: array<int, int>} $filter
     * @return list<array<string, mixed>>
     */
    public static function search(array $filter): array
    {
        global $gDb, $gCurrentOrgId;
        self::ensureTable();

        $sql = 'SELECT * FROM ' . self::table() . ' WHERE mfc_org_id = ?';
        $params = array((int) $gCurrentOrgId);
        if (!empty($filter['number'])) {
            $sql .= ' AND mfc_number = ?';
            $params[] = (string) $filter['number'];
        }
        if (!empty($filter['invoice_no'])) {
            $sql .= ' AND mfc_invoice_no = ?';
            $params[] = (string) $filter['invoice_no'];
        }
        foreach (array('invoice_nos' => 'mfc_invoice_no', 'usr_ids' => 'mfc_usr_id') as $key => $column) {
            if (isset($filter[$key]) && is_array($filter[$key])) {
                if (count($filter[$key]) === 0) {
                    return array();
                }
                $list = array_values($key === 'usr_ids' ? array_map('intval', $filter[$key]) : array_map('strval', $filter[$key]));
                $sql .= ' AND ' . $column . ' IN (' . implode(',', array_fill(0, count($list), '?')) . ')';
                $params = array_merge($params, $list);
            }
        }
        $sql .= ' ORDER BY mfc_date, mfc_id';

        $result = array();
        $statement = $gDb->queryPrepared($sql, $params);
        while ($row = $statement->fetch()) {
            foreach (array('mfc_id', 'mfc_org_id', 'mfc_usr_id', 'mfc_year', 'mfc_seq') as $column) {
                $row[$column] = (int) $row[$column];
            }
            $row['mfc_amount'] = round((float) $row['mfc_amount'], 2);
            $result[] = $row;
        }
        return $result;
    }

    /**
     * Daten der aktuellen Organisation entfernen; die Tabelle nur, wenn sie danach leer ist.
     *
     * @return bool true, wenn die Tabelle entfernt wurde
     */
    public static function removeDataOfCurrentOrganization(): bool
    {
        global $gDb, $gCurrentOrgId;

        if ($gDb->queryPrepared('SELECT 1 FROM ' . self::table() . ' WHERE 1 = 0', array(), false) === false) {
            return false;
        }
        $gDb->queryPrepared('DELETE FROM ' . self::table() . ' WHERE mfc_org_id = ?', array((int) $gCurrentOrgId));
        if ((int) $gDb->queryPrepared('SELECT COUNT(*) FROM ' . self::table())->fetchColumn() === 0) {
            $gDb->queryPrepared('DROP TABLE ' . self::table());
            return true;
        }
        return false;
    }

    /**
     * @param mixed $value
     * @return mixed
     */
    private static function prepareValue(string $column, $value)
    {
        if (($value === '' || $value === null) && in_array($column, array('mfc_reason', 'mfc_pdf_file'), true)) {
            return null;
        }
        if ($column === 'mfc_amount') {
            return number_format(round((float) $value, 2), 2, '.', '');
        }
        return $value;
    }

    private static function currentUserId(): ?int
    {
        if (isset($GLOBALS['gCurrentUser']) && is_object($GLOBALS['gCurrentUser'])) {
            $id = (int) $GLOBALS['gCurrentUser']->getValue('usr_id');
            return $id > 0 ? $id : null;
        }
        return null;
    }
}
