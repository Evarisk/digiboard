<?php
/* Copyright (C) 2026 EVARISK <technique@evarisk.com>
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
 * along with this program. If not, see <https://www.gnu.org/licenses/>.
 */

/**
 * \file    view/risklibrary_card.php
 * \ingroup digiboard
 * \brief   Card of a model of the shared risk library (#149): its fields and its action plan, created or edited here,
 *          and its application to the GP/UT of every entity.
 */

// Load DigiBoard environment
if (file_exists(__DIR__ . '/../digiboard.main.inc.php')) {
    require_once __DIR__ . '/../digiboard.main.inc.php';
} elseif (file_exists(__DIR__ . '/../../digiboard.main.inc.php')) {
    require_once __DIR__ . '/../../digiboard.main.inc.php';
} else {
    die('Include of digiboard main fails');
}

// Global variables definitions
global $conf, $db, $langs, $moduleName, $user;

require_once __DIR__ . '/../lib/digiboard_risklibrary.lib.php';

// Load translation files required by the page
saturne_load_langs(['digiboard@digiboard']);
$langs->load('digiriskdolibarr@digiriskdolibarr');

// Security check - The library makes risks and tasks in the GP/UT: the rights of the risks apply
$permissiontoread = $user->hasRight('digiboard', 'read') && $user->hasRight('digiriskdolibarr', 'risk', 'read');
$permissiontoadd  = $permissiontoread && $user->hasRight('digiriskdolibarr', 'risk', 'write');
if (!$permissiontoread) {
    accessforbidden();
}

$listUrl = dol_buildpath('/digiboard/view/risklibrary.php', 1);
if (!isModEnabled('digiriskdolibarr')) {
    header('Location: ' . $listUrl);
    exit;
}

// Get parameters
$action  = GETPOST('action', 'aZ09');
$confirm = GETPOST('confirm', 'alpha');
$id      = GETPOSTINT('id');
$pageUrl = $_SERVER['PHP_SELF'];
$cardUrl = static fn (int $modelId, array $params = []): string => $pageUrl . '?' . http_build_query(['id' => $modelId] + $params);

$form       = new Form($db);
$categories = digiboard_risklibrary_categories();
$cotations  = digiboard_risklibrary_cotations();
$models     = digiboard_risklibrary_fetch_all($db);
$model      = $models[$id] ?? null;

if (!$model && !in_array($action, ['create', 'addModel'], true)) {
    if ($id > 0) {
        accessforbidden($langs->trans('ErrorRecordNotFound'), 0);
    }
    $action = 'create';
}
if (in_array($action, ['create', 'addModel', 'edit', 'updateModel', 'cloneModel', 'deleteModel', 'confirm_deleteModel', 'saveApplication', 'syncRisks', 'resetCotation', 'confirm_resetCotation'], true) && !$permissiontoadd) {
    accessforbidden();
}

// The entities where the user changes the risks, or sees them if it cannot change any: the right of the current entity,
// checked above, says nothing of the others
$entitiesByRight = digiboard_risklibrary_entities_by_right($db, $user, $permissiontoadd ? 'write' : 'read');
$entities        = $entitiesByRight['granted'];

// A model applied out of these entities is applied here as any other, but its change would rewrite their risks
$locked = $model ? count(digiboard_risklibrary_locking_entities(digiboard_risklibrary_fetch_links($db, $model->rowid)[$model->rowid] ?? [], $entitiesByRight['denied'])) : 0;
if ($locked > 0 && in_array($action, ['edit', 'updateModel', 'deleteModel', 'confirm_deleteModel', 'syncRisks', 'resetCotation', 'confirm_resetCotation'], true)) {
    setEventMessages($langs->trans('RiskLibrarySharedLocked', $locked), null, 'errors');
    header('Location: ' . $cardUrl($model->rowid));
    exit;
}

/*
 * Actions
 */

// Create or update the model with its action plan: its change then goes to every risk created from it, in batches
if (in_array($action, ['addModel', 'updateModel'], true) && !GETPOST('cancel', 'alpha')) {
    $previous = $action === 'updateModel' ? $model : null;
    $values   = [
        'ref'         => trim(GETPOST('ref', 'alphanohtml')),
        'label'       => trim(GETPOST('label', 'alphanohtml')),
        'category'    => GETPOST('category', 'alpha') !== '' ? GETPOSTINT('category') : -1,
        'description' => trim(GETPOST('description', 'alphanohtml')),
        'cotation'    => GETPOSTINT('cotation'),
    ];
    // Label of each action of the model, empty when withdrawn; the lines added
    $actionLabels = array_intersect_key(GETPOST('action_label', 'array:alphanohtml'), $previous ? $previous->actions : []);
    $newActions   = array_values(GETPOST('action_new', 'array:alphanohtml'));

    $errors = digiboard_risklibrary_check($models, $categories, $previous ? $previous->rowid : 0, $values);
    if (!empty($errors)) {
        setEventMessages('', $errors, 'errors');
        $action = $previous ? 'edit' : 'create';
    } else {
        $result = digiboard_risklibrary_save_and_propagate($db, $user, $previous, $values, $actionLabels, $newActions);
        if ($result['id'] > 0) {
            setEventMessages($langs->trans('RiskLibrarySharedSaved'), null);
            if ($result['kept'] > 0) {
                setEventMessages($langs->trans('RiskLibrarySharedKeptLocal', $result['kept']), null);
            }
            header('Location: ' . $cardUrl($result['id'], $result['pending'] > 0 ? ['sync' => 1] : []));
            exit;
        }
        setEventMessages($result['locked'] > 0 ? $langs->trans('RiskLibrarySharedLocked', $result['locked']) : $db->lasterror(), null, 'errors');
        $action = $previous ? 'edit' : 'create';
    }
}

// Duplicate the model: a new model with the same fields and action plan, applied nowhere, opened to be changed
if ($action === 'cloneModel' && $model) {
    $values = [
        'ref'         => digiboard_risklibrary_free_ref($models, $model->ref . '-' . dol_strtoupper($langs->transnoentities('RiskLibrarySharedCopySuffix'))),
        'label'       => $model->label,
        'category'    => $model->category,
        'description' => $model->description,
        'cotation'    => $model->cotation,
    ];
    $result = digiboard_risklibrary_save_and_propagate($db, $user, null, $values, [], array_values(array_map(fn ($modelAction) => $modelAction->label, $model->actions)));
    if ($result['id'] > 0) {
        setEventMessages($langs->trans('RiskLibrarySharedCloned', $model->ref), null);
        header('Location: ' . $cardUrl($result['id'], ['action' => 'edit']));
        exit;
    }
    setEventMessages($db->lasterror(), null, 'errors');
    $action = '';
}

// Delete the model: the risks and the tasks already created stay, the library no longer updates them
if ($action === 'confirm_deleteModel' && $confirm === 'yes' && $model) {
    if (digiboard_risklibrary_delete($db, $model->rowid) > 0) {
        setEventMessages($langs->trans('RiskLibrarySharedDeleted'), null);
        header('Location: ' . $listUrl);
        exit;
    }
    setEventMessages($db->lasterror(), null, 'errors');
    $action = '';
}

// Bring the risks reassessed in their GP/UT back to the cotation of the model, their own staying in the history
if ($action === 'confirm_resetCotation' && $confirm === 'yes' && $model) {
    if (digiboard_risklibrary_mark_reset($db, $model) < 0) {
        setEventMessages($db->lasterror(), null, 'errors');
    }
    header('Location: ' . $cardUrl($model->rowid, ['sync' => 1]));
    exit;
}

// Bring the risks of the model what it became, in batches
if ($action === 'syncRisks' && $model && GETPOSTINT('batch') > 0) {
    digiboard_risklibrary_answer_sync($db, $user, [$model->rowid => $model], ['id' => (string) $model->rowid], $cardUrl($model->rowid));
}

// Application of the model, in batches: a GP/UT added gets its risk and its tasks, a GP/UT withdrawn has its risk archived
$elements = $model ? digiboard_risklibrary_fetch_elements($db, array_keys($entities)) : [];
if ($action === 'saveApplication' && $model && GETPOSTINT('batch') > 0) {
    $deadline = microtime(true) + DIGIBOARD_RISKLIBRARY_BATCH_SECONDS;
    $links    = digiboard_risklibrary_fetch_links($db, $model->rowid)[$model->rowid] ?? [];
    $counts   = ['applied' => 0, 'withdrawn' => 0, 'errors' => 0];
    $entityOf = [];
    foreach ($elements as $entity => $entityElements) {
        $entityOf += array_fill_keys(array_keys($entityElements), (int) $entity);
    }

    // The GP/UT of these entities only, less what a batch whose answer got lost already did
    $posted  = static fn (string $name): array => array_unique(array_map('intval', explode(',', GETPOST($name, 'intcomma'))));
    $changes = [];
    foreach ($posted('add') as $elementId) {
        if (isset($entityOf[$elementId]) && (empty($links[$elementId]->applied) || $links[$elementId]->risk_ref === '')) {
            $changes[$elementId] = 'add';
        }
    }
    foreach ($posted('remove') as $elementId) {
        if (isset($entityOf[$elementId]) && !empty($links[$elementId]->applied)) {
            $changes[$elementId] = 'remove';
        }
    }
    $total = GETPOSTINT('total') ?: count($changes);

    $isFirst = true;
    foreach ($changes as $elementId => $change) {
        if (!$isFirst && microtime(true) >= $deadline) {
            break;
        }
        $isFirst = false;
        unset($changes[$elementId]);

        if ($change === 'add') {
            $result = digiboard_risklibrary_apply($db, $user, $model, $entityOf[$elementId], $elementId, $links[$elementId] ?? null);
            $counts[$result > 0 ? 'applied' : 'errors']++;
        } else {
            $result = digiboard_risklibrary_withdraw($db, $user, $links[$elementId]);
            $counts[$result > 0 ? 'withdrawn' : 'errors']++;
        }
    }
    $counts = digiboard_risklibrary_add_counts($counts);

    if (!empty($changes)) {
        $next = ['action' => 'saveApplication', 'id' => $model->rowid, 'batch' => 1, 'add' => implode(',', array_keys($changes, 'add', true)), 'remove' => implode(',', array_keys($changes, 'remove', true)), 'total' => $total, 'counts' => $counts, 'token' => newToken()];
        digiboard_risklibrary_answer($db, ['total' => $total, 'left' => count($changes), 'next' => http_build_query($next)]);
    }

    setEventMessages($langs->trans('RiskLibrarySharedApplied', $counts['applied'], $counts['withdrawn']), null, $counts['errors'] > 0 ? 'warnings' : 'mesgs');
    digiboard_risklibrary_answer($db, ['total' => $total, 'left' => 0, 'url' => $cardUrl($model->rowid)]);
}

/*
 * View
 */

$isForm = in_array($action, ['create', 'edit'], true);
$title  = $model ? $model->ref . ' - ' . $model->label : $langs->transnoentities('RiskLibrarySharedNewModel');
saturne_header(0, '', $title, 'FR:Module_' . $moduleName);

if ($action === 'deleteModel' && $model) {
    print $form->formconfirm($cardUrl($model->rowid), $langs->trans('RiskLibrarySharedDeleteModel'), $langs->trans('RiskLibrarySharedConfirmDelete', $model->ref . ' - ' . $model->label), 'confirm_deleteModel', '', 'yes', 1);
}

print '<div class="notion-wrapper digiboard-risklibrary">';

$buttons = dolGetButtonTitle($langs->trans('RiskLibrarySharedBackToList'), '', 'fa fa-list', $listUrl);
if ($model && !$isForm && $permissiontoadd) {
    $lockedHelp = $locked > 0 ? $langs->trans('RiskLibrarySharedLocked', $locked) : '';
    $buttons .= dolGetButtonTitle($langs->trans('Modify'), $lockedHelp, 'fa fa-pen', $cardUrl($model->rowid, ['action' => 'edit']), '', $locked > 0 ? -2 : 1);
    $buttons .= dolGetButtonTitle($langs->trans('RiskLibrarySharedClone'), '', 'fa fa-clone', $cardUrl($model->rowid, ['action' => 'cloneModel', 'token' => newToken()]));
    $buttons .= dolGetButtonTitle($langs->trans('Delete'), $lockedHelp, 'fa fa-trash', $cardUrl($model->rowid, ['action' => 'deleteModel', 'token' => newToken()]), '', $locked > 0 ? -2 : 1);
}
print load_fiche_titre($langs->trans('SharedRiskLibrary'), $buttons, 'fontawesome_fa-book_fas');

/*
 * Form of a new model, or of the model being edited: its fields, then its action plan
 */

$actionRow = static function (string $name, string $label) use ($langs): string {
    $out  = '<div class="digiboard-risklibrary-action-row">';
    $out .= '<i class="far fa-circle"></i>';
    $out .= '<input type="text" name="' . $name . '" maxlength="255" value="' . dol_escape_htmltag($label) . '" placeholder="' . dol_escape_htmltag($langs->transnoentities('RiskLibrarySharedActionLabel')) . '">';
    $out .= '<button type="button" class="notion-btn-reset digiboard-risklibrary-action-remove" title="' . dol_escape_htmltag($langs->transnoentities('RiskLibrarySharedRemoveAction')) . '"><i class="fas fa-times"></i></button>';
    $out .= '</div>';

    return $out;
};

if ($isForm) {
    $edited = $action === 'edit' ? $model : null;

    // The exact cotation of a model imported from a risk stays offered beside those of the standard method
    if ($edited && !isset($cotations[$edited->cotation])) {
        $cotations[$edited->cotation] = '';
        ksort($cotations);
    }
    $cotationOptions = [];
    foreach ($cotations as $cotation => $levelKey) {
        $cotationOptions[$cotation] = $langs->transnoentities(digiboard_risklibrary_level_labels()[digiboard_risklibrary_level_key($cotation)]) . ' (' . $cotation . ')';
    }

    print '<form method="POST" action="' . $pageUrl . '" class="digiboard-risklibrary-form" id="digiboard-risklibrary-form">';
    print '<input type="hidden" name="token" value="' . newToken() . '">';
    print '<input type="hidden" name="action" value="' . ($edited ? 'updateModel' : 'addModel') . '">';
    if ($edited) {
        print '<input type="hidden" name="id" value="' . (int) $edited->rowid . '">';
    }

    print '<div class="digiboard-risklibrary-form-title"><i class="fas fa-' . ($edited ? 'pen' : 'plus-circle') . '"></i> ';
    print $edited ? dol_escape_htmltag($langs->transnoentities('RiskLibrarySharedEditModel', $edited->ref)) : $langs->trans('RiskLibrarySharedNewModel');
    print '</div>';

    print '<div class="digiboard-risklibrary-fields">';
    print '<div class="digiboard-risklibrary-field"><label for="ref">' . $langs->trans('RiskLibrarySharedCode') . '</label>';
    print '<input type="text" id="ref" name="ref" maxlength="128" required value="' . dol_escape_htmltag(GETPOSTISSET('ref') ? GETPOST('ref', 'alphanohtml') : ($edited->ref ?? '')) . '"' . ($edited ? '' : ' autofocus') . '></div>';
    print '<div class="digiboard-risklibrary-field"><label for="label">' . $langs->trans('Label') . '</label>';
    print '<input type="text" id="label" name="label" maxlength="255" required value="' . dol_escape_htmltag(GETPOSTISSET('label') ? GETPOST('label', 'alphanohtml') : ($edited->label ?? '')) . '"></div>';
    print '<div class="digiboard-risklibrary-field"><label for="category">' . $langs->trans('RiskLibrarySharedCategory') . '</label>';
    print $form->selectarray('category', digiboard_risklibrary_category_options($categories), GETPOSTISSET('category') ? GETPOST('category', 'alpha') : ($edited->category ?? ''), 1, 0, 0, '', 0, 0, 0, '', '', 1) . '</div>';
    print '<div class="digiboard-risklibrary-field"><label for="cotation">' . $langs->trans('RiskLibrarySharedCotation') . '</label>';
    print $form->selectarray('cotation', $cotationOptions, GETPOSTISSET('cotation') ? GETPOSTINT('cotation') : ($edited->cotation ?? 0), 0, 0, 0, '', 0, 0, 0, '', '', 1) . '</div>';
    print '<div class="digiboard-risklibrary-field is-wide"><label for="description">' . $langs->trans('Description') . '</label>';
    print '<textarea id="description" name="description" rows="3">' . dol_escape_htmltag(GETPOSTISSET('description') ? GETPOST('description', 'alphanohtml') : ($edited->description ?? ''), 0, 1) . '</textarea></div>';

    // Action plan: the actions of the model, then the lines added and not saved yet (form sent back on an error)
    $postedLabels = GETPOST('action_label', 'array:alphanohtml');
    print '<div class="digiboard-risklibrary-field is-wide"><label>' . $langs->trans('RiskLibrarySharedActionPlan') . '</label>';
    print '<div class="digiboard-risklibrary-hint">' . $langs->trans('RiskLibrarySharedActionPlanHelp') . '</div>';
    print '<div class="digiboard-risklibrary-actions">';
    foreach ($edited ? $edited->actions : [] as $actionId => $modelAction) {
        print $actionRow('action_label[' . (int) $actionId . ']', (string) ($postedLabels[$actionId] ?? $modelAction->label));
    }
    foreach (GETPOST('action_new', 'array:alphanohtml') as $newLabel) {
        if (trim((string) $newLabel) !== '') {
            print $actionRow('action_new[]', (string) $newLabel);
        }
    }
    print '<div class="digiboard-risklibrary-action-tools">';
    print '<button type="button" class="notion-action-btn digiboard-risklibrary-action-add"><i class="fas fa-plus"></i> ' . $langs->trans('RiskLibrarySharedAddAction') . '</button>';
    print '<button type="button" class="notion-action-btn digiboard-risklibrary-paste-toggle"><i class="fas fa-paste"></i> ' . $langs->trans('RiskLibrarySharedPasteActions') . '</button>';
    print '</div>';
    // A list pasted or typed, one action per line, added at once
    print '<div class="digiboard-risklibrary-paste" hidden>';
    print '<textarea rows="6" placeholder="' . dol_escape_htmltag($langs->transnoentities('RiskLibrarySharedPasteActionsHelp')) . '"></textarea>';
    print '<div class="digiboard-risklibrary-paste-footer">';
    print '<span class="digiboard-risklibrary-hint">' . $langs->trans('RiskLibrarySharedPasteActionsHelp') . '</span>';
    print '<button type="button" class="notion-action-btn is-primary digiboard-risklibrary-paste-add"><i class="fas fa-check"></i> ' . $langs->trans('RiskLibrarySharedPasteActionsAdd') . '</button>';
    print '</div>';
    print '</div>';
    print '</div>';
    print '<template id="digiboard-risklibrary-action-template">' . $actionRow('action_new[]', '') . '</template>';
    print '</div>';
    print '</div>';

    if ($edited) {
        print '<div class="digiboard-risklibrary-form-help"><i class="fas fa-sync-alt"></i>' . $langs->trans('RiskLibrarySharedEditHelp') . '</div>';
    }
    print '<div class="digiboard-risklibrary-form-footer">';
    print '<a class="button button-cancel" href="' . ($edited ? $cardUrl($edited->rowid) : $listUrl) . '">' . $langs->trans('Cancel') . '</a>';
    print '<input type="submit" class="button button-save" value="' . dol_escape_htmltag($langs->transnoentities('Save')) . '">';
    print '</div>';
    print '</form>';
}

/*
 * The model: its fields and its action plan, then where it is applied
 */

if ($model && !$isForm) {
    $modelLinks = digiboard_risklibrary_fetch_links($db, $model->rowid)[$model->rowid] ?? [];

    // Where the model is applied, the risks reassessed since in their GP/UT, which keep their cotation, and those whose
    // category or description was changed there, which the next change of the model replaces
    $appliedElements = 0;
    $appliedEntities = [];
    $diverging       = 0;
    $modified        = 0;
    foreach ($modelLinks as $link) {
        if ($link->applied && $link->risk_ref !== '') {
            $appliedElements++;
            $appliedEntities[$link->element_entity] = true;
            $diverging += digiboard_risklibrary_is_reassessed($link, $model) ? 1 : 0;
            $modified  += digiboard_risklibrary_is_modified($link, $model) ? 1 : 0;
        }
    }

    if ($action === 'resetCotation' && $diverging > 0) {
        print $form->formconfirm($cardUrl($model->rowid), $langs->trans('RiskLibrarySharedResetCotation'), $langs->trans('RiskLibrarySharedResetCotationConfirm', $diverging, $model->cotation), 'confirm_resetCotation', '', 'yes', 1);
    }

    print '<div class="digiboard-risklibrary-card">';
    print '<div class="digiboard-risklibrary-card-picto">' . digiboard_risklibrary_category_picto($categories, $model->category) . '</div>';
    print '<div class="digiboard-risklibrary-card-main">';
    print '<div class="digiboard-risklibrary-card-head">';
    print '<span class="notion-badge-ref">' . dol_escape_htmltag($model->ref) . '</span>';
    print '<span class="digiboard-risklibrary-card-label">' . dol_escape_htmltag($model->label) . '</span>';
    print digiboard_risklibrary_cotation_pill($model->cotation);
    print '</div>';
    print '<div class="notion-description-category">' . dol_escape_htmltag((string) ($categories[$model->category]['name'] ?? '')) . '</div>';
    if ($model->description !== '') {
        print '<div class="digiboard-risklibrary-card-description">' . dol_nl2br(dol_escape_htmltag($model->description, 0, 1)) . '</div>';
    }
    print '<div class="digiboard-risklibrary-card-meta">';
    if ($appliedElements === 0) {
        print '<span class="notion-empty-text">' . $langs->trans('RiskLibrarySharedNotApplied') . '</span>';
    } else {
        print '<span class="notion-tag notion-tag-workunit"><i class="fas fa-sitemap pictofixedwidth"></i> ' . $langs->trans('RiskLibrarySharedElementCount', $appliedElements) . '</span>';
        print '<span class="notion-tag notion-tag-establishment"><i class="fas fa-building pictofixedwidth"></i> ' . $langs->trans('RiskLibrarySharedEntityCountShort', count($appliedEntities)) . '</span>';
    }
    if ($diverging > 0) {
        print '<span class="notion-tag digiboard-risklibrary-tag-diverging" title="' . dol_escape_htmltag($langs->transnoentities('RiskLibrarySharedDivergingHelp')) . '"><i class="fas fa-exchange-alt pictofixedwidth"></i> ' . $langs->trans('RiskLibrarySharedDiverging', $diverging) . '</span>';
    }
    if ($modified > 0) {
        print '<span class="notion-tag digiboard-risklibrary-tag-modified" title="' . dol_escape_htmltag($langs->transnoentities('RiskLibrarySharedModifiedHelp')) . '"><i class="fas fa-pen pictofixedwidth"></i> ' . $langs->trans('RiskLibrarySharedModified', $modified) . '</span>';
    }
    if ($locked > 0 && $permissiontoadd) {
        print '<span class="notion-tag digiboard-risklibrary-tag-locked" title="' . dol_escape_htmltag($langs->transnoentities('RiskLibrarySharedLocked', $locked)) . '"><i class="fas fa-lock pictofixedwidth"></i> ' . $langs->trans('RiskLibrarySharedLockedTag', $locked) . '</span>';
    }
    if ($diverging > 0 && $locked === 0 && $permissiontoadd) {
        print '<a class="notion-action-btn digiboard-risklibrary-reset" href="' . $cardUrl($model->rowid, ['action' => 'resetCotation', 'token' => newToken()]) . '" title="' . dol_escape_htmltag($langs->transnoentities('RiskLibrarySharedResetCotationHelp')) . '"><i class="fas fa-undo"></i> ' . $langs->trans('RiskLibrarySharedResetCotation') . '</a>';
    }
    print '</div>';
    print '</div>';

    // Its action plan, one task per action on each risk created from it
    print '<div class="digiboard-risklibrary-card-plan">';
    print '<div class="digiboard-risklibrary-card-section"><i class="fas fa-tasks"></i> ' . $langs->trans('RiskLibrarySharedActionPlan') . '</div>';
    if (empty($model->actions)) {
        print '<span class="notion-empty-text">' . $langs->trans('RiskLibrarySharedNoAction') . '</span>';
    } else {
        print '<div class="notion-task-list">';
        foreach ($model->actions as $modelAction) {
            print '<div class="notion-task-item digiboard-risklibrary-plan-item">';
            print '<div class="notion-task-check pending"><i class="far fa-circle"></i></div>';
            print '<div class="notion-task-content"><span class="notion-task-title">' . dol_escape_htmltag($modelAction->label) . '</span></div>';
            print '</div>';
        }
        print '</div>';
    }
    print '</div>';
    print '</div>';

    print digiboard_risklibrary_sync_band(digiboard_risklibrary_pending($modelLinks), $pageUrl, ['id' => (string) $model->rowid], $permissiontoadd && $locked === 0);

    /*
     * Application of the model: the GP/UT of every entity, by entity, in the order of their tree
     */

    $riskList = dol_buildpath('/digiboard/view/risk_list.php', 1);

    print '<form method="POST" action="' . $pageUrl . '" class="digiboard-risklibrary-assign" id="digiboard-risklibrary-assign" autocomplete="off">';
    print '<input type="hidden" name="token" value="' . newToken() . '">';
    print '<input type="hidden" name="action" value="saveApplication">';
    print '<input type="hidden" name="id" value="' . (int) $model->rowid . '">';

    print '<div class="digiboard-risklibrary-assign-head">';
    print '<div class="digiboard-risklibrary-form-title"><i class="fas fa-sitemap"></i> ' . $langs->trans('RiskLibrarySharedApplication') . '</div>';
    print '<div class="digiboard-risklibrary-assign-tools">';
    print '<input type="search" class="digiboard-risklibrary-assign-filter" placeholder="' . dol_escape_htmltag($langs->transnoentities('RiskLibrarySharedFilterElements')) . '">';
    print '<label class="digiboard-risklibrary-assign-option"><input type="checkbox" class="digiboard-risklibrary-only-applied"> ' . $langs->trans('RiskLibrarySharedOnlyApplied') . '</label>';
    if ($permissiontoadd) {
        print '<button type="button" class="notion-action-btn digiboard-risklibrary-check-shown" data-check="1"><i class="far fa-check-square"></i> ' . $langs->trans('RiskLibrarySharedCheckShown') . '</button>';
        print '<button type="button" class="notion-action-btn digiboard-risklibrary-check-shown" data-check="0"><i class="far fa-square"></i> ' . $langs->trans('RiskLibrarySharedUncheckShown') . '</button>';
    }
    print '</div>';
    print '</div>';
    print '<div class="digiboard-risklibrary-hint">' . $langs->trans('RiskLibrarySharedApplyHelp') . '</div>';
    if (!empty($entitiesByRight['denied'])) {
        print '<div class="digiboard-risklibrary-hint"><i class="fas fa-lock pictofixedwidth"></i>' . $langs->trans($permissiontoadd ? 'RiskLibrarySharedHiddenEntities' : 'RiskLibrarySharedHiddenEntitiesRead', count($entitiesByRight['denied'])) . '</div>';
    }

    foreach ($entities as $entity => $entityName) {
        $entityElements = $elements[$entity] ?? [];
        $appliedCount   = 0;
        foreach ($entityElements as $elementId => $element) {
            $appliedCount += !empty($modelLinks[$elementId]->applied) ? 1 : 0;
        }

        print '<details class="digiboard-risklibrary-entity"' . ($appliedCount > 0 || count($entities) == 1 ? ' open' : '') . ' data-search="' . dol_escape_htmltag(dol_strtolower((string) $entityName)) . '">';
        print '<summary><i class="fas fa-chevron-right digiboard-risklibrary-chevron"></i><i class="fas fa-building opacitymedium"></i> ' . dol_escape_htmltag((string) $entityName);
        print '<span class="notion-tag ' . ($appliedCount > 0 ? 'notion-tag-workunit' : 'notion-tag-establishment') . '">' . $langs->trans('RiskLibrarySharedEntityCount', $appliedCount, count($entityElements)) . '</span>';
        print '</summary>';
        print '<div class="digiboard-risklibrary-elements">';
        if (empty($entityElements)) {
            print '<span class="notion-empty-text">' . $langs->trans('RiskLibrarySharedNoElement') . '</span>';
        } else {
            print '<div class="digiboard-risklibrary-element digiboard-risklibrary-checkall"><label><input type="checkbox" class="digiboard-risklibrary-checkall-box"' . ($permissiontoadd ? '' : ' disabled') . '> ' . $langs->trans('RiskLibrarySharedCheckAll') . '</label></div>';
        }
        foreach ($entityElements as $elementId => $element) {
            $link        = $modelLinks[$elementId] ?? null;
            $applied     = $link && $link->applied;
            $isGroupment = $element->element_type === 'groupment';
            $name        = $element->ref . ' - ' . $element->label;

            print '<div class="digiboard-risklibrary-element' . ($applied ? ' is-applied' : '') . '" style="--depth: ' . (int) $element->depth . ';" data-search="' . dol_escape_htmltag(dol_strtolower($name)) . '">';
            print '<label><input type="checkbox" name="elements[]" value="' . (int) $elementId . '"' . ($applied ? ' checked' : '') . ($applied && $link->risk_ref === '' ? ' data-missing="1"' : '') . ($permissiontoadd ? '' : ' disabled') . '>';
            print '<i class="fas ' . ($isGroupment ? 'fa-folder digiboard-risklibrary-icon-groupment' : 'fa-sitemap digiboard-risklibrary-icon-workunit') . '" title="' . dol_escape_htmltag($langs->transnoentities($isGroupment ? 'Groupment' : 'WorkUnit')) . '"></i>';
            print '<span class="digiboard-risklibrary-element-name">' . dol_escape_htmltag($name) . '</span></label>';
            if ($applied && $link->risk_ref !== '') {
                $openUrl = $riskList . '?action=openrisk&open_id=' . $link->fk_risk . '&open_entity=' . (int) $entity . '&token=' . newToken();
                print '<a href="' . $openUrl . '" class="notion-badge-ref">' . dol_escape_htmltag($link->risk_ref) . '</a>';
                if ($link->cotation !== null) {
                    $isDiverging = digiboard_risklibrary_is_reassessed($link, $model);
                    print digiboard_risklibrary_cotation_pill($link->cotation, true, $isDiverging ? $langs->transnoentities('RiskLibrarySharedDivergingTitle', $link->cotation, $model->cotation) : '', $isDiverging ? 'is-diverging' : '');
                }
                if (digiboard_risklibrary_is_modified($link, $model)) {
                    print '<i class="fas fa-pen digiboard-risklibrary-modified" title="' . dol_escape_htmltag($langs->transnoentities('RiskLibrarySharedModifiedTitle')) . '"></i>';
                }
            } elseif ($applied) {
                print '<span class="digiboard-risklibrary-missing">' . $langs->trans('RiskLibrarySharedRiskMissing') . '</span>';
            } elseif ($link && $link->risk_ref !== '') {
                print '<span class="notion-empty-text">' . $langs->trans('RiskLibrarySharedWithdrawn', dol_escape_htmltag($link->risk_ref)) . '</span>';
            }
            print '</div>';
        }
        print '</div>';
        print '</details>';
    }

    print '<div class="digiboard-risklibrary-assign-footer">';
    print digiboard_risklibrary_progress();
    print '<span class="digiboard-risklibrary-checked-count" data-label="' . dol_escape_htmltag($langs->transnoentities('RiskLibrarySharedCheckedCount', '%s')) . '"></span>';
    if ($permissiontoadd) {
        print '<input type="submit" class="button button-save" value="' . dol_escape_htmltag($langs->transnoentities('RiskLibrarySharedSaveApplication')) . '">';
    }
    print '</div>';
    print '</form>';
}

print '</div>'; // end notion-wrapper

print digiboard_risklibrary_category_select_script('category');
print digiboard_risklibrary_batch_script($model ? $cardUrl($model->rowid) : $pageUrl);

// Action plan lines added, pasted and withdrawn; application tree checked by entity or as shown, filtered and counted
print '<script>
(function () {
    var actions = document.querySelector(".digiboard-risklibrary-actions");
    if (actions) {
        var tools = actions.querySelector(".digiboard-risklibrary-action-tools"), paste = actions.querySelector(".digiboard-risklibrary-paste");
        var addRow = function (label) {
            var row = document.getElementById("digiboard-risklibrary-action-template").content.firstElementChild.cloneNode(true);
            row.querySelector("input").value = label;
            actions.insertBefore(row, tools);
            return row;
        };
        // One action per line, the bullets and numbers of a list left out
        var addLines = function (text) {
            var labels = text.split(/\r\n|\r|\n/).map(function (line) {
                return line.replace(/^\s*(?:[-*•–●▪]+|\d+[.)])\s*/, "").trim();
            }).filter(function (line) { return line !== ""; });
            labels.forEach(addRow);
            return labels.length;
        };
        actions.querySelector(".digiboard-risklibrary-action-add").addEventListener("click", function () {
            addRow("").querySelector("input").focus();
        });
        actions.querySelector(".digiboard-risklibrary-paste-toggle").addEventListener("click", function () {
            paste.hidden = !paste.hidden;
            if (!paste.hidden) {
                paste.querySelector("textarea").focus();
            }
        });
        actions.querySelector(".digiboard-risklibrary-paste-add").addEventListener("click", function () {
            var area = paste.querySelector("textarea");
            if (addLines(area.value) > 0) {
                area.value = "";
                paste.hidden = true;
            }
        });
        // Several lines pasted into an action make as many actions
        actions.addEventListener("paste", function (event) {
            var input = event.target, text = (event.clipboardData || window.clipboardData).getData("text");
            if (!input.matches(".digiboard-risklibrary-action-row input") || input.readOnly || !/[\r\n]/.test(text.trim())) {
                return;
            }
            event.preventDefault();
            var row = input.closest(".digiboard-risklibrary-action-row");
            if (input.value.trim() === "" && input.name.indexOf("action_new") === 0) {
                row.remove();
            }
            addLines(text);
        });
        actions.addEventListener("click", function (event) {
            var button = event.target.closest(".digiboard-risklibrary-action-remove");
            if (!button) {
                return;
            }
            var row = button.closest(".digiboard-risklibrary-action-row"), input = row.querySelector("input");
            if (input.name.indexOf("action_new") === 0) {
                row.remove();
            } else if (row.classList.toggle("is-removed")) {
                // Sent empty, which withdraws the action; its label stays in sight, struck through
                input.dataset.label = input.value;
                input.dataset.placeholder = input.placeholder;
                input.placeholder = input.value;
                input.value = "";
                input.readOnly = true;
            } else {
                input.value = input.dataset.label || "";
                input.placeholder = input.dataset.placeholder || "";
                input.readOnly = false;
            }
        });
    }

    var assign = document.getElementById("digiboard-risklibrary-assign");
    if (!assign) {
        return;
    }
    var boxes = assign.querySelectorAll("input[name=\'elements[]\']"), counter = assign.querySelector(".digiboard-risklibrary-checked-count");
    var filter = assign.querySelector(".digiboard-risklibrary-assign-filter"), onlyApplied = assign.querySelector(".digiboard-risklibrary-only-applied");
    var count = function () {
        var checked = Array.prototype.filter.call(boxes, function (box) { return box.checked; }).length;
        counter.textContent = counter.dataset.label.replace("%s", checked);
    };
    var shown = function (element) {
        return element.style.display !== "none" && element.closest("details").style.display !== "none";
    };
    assign.addEventListener("change", function (event) {
        if (event.target.classList.contains("digiboard-risklibrary-checkall-box")) {
            event.target.closest("details").querySelectorAll("input[name=\'elements[]\']").forEach(function (box) {
                if (shown(box.closest(".digiboard-risklibrary-element"))) {
                    box.checked = event.target.checked;
                }
            });
        }
        count();
    });
    // Check or uncheck the GP/UT shown, in every entity, as the filters leave them
    assign.querySelectorAll(".digiboard-risklibrary-check-shown").forEach(function (button) {
        button.addEventListener("click", function () {
            var check = button.dataset.check === "1";
            boxes.forEach(function (box) {
                if (shown(box.closest(".digiboard-risklibrary-element"))) {
                    box.checked = check;
                }
            });
            count();
        });
    });
    var applyFilters = function () {
        var term = filter.value.trim().toLowerCase(), applied = onlyApplied.checked;
        assign.querySelectorAll("details.digiboard-risklibrary-entity").forEach(function (entity) {
            var entityMatch = term === "" || entity.dataset.search.indexOf(term) !== -1, visible = 0;
            entity.querySelectorAll(".digiboard-risklibrary-element[data-search]").forEach(function (element) {
                var match = (entityMatch || element.dataset.search.indexOf(term) !== -1) && (!applied || element.classList.contains("is-applied"));
                element.style.display = match ? "" : "none";
                visible += match ? 1 : 0;
            });
            entity.style.display = (entityMatch && !applied) || visible > 0 ? "" : "none";
            if ((term !== "" || applied) && visible > 0) {
                entity.open = true;
            }
        });
    };
    filter.addEventListener("input", applyFilters);
    onlyApplied.addEventListener("change", applyFilters);
    // Only what changes, in two lists: hundreds of boxes would go beyond the number of fields PHP accepts
    assign.addEventListener("submit", function (event) {
        event.preventDefault();
        var add = [], remove = [], body = new URLSearchParams();
        boxes.forEach(function (box) {
            if (box.checked && (!box.defaultChecked || box.dataset.missing)) {
                add.push(box.value);
            } else if (!box.checked && box.defaultChecked) {
                remove.push(box.value);
            }
        });
        ["token", "action", "id"].forEach(function (name) {
            body.set(name, assign.querySelector("input[name=" + name + "]").value);
        });
        body.set("batch", "1");
        body.set("add", add.join(","));
        body.set("remove", remove.join(","));
        assign.classList.add("is-running");
        assign.querySelectorAll("input[type=checkbox]").forEach(function (box) {
            box.disabled = true;
        });
        window.digiboardBatch(assign.querySelector(".digiboard-risklibrary-progress"), assign.getAttribute("action"), body);
    });
    count();
})();
</script>';

// End of page
llxFooter();
$db->close();
