<?php
/**
 ***********************************************************************************************
 * Frueher „Löschen am Jahresende“: entfaellt ab 7.0.0 (docs/konzept-ohne-profilfelder.md, E8). Bezahlt,
 * Faelligkeit und Sequenztyp werden berechnet bzw. stehen an der Rechnung; offene Positionen frueherer Jahre meldet
 * die Pruefung unter 1.0 Pruefungen. Die Datei leitet alte Links auf die Startseite des Plugins um.
 *
 * @copyright The Admidio Team
 * @see https://www.admidio.org/
 * @license https://www.gnu.org/licenses/gpl-2.0.html GNU General Public License v2.0 only
 ***********************************************************************************************
 */

require_once(__DIR__ . '/../../../system/common.php');
require_once(__DIR__ . '/common_function.php');

admRedirect(ADMIDIO_URL . FOLDER_PLUGINS . PLUGIN_FOLDER . '/system/membership_fee.php');
