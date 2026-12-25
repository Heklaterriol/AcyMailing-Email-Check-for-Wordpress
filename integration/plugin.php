<?php
/* Wird nur von AcyMailing geladen, um neue Anmeldungen zu prüfen. */

if (!defined('ABSPATH')) {
    exit;
}

if (!class_exists('Acym_Email_Check_Base')) {
    foreach (['AcyMailing\Core\AcymPlugin', 'AcyMailing\Libraries\acymPlugin'] as $aec_base) {
        if (class_exists($aec_base)) {
            class_alias($aec_base, 'Acym_Email_Check_Base');
            break;
        }
    }
}

if (class_exists('Acym_Email_Check_Base')) {
    class plgAcymAecemailcheck extends Acym_Email_Check_Base
    {
        public function __construct()
        {
            parent::__construct();
            $this->cms = 'all';
            $this->installed = true;
            $this->pluginDescription->name = 'AcyMailing E-Mail Check';
            $this->pluginDescription->category = 'Subscribers';
            $this->pluginDescription->description = 'Checks new subscribers.';
        }

        public function onAcymBeforeUserCreate(&$user)
        {
            // Administratoren dürfen von Hand alles anlegen.
            if (current_user_can('manage_options') || empty($user->email)) {
                return true;
            }
            $message = Acym_Email_Check::check_registration($user->email, $user->name ?? '');
            if ($message === '') {
                return true;
            }
            // AcyMailing zeigt bei einer Ablehnung den Text aus dieser Variable an.
            if (function_exists('acym_setVar')) {
                acym_setVar('acychecker_error', $message);
            }
            return false;
        }
    }
}
