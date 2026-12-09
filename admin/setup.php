<?php
/* Copyright (C) 2024 EVARISK <technique@evarisk.com>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

/**
 * \file    admin/setup.php
 * \ingroup digiboard
 * \brief   DigiBoard setup page
 */

// Load DigiBoard environment
if (file_exists('../digiboard.main.inc.php')) {
    require_once __DIR__ . '/../digiboard.main.inc.php';
} elseif (file_exists('../../digiboard.main.inc.php')) {
    require_once __DIR__ . '/../../digiboard.main.inc.php';
} else {
    die('Include of digiboard main fails');
}

// Load DigiBoard libraries
require_once __DIR__ . '/../lib/digiboard.lib.php';
require_once __DIR__ . '/../lib/digiboard_risklibrary.lib.php';

// Global variables definitions
global $conf, $db, $langs, $user;

// Load translation files required by the page
saturne_load_langs();

// Get parameters
$action = GETPOST('action', 'alpha');

// Security check - Protection if external user
$permissionToRead = $user->hasRight('digiboard', 'adminpage', 'read');
saturne_check_access($permissionToRead);

/*
 * Actions
 */

// Address of the library Evarisk publishes on GitHub, read by the shared risk library (#149); empty for the default one
if ($action === 'setRiskLibraryGithubUrl' && $user->admin) {
    $url = trim(GETPOST('DIGIBOARD_RISKLIBRARY_GITHUB_URL', 'alphanohtml'));
    if ($url !== '' && !preg_match('#^https://#i', $url)) {
        setEventMessages($langs->trans('ErrorBadUrl', $url), null, 'errors');
    } elseif (dolibarr_set_const($db, 'DIGIBOARD_RISKLIBRARY_GITHUB_URL', $url, 'chaine', 0, '', $conf->entity) > 0) {
        setEventMessages($langs->trans('SetupSaved'), null);
    } else {
        setEventMessages($db->lasterror(), null, 'errors');
    }
    header('Location: ' . $_SERVER['PHP_SELF']);
    exit;
}

/*
 * View
 */

$title    = $langs->trans('ModuleSetup', 'DigiBoard');
$help_url = 'FR:Module_DigiBoard';

saturne_header(0,'', $title, $help_url);

// Subheader
$linkBack = '<a href="' . DOL_URL_ROOT . '/admin/modules.php?restore_lastsearch_values=1' . '">' . $langs->trans('BackToModuleList') . '</a>';
print load_fiche_titre($title, $linkBack, 'title_setup');

// Configuration header
$head = digiboard_admin_prepare_head();
print dol_get_fiche_head($head, 'settings', $title, -1, 'digiboard_color@digiboard');

$constArray['digiboard'] = [
    'DIGIBOARD_DIGIRISIK_STATS_LOAD_ACCIDENT' => [
        'name'        => 'DigiRiskStatsLoadAccident',
        'description' => 'DigiRiskStatsLoadAccidentDescription',
        'code'        => 'DIGIBOARD_DIGIRISIK_STATS_LOAD_ACCIDENT',
    ]
];
require dol_buildpath('/saturne/core/tpl/admin/object/object_const_view.tpl.php');

// Shared risk library: where its « Evarisk library » button reads
print load_fiche_titre($langs->trans('SharedRiskLibrary'), '', '');
print '<form method="POST" action="' . $_SERVER['PHP_SELF'] . '">';
print '<input type="hidden" name="token" value="' . newToken() . '">';
print '<input type="hidden" name="action" value="setRiskLibraryGithubUrl">';
print '<table class="noborder centpercent">';
print '<tr class="liste_titre"><td>' . $langs->trans('Name') . '</td><td>' . $langs->trans('Description') . '</td><td>' . $langs->trans('Value') . '</td></tr>';
print '<tr class="oddeven"><td>' . $langs->trans('RiskLibrarySharedGithubUrl') . '</td>';
print '<td>' . $langs->trans('RiskLibrarySharedGithubUrlDescription', DIGIBOARD_RISKLIBRARY_GITHUB_DEFAULT_URL) . '</td>';
print '<td class="nowraponall"><input type="url" name="DIGIBOARD_RISKLIBRARY_GITHUB_URL" class="minwidth400" value="' . dol_escape_htmltag(getDolGlobalString('DIGIBOARD_RISKLIBRARY_GITHUB_URL')) . '" placeholder="' . dol_escape_htmltag(DIGIBOARD_RISKLIBRARY_GITHUB_DEFAULT_URL) . '"' . ($user->admin ? '' : ' disabled') . '> ';
print '<input type="submit" class="button small" value="' . dol_escape_htmltag($langs->transnoentities('Save')) . '"' . ($user->admin ? '' : ' disabled') . '></td></tr>';
print '</table>';
print '</form>';

// Page end
print dol_get_fiche_end();
$db->close();
llxFooter();
