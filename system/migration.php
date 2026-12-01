<?php
/**
 ***********************************************************************************************
 * Umstellung auf Version 7.0: fruehere Profilfelder entfernen (docs/konzept-ohne-profilfelder.md, Abschnitt I)
 *
 * Ab 7.0.0 werden Beitrag, Beitragstext, Faelligkeit, Sequenztyp und Bezahlt beider Buchungskreise aus der
 * Buchungshistorie und den Rechnungen berechnet; das Plugin liest und schreibt die Profilfelder dafuer nicht mehr.
 * Diese Seite zeigt, was vor dem Loeschen zu pruefen ist, und loescht die Felder der aktuellen Organisation:
 *  - laufender Einzug (exportierte Positionen): Loeschen gesperrt (T-I3)
 *  - Abgleich Profilfelder ↔ Buchungshistorie (T-I1, Hinweis)
 *  - Admidio-Listen, die eines der Felder als Spalte haben (T-I4, werden mit dem Feld entfernt)
 *  - Loeschen der Felder samt Werten, der leeren Kategorie Mitgliedsbeitrag und der Spalten in den
 *    Ansichtsdefinitionen des Plugins (T-I5). Die Aenderungshistorie in adm_log_changes bleibt.
 *
 * Parameters:
 *
 * mode : (leer) Anzeige | delete (POST, CSRF) Felder loeschen
 *
 * @copyright The Admidio Team
 * @see https://www.admidio.org/
 * @license https://www.gnu.org/licenses/gpl-2.0.html GNU General Public License v2.0 only
 ***********************************************************************************************
 */

use Admidio\Infrastructure\Exception;
use Admidio\Infrastructure\Utils\SecurityUtils;
use Admidio\ProfileFields\Entity\ProfileField;
use Plugins\MembershipFee\classes\Bookings\BookingStore;
use Plugins\MembershipFee\classes\Bookings\CollectionScope;
use Plugins\MembershipFee\classes\Config\ConfigTable;

require_once(__DIR__ . '/../../../system/common.php');
require_once(__DIR__ . '/common_function.php');

if (!isUserAuthorizedForPreferences()) {
    throw new Exception('SYS_NO_RIGHTS');
}

$pPreferences = new ConfigTable();
$pPreferences->read();

$selfUrl = ADMIDIO_URL . FOLDER_PLUGINS . PLUGIN_FOLDER . '/system/migration.php';
$legacyFields = mf_legacy_work_fields();

// laufender Einzug: exportierte Positionen der Organisation (beide Buchungskreise)
BookingStore::ensureTables();
$exportedCount = (int) $gDb->queryPrepared('SELECT COUNT(*) FROM ' . BookingStore::bookingsTable() . ' WHERE mfb_org_id = ? AND mfb_status = ?',
    array((int) $gCurrentOrgId, BookingStore::STATUS_EXPORTED))->fetchColumn();

if (($_GET['mode'] ?? '') === 'delete') {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        throw new Exception('SYS_INVALID_PAGE_VIEW');
    }
    SecurityUtils::validateCsrfToken((string) ($_POST['adm_csrf_token'] ?? ''));
    if ($exportedCount > 0) {
        throw new Exception($gL10n->get('PLG_MEMBERSHIPFEE_MIGRATION_7_RUNNING', array($exportedCount)));
    }

    $gDb->startTransaction();
    // Spalten der Ansichtsdefinitionen des Plugins (p<usf_id>) bereinigen
    $legacyKeys = array_map(static fn (int $usfId): string => 'p' . $usfId, array_values($legacyFields));
    foreach ($pPreferences->config['columnconfig'] as $conf => $columns) {
        $pPreferences->config['columnconfig'][$conf] = array_values(array_filter((array) $columns,
            static fn ($column): bool => !in_array((string) $column, $legacyKeys, true)));
    }
    $pPreferences->save();

    // Felder samt Werten loeschen (ProfileField::delete() entfernt auch Listen-Spalten und Profilwerte)
    $deleted = array();
    $categoryIds = array();
    foreach ($legacyFields as $nameIntern => $usfId) {
        $profileField = new ProfileField($gDb, $usfId);
        if ((int) $profileField->getValue('usf_id') === 0) {
            continue;
        }
        $categoryIds[(int) $profileField->getValue('usf_cat_id')] = true;
        $profileField->delete();
        $deleted[] = $nameIntern;
    }
    // leere Kategorie Mitgliedsbeitrag (MEMBERSHIP_FEE<org>) entfernen; Arbeitsdienst behaelt die Sollstunden
    $statement = $gDb->queryPrepared('SELECT cat_id FROM ' . TBL_CATEGORIES . ' WHERE cat_name_intern = ? AND cat_type = ?',
        array('MEMBERSHIP_FEE' . (int) $gCurrentOrgId, 'USF'));
    $feeCategoryId = (int) $statement->fetchColumn();
    if ($feeCategoryId > 0 && isset($categoryIds[$feeCategoryId])
        && (int) $gDb->queryPrepared('SELECT COUNT(*) FROM ' . TBL_USER_FIELDS . ' WHERE usf_cat_id = ?', array($feeCategoryId))->fetchColumn() === 0) {
        $gDb->queryPrepared('DELETE FROM ' . TBL_CATEGORIES . ' WHERE cat_id = ?', array($feeCategoryId));
    }
    $gDb->endTransaction();

    $gProfileFields->readProfileFields((int) $gCurrentOrgId);
    $gCurrentSession->reloadAllSessions();

    $_SESSION['pMembershipFee']['booking_message'] = $gL10n->get('PLG_MEMBERSHIPFEE_MIGRATION_7_DONE', array(count($deleted), implode(', ', $deleted)));
    admRedirect(SecurityUtils::encodeUrl(ADMIDIO_URL . FOLDER_PLUGINS . PLUGIN_FOLDER . '/system/membership_fee.php', array('show' => 'tests')));
    // => EXIT
}

$headline = mf_page_headline($gL10n->get('PLG_MEMBERSHIPFEE_MIGRATION_7'));
$gNavigation->addUrl(CURRENT_URL, $headline);
$page = new \Plugins\MembershipFee\classes\Ui\SidebarPage('plg-mitgliedsbeitrag-migration', $headline);

$html = '<p>' . $gL10n->get('PLG_MEMBERSHIPFEE_MIGRATION_7_INTRO') . '</p>';
if (count($legacyFields) === 0) {
    $page->addHtml($html . '<div class="alert alert-success"><i class="bi bi-check-circle-fill"></i> ' . $gL10n->get('PLG_MEMBERSHIPFEE_MIGRATION_7_NOTHING') . '</div>');
    $page->show();
    exit();
}

// 1. vorhandene Felder
$html .= '<h5>1. ' . $gL10n->get('PLG_MEMBERSHIPFEE_MIGRATION_7_FIELDS') . '</h5><ul>';
foreach ($legacyFields as $nameIntern => $usfId) {
    $count = (int) $gDb->queryPrepared('SELECT COUNT(*) FROM ' . TBL_USER_DATA . ' WHERE usd_usf_id = ? AND usd_value <> \'\'', array($usfId))->fetchColumn();
    $html .= '<li>' . SecurityUtils::encodeHTML($gProfileFields->getPropertyById($usfId, 'usf_name')) . ' <code>' . SecurityUtils::encodeHTML($nameIntern) . '</code>: '
        . $gL10n->get('PLG_MEMBERSHIPFEE_MIGRATION_7_VALUES', array($count)) . '</li>';
}
$html .= '</ul>';

// 2. laufender Einzug
$html .= '<h5>2. ' . $gL10n->get('PLG_MEMBERSHIPFEE_MIGRATION_7_RUN_CHECK') . '</h5>'
    . ($exportedCount > 0
        ? '<div class="alert alert-danger"><i class="bi bi-x-circle-fill"></i> ' . $gL10n->get('PLG_MEMBERSHIPFEE_MIGRATION_7_RUNNING', array($exportedCount)) . '</div>'
        : '<p class="text-success"><i class="bi bi-check-circle-fill"></i> ' . $gL10n->get('PLG_MEMBERSHIPFEE_MIGRATION_7_NO_RUN') . '</p>');

// 3. Abgleich (Hinweis)
$differences = 0;
foreach (array(CollectionScope::membership((int) $gCurrentOrgId), CollectionScope::work((int) $gCurrentOrgId)) as $checkScope) {
    $differences += count(mf_work_field_differences($checkScope));
}
$html .= '<h5>3. ' . $gL10n->get('PLG_MEMBERSHIPFEE_WORK_FIELDS_CHECK') . '</h5><p>'
    . ($differences === 0
        ? '<span class="text-success"><i class="bi bi-check-circle-fill"></i> ' . $gL10n->get('PLG_MEMBERSHIPFEE_WORK_FIELDS_OK') . '</span>'
        : '<span class="text-warning"><i class="bi bi-exclamation-triangle-fill"></i> ' . $gL10n->get('PLG_MEMBERSHIPFEE_MIGRATION_7_DIFFERENCES', array($differences)) . '</span> '
            . '<a href="' . SecurityUtils::encodeUrl(ADMIDIO_URL . FOLDER_PLUGINS . PLUGIN_FOLDER . '/system/tests.php') . '">' . $gL10n->get('PLG_MEMBERSHIPFEE_TESTS') . '</a>')
    . '</p>';

// 4. Admidio-Listen mit diesen Feldern
$lists = array();
$statement = $gDb->queryPrepared('SELECT DISTINCT lst_name, lsc_usf_id FROM ' . TBL_LIST_COLUMNS . ' INNER JOIN ' . TBL_LISTS . ' ON lst_id = lsc_lst_id'
    . ' WHERE lsc_usf_id IN (' . implode(',', array_fill(0, count($legacyFields), '?')) . ')', array_values($legacyFields));
while ($row = $statement->fetch()) {
    $lists[] = ((string) $row['lst_name'] !== '' ? (string) $row['lst_name'] : $gL10n->get('PLG_MEMBERSHIPFEE_MIGRATION_7_LIST_UNNAMED'))
        . ' (' . $gProfileFields->getPropertyById((int) $row['lsc_usf_id'], 'usf_name') . ')';
}
$html .= '<h5>4. ' . $gL10n->get('PLG_MEMBERSHIPFEE_MIGRATION_7_LISTS') . '</h5>'
    . (count($lists) === 0
        ? '<p class="text-success"><i class="bi bi-check-circle-fill"></i> ' . $gL10n->get('PLG_MEMBERSHIPFEE_MIGRATION_7_LISTS_NONE') . '</p>'
        : '<p class="text-warning"><i class="bi bi-exclamation-triangle-fill"></i> ' . $gL10n->get('PLG_MEMBERSHIPFEE_MIGRATION_7_LISTS_FOUND') . '</p><ul><li>'
            . implode('</li><li>', array_map(static fn (string $name): string => SecurityUtils::encodeHTML($name), $lists)) . '</li></ul>');

// 5. Loeschen
$html .= '<h5>5. ' . $gL10n->get('PLG_MEMBERSHIPFEE_MIGRATION_7_DELETE') . '</h5><p>' . $gL10n->get('PLG_MEMBERSHIPFEE_MIGRATION_7_DELETE_DESC') . '</p>';
if ($exportedCount === 0) {
    $html .= '<form method="post" action="' . SecurityUtils::encodeUrl($selfUrl, array('mode' => 'delete')) . '" onsubmit="return confirm(' . SecurityUtils::encodeHTML(json_encode($gL10n->get('PLG_MEMBERSHIPFEE_MIGRATION_7_CONFIRM'))) . ');">'
        . '<input type="hidden" name="adm_csrf_token" value="' . $gCurrentSession->getCsrfToken() . '">'
        . '<button type="submit" class="btn btn-danger"><i class="bi bi-trash"></i> ' . $gL10n->get('PLG_MEMBERSHIPFEE_MIGRATION_7_DELETE') . '</button></form>';
}

$page->addHtml($html);
$page->show();
