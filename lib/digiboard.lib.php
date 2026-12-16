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
 * \file    lib/digiboard.lib.php
 * \ingroup digiboard
 * \brief   Library files with common functions for Admin conf
 */

/**
 * Prepare admin pages header
 *
 * @return array $head Array of tabs
 */
function digiboard_admin_prepare_head(): array
{
    // Global variables definitions
    global $conf, $langs;

    // Load translation files required by the page
    saturne_load_langs();

    // Initialize values
    $h    = 0;
    $head = [];

    $head[$h][0] = dol_buildpath('digiboard/admin/setup.php', 1);
    $head[$h][1] = $conf->browser->layout == 'classic' ? '<i class="fas fa-cog pictofixedwidth"></i>' . $langs->trans('ModuleSettings') : '<i class="fas fa-cog"></i>';
    $head[$h][2] = 'settings';
    $h++;

    $head[$h][0] = dol_buildpath('digiboard/admin/remoteinstance.php', 1);
    $head[$h][1] = $conf->browser->layout == 'classic' ? '<i class="fas fa-network-wired pictofixedwidth"></i>' . $langs->trans('RemoteInstances') : '<i class="fas fa-network-wired"></i>';
    $head[$h][2] = 'remoteinstance';
    $h++;

    $head[$h][0] = dol_buildpath('saturne/admin/about.php', 1) . '?module_name=DigiBoard';
    $head[$h][1] = $conf->browser->layout == 'classic' ? '<i class="fab fa-readme pictofixedwidth"></i>' . $langs->trans('About') : '<i class="fab fa-readme"></i>';
    $head[$h][2] = 'about';
    $h++;

    complete_head_from_modules($conf, $langs, null, $head, $h, 'digiboard@digiboard');

    complete_head_from_modules($conf, $langs, null, $head, $h, 'digiboard@digiboard', 'remove');

    return $head;
}

/**
 * Show a yes or no state as an icon
 *
 * @param  bool   $state    State to show
 * @param  int    $hideNo   1 to show nothing rather than a no
 * @return string           Icon of the state
 */
function digiboard_yes_no(bool $state, int $hideNo = 0): string
{
    // Global variables definitions
    global $langs;

    if (!$state && !empty($hideNo)) {
        return '';
    }

    if ($state) {
        return '<i class="fas fa-check digiboard-state-yes" title="' . $langs->trans('Yes') . '"></i>';
    }

    return '<i class="fas fa-times digiboard-state-no" title="' . $langs->trans('No') . '"></i>';
}

/**
 * Show the ticket counters of every remote instance, side by side
 *
 * The band is what the page opens on: it says which instance is worth opening before its dashboard is even read.
 * Every instance is asked for its counters alone, which costs it no graph, and the answers are cached, so browsing
 * from one instance to another does not call them all again.
 *
 * @param  array  $instances  Instances to compare, keyed by their id
 * @param  string $period     Number of days the flow indicators cover, 0 for the whole history
 * @param  string $selectedId Id of the instance whose dashboard is displayed below the band
 * @return void
 */
function digiboard_show_remote_ticket_summary(array $instances, string $period, string $selectedId): void
{
    // Global variables definitions
    global $db, $langs;

    require_once __DIR__ . '/../class/digiboardremoteinstance.class.php';

    $remoteInstance = new DigiBoardRemoteInstance($db);

    $columns = [
        'ticketsOpen'       => 'NbOfOpenedTicket',
        'ticketsCreated'    => 'TicketsCreatedOverPeriod',
        'ticketsClosed'     => 'TicketsClosedOverPeriod',
        'ticketsUnassigned' => 'TicketsUnassigned',
        'ticketsStale'      => 'TicketsDormant',
        'meanBacklogAge'    => 'MeanBacklogAge',
        'meanResolution'    => 'MeanResolutionTime',
        'timeSpent'         => 'TotalTimeSpentOverPeriod'
    ];
    $delays = ['meanBacklogAge', 'meanResolution'];

    print '<div class="div-table-responsive-no-min">';
    print '<table class="noborder centpercent digiboard-remote-summary">';
    print '<tr class="liste_titre">';
    print '<td>' . $langs->trans('RemoteInstance') . '</td>';
    foreach ($columns as $key => $label) {
        print '<td class="right">' . $langs->trans($label) . '</td>';
    }
    print '<td class="right">' . $langs->trans('RemoteAnswer') . '</td>';
    print '</tr>';

    foreach ($instances as $instance) {
        $result = $remoteInstance->getTicketSummary($instance, $period);

        print '<tr class="oddeven' . ($instance['id'] == $selectedId ? ' highlight' : '') . '">';
        print '<td><a class="digiboard-remote-instance" href="' . dol_buildpath('/digiboard/view/remote_ticket_dashboard.php', 1) . '?instanceid=' . urlencode($instance['id']) . '">' . dol_escape_htmltag($instance['label']) . '</a>';
        print '<br><span class="opacitymedium small">' . dol_escape_htmltag($instance['url']) . '</span></td>';

        if (!$result['success']) {
            print '<td class="right" colspan="' . (count($columns) + 1) . '"><span class="error">' . dol_escape_htmltag($result['error']) . '</span></td>';
            print '</tr>';
            continue;
        }

        $summary = $result['data']['summary'] ?? [];
        foreach ($columns as $key => $label) {
            $value = $summary[$key] ?? 0;
            if ($key == 'timeSpent') {
                $value = empty($value) ? '-' : convertSecondToTime((int) $value, 'allhourmin');
            } elseif (in_array($key, $delays)) {
                $value = empty($value) ? '-' : convertSecondToTime((int) $value, 'all');
            }
            print '<td class="right">' . $value . '</td>';
        }

        print '<td class="right opacitymedium small">';
        print $result['fromCache'] ? $langs->trans('RemoteAnswerFromCache') : round($result['duration'] * 1000) . ' ms';
        print '</td>';
        print '</tr>';
    }

    print '</table>';
    print '</div>';
}

/**
 * Show the selector of the instance the page reads
 *
 * @param  array  $instances  Instances to choose from, keyed by their id
 * @param  string $selectedId Id of the instance currently read
 * @param  string $page       Page the selector submits to
 * @return void
 */
function digiboard_show_remote_instance_selector(array $instances, string $selectedId, string $page): void
{
    // Global variables definitions
    global $langs;

    $options = [];
    foreach ($instances as $instance) {
        $options[$instance['id']] = $instance['label'];
    }

    print '<form method="GET" action="' . $page . '" class="remote-instance-selector inline-block marginrightonly">';
    print '<span class="opacitymedium paddingright">' . $langs->trans('RemoteInstance') . '</span>';
    print Form::selectarray('instanceid', $options, $selectedId, 0, 0, 0, 'onchange="this.form.submit()"', 0, 0, 0, '', 'minwidth200');
    print '<noscript><input type="submit" class="button small" value="' . $langs->trans('Refresh') . '"></noscript>';
    print '</form>';
}

/**
 * Entities of Multicompany with their name, as getEntitiesList() of Multicompany gives them, without loading each one
 *
 * getEntitiesList() fetches every entity and, a user being logged in, all its MAIN_* constants: one query per entity,
 * about ten seconds for a hundred entities (#153). The same IDs are asked to the DAO of Multicompany without that loading
 * and the names are read in one query; a Multicompany whose DAO answers otherwise falls back to getEntitiesList().
 *
 * @param  DoliDB             $db    Database handler
 * @param  bool               $login What getEntitiesList() of Multicompany takes; digiboard_readable_entities() then keeps
 *                                   those the user reads
 * @return array<int, string>        Name of each active entity, by ID, in the order of Multicompany; empty without it
 */
function digiboard_get_entities(DoliDB $db, bool $login = true): array
{
    global $langs, $mc;

    if (!isModEnabled('multicompany') || !is_object($mc)) {
        return [];
    }

    // What getEntitiesList($login, false, true) asks: the active entities, here their IDs only
    $ids = [];
    dol_include_once('/multicompany/class/dao_multicompany.class.php');
    if (class_exists('DaoMulticompany')) {
        $dao = new DaoMulticompany($db);
        if ($dao->getEntities($login, false, true, false, true) > 0 && is_array($dao->entities)) {
            $ids = array_values(array_filter(array_map('intval', $dao->entities)));
        }
    }

    $resql = !empty($ids) ? $db->query('SELECT rowid, label, active, visible FROM ' . MAIN_DB_PREFIX . 'entity WHERE rowid IN (' . implode(',', $ids) . ')') : false;
    if (!$resql) {
        return $mc->getEntitiesList($login, false, true);
    }
    $rows = [];
    while ($obj = $db->fetch_object($resql)) {
        $rows[(int) $obj->rowid] = $obj;
    }
    $db->free($resql);

    // The templates left out and the hidden entities marked, as getEntitiesList() does
    $entities = [];
    foreach ($ids as $id) {
        if (!isset($rows[$id]) || (int) $rows[$id]->visible === 2) {
            continue;
        }
        $info          = empty($rows[$id]->active) ? ' (' . $langs->transnoentities('Disabled') . ')' : (empty($rows[$id]->visible) ? ' (' . $langs->transnoentities('Hidden') . ')' : '');
        $entities[$id] = dol_html_entity_decode((string) $rows[$id]->label, ENT_QUOTES | ENT_HTML5) . $info;
    }

    return $entities;
}

/**
 * Entities, among some, that have a constant of their own: whether a module is enabled in each, in one query rather than
 * from the constants getEntitiesList() of Multicompany loaded entity by entity
 *
 * @param  DoliDB     $db        Database handler
 * @param  array<int> $entityIds Entities to look at
 * @param  string     $name      Name of the constant, MAIN_MODULE_DIGIRISKDOLIBARR for instance
 * @return array<int>            Entities having the constant
 */
function digiboard_entities_with_const(DoliDB $db, array $entityIds, string $name): array
{
    $entityIds = array_filter(array_map('intval', $entityIds));
    if (empty($entityIds)) {
        return [];
    }

    // The name read through decrypt(), as Multicompany and the core read the constants
    $sql  = 'SELECT DISTINCT entity FROM ' . MAIN_DB_PREFIX . 'const';
    $sql .= ' WHERE ' . $db->decrypt('name') . " = '" . $db->escape($name) . "'";
    $sql .= ' AND entity IN (' . implode(',', $entityIds) . ')';

    $found = [];
    $resql = $db->query($sql);
    while ($resql && ($obj = $db->fetch_object($resql))) {
        $found[] = (int) $obj->entity;
    }

    return $found;
}

/**
 * Entities, among some, where a user has a right of a module: the rule of User::loadRights(), which only reads the rights
 * of the current entity, asked at once for all of them
 *
 * @param  DoliDB     $db        Database handler
 * @param  User       $user      User
 * @param  array<int> $entityIds Entities to look at
 * @param  string     $module    Module of the right, digiriskdolibarr for instance
 * @param  string     $perms     First level of the right, risk for instance
 * @param  string     $subperms  Second level of the right, write for instance
 * @return array<int>            Entities where the user has the right and the module is enabled
 */
function digiboard_entities_with_right(DoliDB $db, User $user, array $entityIds, string $module, string $perms, string $subperms): array
{
    global $conf;

    // A module switched off gives no right, as hasRight() reads it
    $entityIds = digiboard_entities_with_const($db, $entityIds, 'MAIN_MODULE_' . dol_strtoupper($module));
    if (empty($entityIds)) {
        return [];
    }

    $in     = implode(',', array_map('intval', $entityIds));
    $right  = " AND r.module = '" . $db->escape($module) . "' AND r.perms = '" . $db->escape($perms) . "' AND r.subperms = '" . $db->escape($subperms) . "'";
    $userId = (int) $user->id;

    // The rights of the user, then those of its groups: a membership set in an entity only counts there
    $sql  = 'SELECT ur.entity FROM ' . MAIN_DB_PREFIX . 'user_rights ur';
    $sql .= ' INNER JOIN ' . MAIN_DB_PREFIX . 'rights_def r ON r.id = ur.fk_id AND r.entity = ur.entity' . $right;
    $sql .= ' WHERE ur.fk_user = ' . $userId . ' AND ur.entity IN (' . $in . ')';
    $sql .= ' UNION SELECT gr.entity FROM ' . MAIN_DB_PREFIX . 'usergroup_user gu';
    $sql .= ' INNER JOIN ' . MAIN_DB_PREFIX . 'usergroup_rights gr ON gr.fk_usergroup = gu.fk_usergroup AND gu.entity IN (0, gr.entity)';
    $sql .= ' INNER JOIN ' . MAIN_DB_PREFIX . 'rights_def r ON r.id = gr.fk_id AND r.entity = gr.entity' . $right;
    $sql .= ' WHERE gu.fk_user = ' . $userId . ' AND gr.entity IN (' . $in . ')';

    $resql = $db->query($sql);
    if (!$resql) {
        dol_syslog(__FUNCTION__ . ': ' . $db->lasterror(), LOG_ERR);
        return [];
    }
    $granted = [];
    while ($obj = $db->fetch_object($resql)) {
        $granted[] = (int) $obj->entity;
    }
    $db->free($resql);

    // The rights of the current entity are those of the session
    $current = (int) $conf->entity;
    $granted = array_diff($granted, [$current]);

    // A group of all the entities has its rights in each of them: they count in those Multicompany opens to the user
    if (!empty($granted)) {
        dol_include_once('/multicompany/class/dao_multicompany.class.php');
        $dao     = class_exists('DaoMulticompany') ? new DaoMulticompany($db) : null;
        $granted = array_filter($granted, static fn (int $entityId): bool => $dao !== null && $dao->verifyRight($entityId, $userId) > 0);
    }

    if (in_array($current, $entityIds, true) && $user->hasRight($module, $perms, $subperms)) {
        $granted[] = $current;
    }

    return array_values($granted);
}

/**
 * Entities, among some, whose risks a user reads: every one for the super administrator, as in the entity selector,
 * those of digiboard_entities_with_right() for the others, as in the shared risk library (#173)
 *
 * @param  DoliDB             $db       Database handler
 * @param  User               $user     User
 * @param  array<int, string> $entities Name of the entities to look at, by ID
 * @return array<int, string>           Name of those the user reads, by ID, in the same order
 */
function digiboard_readable_entities(DoliDB $db, User $user, array $entities): array
{
    if (!empty($user->admin) && empty($user->entity)) {
        return $entities;
    }

    return array_intersect_key($entities, array_flip(digiboard_entities_with_right($db, $user, array_keys($entities), 'digiriskdolibarr', 'risk', 'read')));
}
