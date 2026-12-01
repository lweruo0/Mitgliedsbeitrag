<?php
/**
 ***********************************************************************************************
 * Frueher Bearbeiten von Beitrag/Beitragstext nach der Neuberechnung: entfaellt ab 7.0.0 (E6, Text immer aus
 * den Positionen). Die Datei bleibt als Umleitung, damit alte Links nicht ins Leere laufen.
 *
 * @copyright The Admidio Team
 * @see https://www.admidio.org/
 * @license https://www.gnu.org/licenses/gpl-2.0.html GNU General Public License v2.0 only
 ***********************************************************************************************
 */

require_once(__DIR__ . '/../../../system/common.php');
require_once(__DIR__ . '/common_function.php');

admRedirect(ADMIDIO_URL . FOLDER_PLUGINS . PLUGIN_FOLDER . '/system/membership_fee.php');
