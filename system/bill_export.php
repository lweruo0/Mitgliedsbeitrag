<?php
/**
 ***********************************************************************************************
 * Modul bill_export fuer das Admidio-Plugin Mitgliedsbeitrag
 *
 * @copyright The Admidio Team
 * @see https://www.admidio.org/
 * @license https://www.gnu.org/licenses/gpl-2.0.html GNU General Public License v2.0 only
 *
 * Parameters:  none
 *
 ***********************************************************************************************
 */

use Admidio\Infrastructure\Utils\FileSystemUtils;
use Admidio\Infrastructure\Exception;
use Admidio\Users\Entity\User;
use Plugins\MembershipFee\classes\Config\ConfigTable;
use Plugins\MembershipFee\classes\Bookings\CollectionScope;

require_once(__DIR__ . '/../../../system/common.php');
require_once(__DIR__ . '/common_function.php');

// Buchungskreis (Mitgliedsbeitrag oder Arbeitsdienst), siehe mf_collection_scope()
$mfScope = mf_collection_scope();

// only authorized user are allowed to start this module
if (!isUserAuthorized())
{
    throw new Exception('SYS_NO_RIGHTS');   
}

$pPreferences = new ConfigTable();
$pPreferences->read();

$user = new User($gDb, $gProfileFields);

// initialize some special mode parameters
$separator    = '';
$valueQuotes  = '';
$charset      = '';
$csvStr       = '';
$sum          = 0;
$nr           = 1;
$header       = array();              //'xlsx'
$rows         = array();              //'xlsx'
$columnValues = array();
$filename     = $pPreferences->config['Rechnungs-Export']['rechnung_dateiname'];
$exportMode   = $pPreferences->config['Rechnungs-Export']['rechnung_dateityp'];


switch ($exportMode)
{
    case 'csv-ms':
        $separator   = ';';  // Microsoft Excel 2007 or new needs a semicolon
        $valueQuotes = '"';  // all values should be set with quotes
        $exportMode  = 'csv';
        $charset     = 'iso-8859-1';
        break;
    case 'csv-oo':
        $separator   = ',';   // a CSV file should have a comma
        $valueQuotes = '"';   // all values should be set with quotes
        $exportMode  = 'csv';
        $charset     = 'utf-8';
        break;
    case 'xlsx':
        include_once(__DIR__ . '/../libs/PHP_XLSXWriter/xlsxwriter.class.php');
        $exportMode   = 'xlsx';
        break;
    default:
        break;
}

$columnValues[] = $gL10n->get('PLG_MEMBERSHIPFEE_SERIAL_NUMBER');
$columnValues[] = $gL10n->get('SYS_NAME');
$columnValues[] = $gL10n->get('SYS_STREET');
$columnValues[] = $gL10n->get('SYS_POSTCODE');
$columnValues[] = $gL10n->get('SYS_CITY');
$columnValues[] = $gL10n->get('SYS_EMAIL');
$columnValues[] = $gL10n->get('PLG_MEMBERSHIPFEE_FEE');
$columnValues[] = $gL10n->get('PLG_MEMBERSHIPFEE_CONTRIBUTORY_TEXT');
$columnValues[] = $gL10n->get('PLG_MEMBERSHIPFEE_SUM');
$columnValues[] = $gL10n->get('PLG_MEMBERSHIPFEE_INVOICE_EXPORT_NO');
$columnValues[] = $gL10n->get('PLG_MEMBERSHIPFEE_INVOICE_EXPORT_DATE');
$columnValues[] = $gL10n->get('PLG_MEMBERSHIPFEE_INVOICE_EXPORT_DUE');
$columnValues[] = $gL10n->get('PLG_MEMBERSHIPFEE_INVOICE_EXPORT_AMOUNT');
$rows[] = $columnValues;

// neueste offene Rechnung (offen oder im Einzug) des Buchungskreises je Mitglied
$latestInvoice = array();
foreach (\Plugins\MembershipFee\classes\Invoices\InvoiceStore::search(array('kind' => $mfScope->key(),
    'usr_ids' => array_map('intval', array_keys($_SESSION['pMembershipFee']['checkedArray'])))) as $invoice) {
    if (!in_array($invoice['status'], array(\Plugins\MembershipFee\classes\Invoices\InvoiceStatus::OPEN, \Plugins\MembershipFee\classes\Invoices\InvoiceStatus::IN_COLLECTION), true)) {
        continue;
    }
    $current = $latestInvoice[(int) $invoice['mfi_usr_id']] ?? null;
    if ($current === null || $invoice['mfi_id'] > $current['mfi_id']) {
        $latestInvoice[(int) $invoice['mfi_usr_id']] = $invoice;
    }
}

if ($exportMode === 'csv')
{
   for ($i = 0; $i < (sizeof($columnValues)); $i++)
        {
            if ($i !== 0)
            {
                $csvStr .= $separator;
            }
            $csvStr .= $valueQuotes. $columnValues[$i]. $valueQuotes;
        }
        $csvStr .= "\n";
}

$nr = 1;

foreach ($_SESSION['pMembershipFee']['checkedArray'] as $UserId => $dummy)
{
    $user->readDataById($UserId);

    $columnValues = array();
    $columnValues[] = $nr;
    
    if (strlen($user->getValue('DEBTOR')) !== 0)
    {
        $columnValues[] = $user->getValue('DEBTOR');
    }
    else
    {
        $columnValues[] = $user->getValue('FIRST_NAME').' '.$user->getValue('LAST_NAME');
    }
    $columnValues[] = $user->getValue('STREET');
    $columnValues[] = $user->getValue('POSTCODE');
    $columnValues[] = $user->getValue('CITY');
    $columnValues[] = $user->getValue('EMAIL');
    // ab 6.15.0 Beitrag und Text aus der Buchungshistorie (docs/konzept-ohne-profilfelder.md)
    $fee = mf_work_value($mfScope, (int) $UserId, CollectionScope::FIELD_FEE);
    $columnValues[] = $fee;
    $columnValues[] = mf_work_value($mfScope, (int) $UserId, CollectionScope::FIELD_TEXT);
        
    $sum += (float) $fee;
    $columnValues[] = $sum;
    $invoice = $latestInvoice[(int) $UserId] ?? null;
    $columnValues[] = $invoice['mfi_invoice_no'] ?? '';
    $columnValues[] = $invoice !== null ? mf_format_date($invoice['mfi_invoice_date']) : '';
    $columnValues[] = $invoice !== null ? mf_format_date($invoice['mfi_due_date']) : '';
    $columnValues[] = $invoice['mfi_amount'] ?? '';
        
    if ($exportMode === 'csv')
    {
        for ($i = 0; $i < (sizeof($columnValues)); $i++)
        {
            if ($i !== 0)
            {
                $csvStr .= $separator;
            }
            $csvStr .= $valueQuotes. $columnValues[$i]. $valueQuotes;
        }
        $csvStr .= "\n";
    }

    $rows[] = $columnValues;
    $nr += 1;
}
 
$filename = FileSystemUtils::getSanitizedPathEntry($filename) . '.' . $exportMode;

header('Content-Disposition: attachment; filename="'.$filename.'"');

// neccessary for IE6 to 8, because without it the download with SSL has problems
header('Cache-Control: private');
header('Pragma: public');

if ($exportMode === 'csv')
{
    // download CSV file
    header('Content-Type: text/comma-separated-values; charset='.$charset);
    
    if ($charset === 'iso-8859-1')
    {
        echo utf8_decode($csvStr);
    }
    else
    {
        echo $csvStr;
    }
}
elseif ($exportMode === 'xlsx')
{
    header('Content-disposition: attachment; filename="'.XLSXWriter::sanitize_filename($filename).'"');
    header("Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet");
    header('Content-Transfer-Encoding: binary');
    header('Cache-Control: must-revalidate');
    header('Pragma: public');
    
    $writer = new XLSXWriter();
    $writer->setAuthor($gCurrentUser->getValue('FIRST_NAME').' '.$gCurrentUser->getValue('LAST_NAME'));
    $writer->setTitle($filename);
    $writer->setSubject($gL10n->get('PLG_MEMBERSHIPFEE_MEMBERSHIP_FEE'));
    $writer->setCompany($gCurrentOrganization->getValue('org_longname'));
    $writer->setKeywords(array($gL10n->get('PLG_MEMBERSHIPFEE_MEMBERSHIP_FEE'), $gL10n->get('PLG_MEMBERSHIPFEE_BILL'), $gL10n->get('PLG_MEMBERSHIPFEE_SEPA')));
    $writer->setDescription($gL10n->get('PLG_MEMBERSHIPFEE_CREATED_WITH'));
    $writer->writeSheet($rows,'', $header);
    $writer->writeToStdOut();
}