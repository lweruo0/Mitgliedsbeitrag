<?php
/**
 ***********************************************************************************************
 * Membership fee overview
 *
 * Plugin shows an overview of membership fees
 *
 * @copyright The Admidio Team
 * @see https://www.admidio.org/
 * @license https://www.gnu.org/licenses/gpl-2.0.html GNU General Public License v2.0 only
 * 
 * Usage:
 * 
 * To display an overview, the following lines must be inserted into "themes/simple/templates/system/overview.tpl":
 * 
 * <div class="admidio-overview-plugin col-sm-6 col-lg-4 col-xl-3" id="admidio-plugin-membership_fee">
 *    <div class="card admidio-card">
 *        <div class="card-body">
 *            {load_admidio_plugin plugin="MembershipFee" file="system/membership_fee_overview.php"}
 *        </div>
 *    </div>
 * </div>
 * 
 ***********************************************************************************************
 */
use Admidio\Users\Entity\User;

$rootPath = dirname(__DIR__, 3);
$pluginFolder = basename(__DIR__);

require_once($rootPath . '/system/common.php');
require_once(__DIR__ . '/common_function.php');

echo '<div id="plugin_'. $pluginFolder. '" class="admidio-plugin-content">';

echo '<h3>'.$gL10n->get('PLG_MEMBERSHIPFEE_MEMBERSHIP_FEE').'</h3>';

if ($gValidLogin && isUserAuthorized())
{
    $user = new User($gDb, $gProfileFields, $gCurrentUserId);
    // ab 7.0.0 Beitrag, Text, Bezahlt und Faelligkeit aus Buchungshistorie und Rechnungen (docs/konzept-ohne-profilfelder.md)
    $mfScope = \Plugins\MembershipFee\classes\Bookings\CollectionScope::membership((int) $gCurrentOrgId);
    $mfFee = mf_work_value($mfScope, (int) $gCurrentUserId, \Plugins\MembershipFee\classes\Bookings\CollectionScope::FIELD_FEE, true);
    $mfText = mf_work_value($mfScope, (int) $gCurrentUserId, \Plugins\MembershipFee\classes\Bookings\CollectionScope::FIELD_TEXT);
    $mfPaid = mf_work_value($mfScope, (int) $gCurrentUserId, \Plugins\MembershipFee\classes\Bookings\CollectionScope::FIELD_PAID, true);
    $mfDue = mf_work_value($mfScope, (int) $gCurrentUserId, \Plugins\MembershipFee\classes\Bookings\CollectionScope::FIELD_DUEDATE, true);

    // Stand je Jahr und Buchungskreis (beide Buchungskreise nur in der Mitgliedersicht, T-L7)
    $mfOverview = mf_render_account_overview((int) $gCurrentUserId, true);

    if ($mfFee === '')
    {
        if ($mfOverview === '')
        {
            echo $gL10n->get('PLG_MEMBERSHIPFEE_OVERVIEW_NO_DATA', array($user->getValue('FIRST_NAME'), $user->getValue('LAST_NAME')));
        }
    }
    else 
    {
        // create a static form
        $form = new HtmlForm('plugin-membership_fee-static-form', '#', null, array('type' => 'vertical', 'setFocus' => false));
        
        $form->addStaticControl('plg_membership_fee_overview_fee', $gL10n->get('PLG_MEMBERSHIPFEE_FEE'), $mfFee.' '.$gSettingsManager->getString('system_currency'));
        
        if ($mfText !== '')
        {
            $form->addStaticControl('plg_membership_fee_overview_contributory_text', $gL10n->get('PLG_MEMBERSHIPFEE_CONTRIBUTORY_TEXT'), $mfText);
        }
        if ($mfPaid !== '')
        {
            $form->addStaticControl('plg_membership_fee_overview_paid', $gL10n->get('PLG_MEMBERSHIPFEE_PAID_ON'), $mfPaid);
        }
        if ($mfDue !== '')
        {
            $form->addStaticControl('plg_membership_fee_overview_duedate', $gL10n->get('PLG_MEMBERSHIPFEE_DUEDATE'), $mfDue);
        }
        echo $form->show();
    }
    echo $mfOverview;
}
else
{
    echo $gL10n->get('PLG_MEMBERSHIPFEE_OVERVIEW_NOVALIDLOGIN');
}

echo '</div>';
