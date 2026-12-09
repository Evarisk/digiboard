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
 * \file    view/elementlibrary.php
 * \ingroup digiboard
 * \brief   GP/UT models of the shared library (#155): the generic GP/UT with the risk models they carry, their import from
 *          a groupment of any entity, and their application to every entity, by creating the GP/UT or binding the one the
 *          entity already has. Laid out as the shared risk library (view/risklibrary.php), whose styles it reuses.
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

require_once __DIR__ . '/../lib/digiboard_elementlibrary.lib.php';

// Load translation files required by the page
saturne_load_langs(['digiboard@digiboard']);
$langs->load('digiriskdolibarr@digiriskdolibarr');

// Security check - The library makes GP/UT, risks and tasks in every entity: the rights of the risks apply
$permissiontoread = $user->hasRight('digiboard', 'read') && $user->hasRight('digiriskdolibarr', 'risk', 'read');
$permissiontoadd  = $permissiontoread && $user->hasRight('digiriskdolibarr', 'risk', 'write') && $user->hasRight('digiriskdolibarr', 'digiriskelement', 'write');
if (!$permissiontoread) {
    accessforbidden();
}

$title   = $langs->transnoentities('ElementLibrary');
$helpUrl = 'FR:Module_' . $moduleName;

if (!isModEnabled('digiriskdolibarr')) {
    saturne_header(0, '', $title, $helpUrl);
    print load_fiche_titre($title, '', 'fa-sitemap');
    print '<div class="warning paddingtopbottom">' . $langs->trans('ModuleDigiriskDolibarrRequired') . '</div>';
    llxFooter();
    $db->close();
    exit;
}

dol_include_once('/digiriskdolibarr/class/digiriskelement.class.php');
dol_include_once('/digiriskdolibarr/class/riskanalysis/risk.class.php');
dol_include_once('/digiriskdolibarr/class/riskanalysis/riskassessment.class.php');

// Get parameters
$action      = GETPOST('action', 'aZ09');
$confirm     = GETPOST('confirm', 'alpha');
$modelId     = GETPOSTINT('modelid');
$searchModel = trim(GETPOST('search_model', 'alphanohtml'));
$typeFilter  = GETPOST('type_filter', 'aZ09');
$typeFilter  = in_array($typeFilter, ['workunit', 'groupment'], true) ? $typeFilter : 'all';
$pageUrl     = $_SERVER['PHP_SELF'];

$form       = new Form($db);
$categories = digiboard_risklibrary_categories();
$models     = digiboard_elementlibrary_fetch_all($db);
$riskModels = digiboard_risklibrary_fetch_all($db);
$typeLabels = ['workunit' => 'WorkUnit', 'groupment' => 'Groupment'];

// The filters follow the links and the forms of the page, the list comes back as it was left
$filterParams = array_filter(['search_model' => $searchModel, 'type_filter' => $typeFilter !== 'all' ? $typeFilter : '']);
$listUrl      = $pageUrl . (!empty($filterParams) ? '?' . http_build_query($filterParams) : '');
$linkUrl      = static fn (array $params): string => $pageUrl . '?' . http_build_query($params + $filterParams + ['token' => newToken()]);
$filterInputs = '';
foreach ($filterParams as $name => $value) {
    $filterInputs .= '<input type="hidden" name="' . $name . '" value="' . dol_escape_htmltag($value) . '">';
}

// The entities the user reaches and their GP/UT, in the order of their tree
$entities = digiboard_risklibrary_entities($db);
$elements = digiboard_risklibrary_fetch_elements($db, array_keys($entities));

/*
 * Actions
 */

// Create or update a model with its risk models: its change goes to every GP/UT linked to it
if (in_array($action, ['addModel', 'updateModel'], true) && $permissiontoadd && !GETPOST('cancel', 'alpha')) {
    $previous = $action === 'updateModel' ? ($models[$modelId] ?? null) : null;
    $values   = [
        'ref'          => trim(GETPOST('ref', 'alphanohtml')),
        'element_type' => GETPOST('element_type', 'aZ09'),
        'label'        => trim(GETPOST('label', 'alphanohtml')),
        'description'  => trim(GETPOST('description', 'alphanohtml')),
    ];
    // Risk models checked, each with the risk it was imported from, kept
    $risks = [];
    foreach (GETPOST('risks', 'array:int') as $riskModelId) {
        if (isset($riskModels[(int) $riskModelId])) {
            $risks[(int) $riskModelId] = $previous->risks[(int) $riskModelId] ?? 0;
        }
    }

    $errors = digiboard_elementlibrary_check($models, $previous ? $previous->rowid : 0, $values);
    if ($action === 'updateModel' && !$previous) {
        $errors[] = $langs->trans('ErrorRecordNotFound');
    }
    if (!empty($errors)) {
        setEventMessages('', $errors, 'errors');
        $action = $previous ? 'edit' : 'create';
    } else {
        $result = digiboard_elementlibrary_save_and_propagate($db, $user, $previous, $values, $risks);
        if ($result['id'] > 0) {
            setEventMessages($langs->trans('RiskLibrarySharedSaved'), null);
            if ($result['updated'] > 0) {
                setEventMessages($langs->trans('ElementLibraryPropagated', $result['updated']), null);
            }
            if ($result['errors'] > 0) {
                setEventMessages($langs->trans('ElementLibraryPropagateErrors', $result['errors']), null, 'warnings');
            }
            header('Location: ' . $listUrl);
            exit;
        }
        setEventMessages($db->lasterror(), null, 'errors');
        $action = $previous ? 'edit' : 'create';
    }
}

// Delete a model: its GP/UT and their risks stay, the library no longer updates them
if ($action === 'confirm_deleteModel' && $confirm === 'yes' && $permissiontoadd && isset($models[$modelId])) {
    if (digiboard_elementlibrary_delete($db, $modelId) > 0) {
        setEventMessages($langs->trans('RiskLibrarySharedDeleted'), null);
    } else {
        setEventMessages($db->lasterror(), null, 'errors');
    }
    header('Location: ' . $listUrl);
    exit;
}

// Import of the GP/UT under a groupment of an entity the user reaches
if ($action === 'importGroupment' && $permissiontoadd) {
    $groupmentId = GETPOSTINT('groupment');
    $reachable   = false;
    foreach ($elements as $entityElements) {
        $reachable = $reachable || (isset($entityElements[$groupmentId]) && $entityElements[$groupmentId]->element_type === 'groupment');
    }
    if (!$reachable) {
        setEventMessages($langs->trans('ErrorRecordNotFound'), null, 'errors');
    } else {
        $report = digiboard_elementlibrary_import_groupment($db, $user, $groupmentId, $categories);
        setEventMessages($langs->trans('ElementLibraryImportDone', $report['models'], $report['risks']), null, empty($report['errors']) ? 'mesgs' : 'warnings');
        if (!empty($report['errors'])) {
            setEventMessages('', $report['errors'], 'errors');
        }
    }
    header('Location: ' . $listUrl);
    exit;
}

// GP/UT already linked to a model, which cannot be bound to another one, and the GP/UT the models came from, which are
// the library itself and are never bound
$links          = digiboard_elementlibrary_fetch_links($db);
$linkedElements = [];
foreach ($links as $linkModelId => $modelLinks) {
    foreach ($modelLinks as $link) {
        if ($link->applied) {
            $linkedElements[$link->fk_element] = $linkModelId;
        }
    }
}
$sourceElements = [];
$sourceParents  = [];
foreach ($models as $model) {
    if ($model->fk_source_element > 0) {
        $sourceElements[$model->fk_source_element] = (int) $model->rowid;
        $sourceParents[(int) ($elements[$model->source_entity][$model->fk_source_element]->fk_parent ?? 0)] = true;
    }
}
// The groupment that holds the generic GP/UT is no place to create a copy of them
unset($sourceParents[0]);

// Application of a model: for each entity, keep, withdraw, bind an existing GP/UT or create one
if ($action === 'saveApplication' && $permissiontoadd && isset($models[$modelId])) {
    $model      = $models[$modelId];
    $targets    = GETPOST('target', 'array');
    $riskLinks  = digiboard_risklibrary_fetch_links($db);
    $counts     = ['created' => 0, 'bound' => 0, 'withdrawn' => 0, 'unshared' => 0, 'errors' => 0];

    foreach ($entities as $entity => $entityName) {
        $choice  = isset($targets[$entity]) ? (string) $targets[$entity] : 'keep';
        $link    = $links[$modelId][$entity] ?? null;
        $applied = $link && $link->applied;
        if ($choice === 'keep') {
            continue;
        }

        if ($choice === '') {
            if ($applied) {
                $result = digiboard_elementlibrary_withdraw($db, $user, $model, $link, $riskLinks);
                $counts[$result > 0 ? 'withdrawn' : 'errors']++;
            }
            continue;
        }

        if (!preg_match('/^(bind|create):(\d+)$/', $choice, $matches)) {
            continue;
        }
        [, $mode, $target] = $matches;
        $target            = (int) $target;
        $entityElements    = $elements[$entity] ?? [];
        $valid             = $mode === 'bind'
            ? isset($entityElements[$target]) && $entityElements[$target]->element_type === $model->element_type && !isset($sourceElements[$target]) && (!isset($linkedElements[$target]) || $linkedElements[$target] === $modelId)
            : $target === 0 || (isset($entityElements[$target]) && $entityElements[$target]->element_type === 'groupment');
        if (!$valid || ($mode === 'bind' && $applied && $link->fk_element === $target)) {
            continue;
        }

        // Another GP/UT of the entity takes the place of the one linked so far
        if ($applied) {
            if (digiboard_elementlibrary_withdraw($db, $user, $model, $link, $riskLinks) <= 0) {
                $counts['errors']++;
                continue;
            }
            $link->applied = 0;
            // Its risks were just archived: the same GP/UT restored below must see them so, to restore them too
            $riskLinks = digiboard_risklibrary_fetch_links($db);
        }

        $result = digiboard_elementlibrary_apply($db, $user, $model, (int) $entity, $mode, $target, $link, $riskModels, $riskLinks);
        $counts[$result['result'] > 0 ? ($mode === 'bind' ? 'bound' : 'created') : 'errors']++;
        $counts['unshared'] += $result['unshared'];
    }

    setEventMessages($langs->trans('ElementLibraryApplied', $counts['created'], $counts['bound'], $counts['withdrawn']), null, $counts['errors'] > 0 ? 'warnings' : 'mesgs');
    if ($counts['unshared'] > 0) {
        setEventMessages($langs->trans('ElementLibraryUnshared', $counts['unshared']), null);
    }
    header('Location: ' . $linkUrl(['action' => 'assign', 'modelid' => $modelId]) . '#digiboard-elementlibrary-assign');
    exit;
}

/*
 * View
 */

saturne_header(0, '', $title, $helpUrl);

// A risk model opens on its card in the shared risk library
$riskCardUrl = dol_buildpath('/digiboard/view/risklibrary_card.php', 1);
$typeIcon    =static function (string $type) use ($langs, $typeLabels): string {
    $isGroupment = $type === 'groupment';

    return '<i class="fas ' . ($isGroupment ? 'fa-folder digiboard-risklibrary-icon-groupment' : 'fa-sitemap digiboard-risklibrary-icon-workunit') . '" title="' . dol_escape_htmltag($langs->transnoentities($typeLabels[$type] ?? 'WorkUnit')) . '"></i>';
};

if ($action === 'deleteModel' && isset($models[$modelId])) {
    print $form->formconfirm($linkUrl(['modelid' => $modelId]), $langs->trans('RiskLibrarySharedDeleteModel'), $langs->trans('ElementLibraryConfirmDelete', $models[$modelId]->ref . ' - ' . $models[$modelId]->label), 'confirm_deleteModel', '', 'yes', 1);
}

print '<div class="notion-wrapper digiboard-risklibrary digiboard-elementlibrary">';

$buttons  = dolGetButtonTitle($langs->trans('SharedRiskLibraryMenu'), '', 'fa fa-book', dol_buildpath('/digiboard/view/risklibrary.php', 1));
$buttons .= dolGetButtonTitle($langs->trans('RiskLibrarySharedNewModel'), '', 'fa fa-plus-circle', $linkUrl(['action' => 'create']) . '#digiboard-elementlibrary-form', '', $permissiontoadd ? 1 : 0);
print load_fiche_titre($title, $buttons, 'fontawesome_fa-sitemap_fas');
print '<div class="digiboard-risklibrary-intro">' . $langs->trans('ElementLibraryIntro') . '</div>';

// Counters by type, which filter the list
$typeCounts = ['workunit' => 0, 'groupment' => 0];
foreach ($models as $model) {
    $typeCounts[$model->element_type] = ($typeCounts[$model->element_type] ?? 0) + 1;
}
$metricUrl = static fn (string $type): string => $pageUrl . '?' . http_build_query(array_filter(['search_model' => $searchModel, 'type_filter' => $type !== 'all' ? $type : '']));
print '<div class="notion-metrics-bar">';
print '<a href="' . $metricUrl('all') . '" class="notion-metric-pill metric-all' . ($typeFilter === 'all' ? ' active' : '') . '"><span class="notion-metric-count">' . count($models) . '</span> ' . $langs->trans('RiskLibrarySharedAllModels') . '</a>';
foreach (['workunit' => 'ElementLibraryWorkunits', 'groupment' => 'ElementLibraryGroupments'] as $type => $labelKey) {
    print '<a href="' . $metricUrl($type) . '" class="notion-metric-pill metric-all' . ($typeFilter === $type ? ' active' : '') . '"><span class="notion-metric-count">' . $typeCounts[$type] . '</span> ' . $langs->trans($labelKey) . '</a>';
}
print '</div>';

// Search on the left, import from a groupment on the right
print '<div class="notion-filter-card digiboard-elementlibrary-toolbar">';
print '<form method="GET" action="' . $pageUrl . '" class="notion-search-group">';
if ($typeFilter !== 'all') {
    print '<input type="hidden" name="type_filter" value="' . $typeFilter . '">';
}
print '<input type="text" name="search_model" value="' . dol_escape_htmltag($searchModel) . '" placeholder="' . dol_escape_htmltag($langs->transnoentities('ElementLibrarySearch')) . '">';
print '<input type="submit" class="button" value="' . dol_escape_htmltag($langs->transnoentities('Search')) . '">';
if (!empty($filterParams)) {
    print '<a href="' . $pageUrl . '" class="notion-btn-reset" title="' . dol_escape_htmltag($langs->transnoentities('Reset')) . '"><i class="fas fa-times"></i></a>';
}
print '</form>';
if ($permissiontoadd) {
    print '<form method="POST" action="' . $pageUrl . '" class="digiboard-elementlibrary-import">';
    print '<input type="hidden" name="token" value="' . newToken() . '">';
    print '<input type="hidden" name="action" value="importGroupment">';
    print $filterInputs;
    print $form->textwithpicto($langs->trans('ElementLibraryImport'), $langs->trans('ElementLibraryImportHelp'));
    print '<select name="groupment" id="groupment" class="minwidth300 maxwidth500" required>';
    print '<option value="">' . dol_escape_htmltag($langs->transnoentities('ElementLibraryImportChoose')) . '</option>';
    foreach ($entities as $entity => $entityName) {
        $groupments = array_filter($elements[$entity] ?? [], static fn ($element) => $element->element_type === 'groupment');
        if (empty($groupments)) {
            continue;
        }
        print '<optgroup label="' . dol_escape_htmltag((string) $entityName) . '">';
        foreach ($groupments as $groupmentId => $groupment) {
            print '<option value="' . (int) $groupmentId . '">' . str_repeat('&nbsp;&nbsp;', (int) $groupment->depth) . dol_escape_htmltag($groupment->ref . ' - ' . $groupment->label) . '</option>';
        }
        print '</optgroup>';
    }
    print '</select>';
    print ajax_combobox('groupment');
    print '<input type="submit" class="button" value="' . dol_escape_htmltag($langs->transnoentities('Import')) . '">';
    print '</form>';
}
print '</div>';

/*
 * Form of a new model, or of the model being edited: its fields, then the risk models it carries
 */

if ((($action === 'create') || ($action === 'edit' && isset($models[$modelId]))) && $permissiontoadd) {
    $model        = $action === 'edit' ? $models[$modelId] : null;
    $checkedRisks = GETPOSTISSET('ref') ? array_flip(array_map('intval', GETPOST('risks', 'array:int'))) : ($model ? $model->risks : []);

    print '<form method="POST" action="' . $pageUrl . '" class="digiboard-risklibrary-form" id="digiboard-elementlibrary-form">';
    print '<input type="hidden" name="token" value="' . newToken() . '">';
    print '<input type="hidden" name="action" value="' . ($model ? 'updateModel' : 'addModel') . '">';
    print $filterInputs;
    if ($model) {
        print '<input type="hidden" name="modelid" value="' . (int) $model->rowid . '">';
    }

    print '<div class="digiboard-risklibrary-form-title"><i class="fas fa-' . ($model ? 'pen' : 'plus-circle') . '"></i> ';
    print $model ? dol_escape_htmltag($langs->transnoentities('RiskLibrarySharedEditModel', $model->ref)) : $langs->trans('RiskLibrarySharedNewModel');
    print '</div>';

    print '<div class="digiboard-risklibrary-fields">';
    print '<div class="digiboard-risklibrary-field"><label for="ref">' . $langs->trans('RiskLibrarySharedCode') . '</label>';
    print '<input type="text" id="ref" name="ref" maxlength="128" required value="' . dol_escape_htmltag(GETPOSTISSET('ref') ? GETPOST('ref', 'alphanohtml') : ($model->ref ?? '')) . '"></div>';
    print '<div class="digiboard-risklibrary-field"><label for="element_type">' . $langs->trans('ElementLibraryType') . '</label>';
    $typeOptions = ['workunit' => $langs->transnoentities('WorkUnit'), 'groupment' => $langs->transnoentities('Groupment')];
    print $form->selectarray('element_type', $typeOptions, GETPOSTISSET('element_type') ? GETPOST('element_type', 'aZ09') : ($model->element_type ?? 'workunit'), 0, 0, 0, '', 0, 0, 0, '', '', 1) . '</div>';
    print '<div class="digiboard-risklibrary-field is-wide"><label for="label">' . $langs->trans('Label') . '</label>';
    print '<input type="text" id="label" name="label" maxlength="255" required value="' . dol_escape_htmltag(GETPOSTISSET('label') ? GETPOST('label', 'alphanohtml') : ($model->label ?? '')) . '"></div>';
    print '<div class="digiboard-risklibrary-field is-wide"><label for="description">' . $langs->trans('Description') . '</label>';
    print '<textarea id="description" name="description" rows="3">' . dol_escape_htmltag(GETPOSTISSET('description') ? GETPOST('description', 'alphanohtml') : ($model->description ?? ''), 0, 1) . '</textarea></div>';

    // Risk models of the library the GP/UT carries
    print '<div class="digiboard-risklibrary-field is-wide"><label>' . $langs->trans('ElementLibraryRisks') . '</label>';
    print '<div class="digiboard-risklibrary-hint">' . $langs->trans('ElementLibraryRisksHelp') . '</div>';
    if (empty($riskModels)) {
        print '<span class="notion-empty-text">' . $langs->trans('ElementLibraryNoRiskModel') . '</span>';
    } else {
        print '<input type="search" class="digiboard-risklibrary-assign-filter digiboard-elementlibrary-risk-filter" placeholder="' . dol_escape_htmltag($langs->transnoentities('ElementLibraryFilterRisks')) . '">';
        print '<div class="digiboard-risklibrary-elements digiboard-elementlibrary-risks">';
        foreach ($riskModels as $riskModelId => $riskModel) {
            $name = $riskModel->ref . ' - ' . $riskModel->label;
            print '<div class="digiboard-risklibrary-element' . (isset($checkedRisks[$riskModelId]) ? ' is-applied' : '') . '" data-search="' . dol_escape_htmltag(dol_strtolower($name . ' ' . ($categories[$riskModel->category]['name'] ?? ''))) . '">';
            print '<label><input type="checkbox" name="risks[]" value="' . (int) $riskModelId . '"' . (isset($checkedRisks[$riskModelId]) ? ' checked' : '') . '>';
            print digiboard_risklibrary_category_picto($categories, $riskModel->category);
            print ' <span class="notion-badge-ref">' . dol_escape_htmltag($riskModel->ref) . '</span>';
            print ' <span class="digiboard-risklibrary-element-name">' . dol_escape_htmltag($riskModel->label) . '</span></label>';
            print digiboard_risklibrary_cotation_pill((int) $riskModel->cotation, true);
            print '</div>';
        }
        print '</div>';
    }
    print '</div>';
    print '</div>';

    if ($model) {
        print '<div class="digiboard-risklibrary-form-help"><i class="fas fa-sync-alt"></i>' . $langs->trans('ElementLibraryEditHelp') . '</div>';
    }
    print '<div class="digiboard-risklibrary-form-footer">';
    print '<a class="button button-cancel" href="' . $listUrl . '">' . $langs->trans('Cancel') . '</a>';
    print '<input type="submit" class="button button-save" value="' . dol_escape_htmltag($langs->transnoentities('Save')) . '">';
    print '</div>';
    print '</form>';
}

/*
 * List of the models
 */

$visibleModels = array_filter($models, static function (stdClass $model) use ($typeFilter, $searchModel, $riskModels): bool {
    if ($typeFilter !== 'all' && $model->element_type !== $typeFilter) {
        return false;
    }
    if ($searchModel === '') {
        return true;
    }
    $haystack = implode(' ', array_merge([$model->ref, $model->label, $model->description], array_map(fn ($id) => ($riskModels[$id]->ref ?? '') . ' ' . ($riskModels[$id]->label ?? ''), array_keys($model->risks))));

    return mb_stripos($haystack, $searchModel) !== false;
});

print '<div class="notion-table-card">';
print '<table class="notion-table">';
print '<thead><tr>';
print '<th class="notion-col-ref">' . $langs->trans('RiskLibrarySharedCode') . '</th>';
print '<th class="center notion-col-category">' . $langs->trans('ElementLibraryType') . '</th>';
print '<th class="notion-col-description">' . $langs->trans('RiskLibrarySharedModel') . '</th>';
print '<th class="digiboard-risklibrary-col-plan"><i class="fas fa-exclamation-triangle"></i> ' . $langs->trans('ElementLibraryRisks') . '</th>';
print '<th class="digiboard-risklibrary-col-application">' . $langs->trans('RiskLibrarySharedApplication') . '</th>';
print '<th class="digiboard-risklibrary-col-buttons"></th>';
print '</tr></thead>';
print '<tbody>';

if (empty($visibleModels)) {
    print '<tr><td colspan="6"><span class="notion-empty-text">' . $langs->trans(empty($models) ? 'ElementLibraryNoModel' : 'RiskLibrarySharedNoMatch') . '</span></td></tr>';
}

foreach ($visibleModels as $model) {
    $applied = 0;
    $bound   = 0;
    foreach ($links[$model->rowid] ?? [] as $link) {
        if ($link->applied) {
            $applied++;
            $bound += $link->origin === 'bound' ? 1 : 0;
        }
    }
    $isSelected = in_array($action, ['assign', 'edit'], true) && $modelId === $model->rowid;

    print '<tr' . ($isSelected ? ' class="is-selected"' : '') . '>';
    print '<td class="nowraponall notion-col-ref"><span class="notion-badge-ref">' . dol_escape_htmltag($model->ref) . '</span></td>';
    print '<td class="center notion-col-category">' . $typeIcon($model->element_type) . '</td>';

    print '<td class="notion-col-description">';
    print '<div class="notion-description">' . dol_escape_htmltag($model->label) . '</div>';
    if ($model->description !== '') {
        print '<div class="digiboard-risklibrary-description">' . dol_nl2br(dol_escape_htmltag(dol_string_nohtmltag($model->description, 0), 0, 1)) . '</div>';
    }
    if ($model->fk_source_element > 0) {
        print '<div class="notion-description-category">' . $langs->trans('ElementLibraryImportedFrom', $entities[$model->source_entity] ?? $model->source_entity) . '</div>';
    }
    print '</td>';

    print '<td class="digiboard-risklibrary-col-plan">';
    if (empty($model->risks)) {
        print '<span class="notion-empty-text">' . $langs->trans('ElementLibraryNoRisk') . '</span>';
    } else {
        print '<div class="notion-task-summary"><span class="notion-task-summary-label">' . $langs->trans('ElementLibraryRiskCount', count($model->risks)) . '</span></div>';
        print '<div class="notion-task-list">';
        foreach (array_keys($model->risks) as $riskModelId) {
            if (!isset($riskModels[$riskModelId])) {
                continue;
            }
            $riskModel = $riskModels[$riskModelId];
            print '<div class="notion-task-item digiboard-risklibrary-plan-item">';
            print '<div class="notion-task-check pending">' . digiboard_risklibrary_cotation_pill((int) $riskModel->cotation, true) . '</div>';
            print '<div class="notion-task-content"><a class="notion-task-title" href="' . $riskCardUrl . '?id=' . (int) $riskModelId . '">' . dol_escape_htmltag($riskModel->ref . ' - ' . $riskModel->label) . '</a></div>';
            print '</div>';
        }
        print '</div>';
    }
    print '</td>';

    print '<td class="digiboard-risklibrary-col-application"><div class="digiboard-risklibrary-application">';
    if ($applied === 0) {
        print '<span class="notion-empty-text">' . $langs->trans('RiskLibrarySharedNotApplied') . '</span>';
    } else {
        print '<span class="notion-tag notion-tag-establishment"><i class="fas fa-building pictofixedwidth"></i> ' . $langs->trans('RiskLibrarySharedEntityCountShort', $applied) . '</span>';
        if ($bound > 0) {
            print '<span class="notion-tag notion-tag-workunit"><i class="fas fa-link pictofixedwidth"></i> ' . $langs->trans('ElementLibraryBoundCount', $bound) . '</span>';
        }
    }
    print '</div></td>';

    print '<td class="digiboard-risklibrary-col-buttons"><div class="digiboard-risklibrary-buttons">';
    print '<a class="notion-action-btn is-primary" href="' . $linkUrl(['action' => 'assign', 'modelid' => $model->rowid]) . '#digiboard-elementlibrary-assign"><i class="fas fa-building"></i> ' . $langs->trans('RiskLibrarySharedApply') . '</a>';
    if ($permissiontoadd) {
        print '<a class="notion-action-btn is-icon" href="' . $linkUrl(['action' => 'edit', 'modelid' => $model->rowid]) . '#digiboard-elementlibrary-form" title="' . dol_escape_htmltag($langs->transnoentities('Modify')) . '"><i class="fas fa-pen"></i></a>';
        print '<a class="notion-action-btn is-icon is-danger" href="' . $linkUrl(['action' => 'deleteModel', 'modelid' => $model->rowid]) . '" title="' . dol_escape_htmltag($langs->transnoentities('Delete')) . '"><i class="fas fa-trash-alt"></i></a>';
    }
    print '</div></td>';
    print '</tr>';
}

print '</tbody>';
print '</table>';
print '</div>';

/*
 * Application of a model: one line per entity, with what it has now and what to do
 */

if ($action === 'assign' && isset($models[$modelId])) {
    $model      = $models[$modelId];
    $modelLinks = $links[$modelId] ?? [];
    $excluded   = array_diff_key($linkedElements, array_filter($linkedElements, static fn ($id) => $id === $modelId)) + $sourceElements;
    $candidates = digiboard_elementlibrary_candidates($db, $model, $models, array_keys($entities), $excluded);
    $riskLinks  = digiboard_risklibrary_fetch_links($db);
    $proposals  = 0;

    print '<form method="POST" action="' . $pageUrl . '" class="digiboard-risklibrary-assign" id="digiboard-elementlibrary-assign">';
    print '<input type="hidden" name="token" value="' . newToken() . '">';
    print '<input type="hidden" name="action" value="saveApplication">';
    print '<input type="hidden" name="modelid" value="' . $modelId . '">';
    print $filterInputs;

    print '<div class="digiboard-risklibrary-assign-head">';
    print '<div class="digiboard-risklibrary-form-title">' . $typeIcon($model->element_type) . ' ' . dol_escape_htmltag($langs->transnoentities('ElementLibraryApplyTitle', $model->ref . ' - ' . $model->label)) . '</div>';
    print '<input type="search" class="digiboard-risklibrary-assign-filter" placeholder="' . dol_escape_htmltag($langs->transnoentities('RiskLibrarySharedFilterElements')) . '">';
    print '</div>';
    print '<div class="digiboard-risklibrary-hint">' . $langs->trans('ElementLibraryApplyHelp') . '</div>';

    print '<div class="notion-table-card">';
    print '<table class="notion-table digiboard-elementlibrary-entities">';
    print '<thead><tr>';
    print '<th>' . $langs->trans('ElementLibraryEntity') . '</th>';
    print '<th>' . $langs->trans('ElementLibraryCurrent') . '</th>';
    print '<th>' . $langs->trans('ElementLibraryChoice') . '</th>';
    print '</tr></thead><tbody>';

    foreach ($entities as $entity => $entityName) {
        $entityElements   = $elements[$entity] ?? [];
        $link             = $modelLinks[$entity] ?? null;
        $isLinked         = $link && $link->applied && $link->ref !== '' && $link->status === DigiriskElement::STATUS_VALIDATED;
        $entityCandidates = $candidates[$entity] ?? [];
        $best             = array_key_first($entityCandidates);
        $proposal         = !$isLinked && $best !== null && $entityCandidates[$best]['sure'] ? 'bind:' . $best : '';
        $proposals       += $proposal !== '' ? 1 : 0;
        $search           = dol_strtolower((string) $entityName . ' ' . ($link->ref ?? '') . ' ' . ($link->label ?? ''));

        print '<tr data-search="' . dol_escape_htmltag($search) . '">';
        print '<td class="nowraponall"><i class="fas fa-building opacitymedium pictofixedwidth"></i>' . dol_escape_htmltag((string) $entityName) . '</td>';

        // What the entity has now
        print '<td>';
        if ($isLinked) {
            $libraryRisks = 0;
            foreach (array_keys($model->risks) as $riskModelId) {
                $libraryRisks += !empty($riskLinks[$riskModelId][$link->fk_element]->applied) ? 1 : 0;
            }
            print '<span class="notion-badge-ref">' . dol_escape_htmltag($link->ref) . '</span> ' . dol_escape_htmltag($link->label);
            print ' <span class="notion-tag ' . ($link->origin === 'bound' ? 'notion-tag-workunit' : 'notion-tag-establishment') . '">' . $langs->trans($link->origin === 'bound' ? 'ElementLibraryOriginBound' : 'ElementLibraryOriginCreated') . '</span>';
            print ' <span class="notion-empty-text">' . $langs->trans('ElementLibraryLinkedRisks', $libraryRisks, count($model->risks)) . '</span>';
        } elseif ($link && $link->ref !== '') {
            print '<span class="notion-empty-text">' . $langs->trans('ElementLibraryWithdrawnCurrent', dol_escape_htmltag($link->ref)) . '</span>';
        } elseif ($proposal !== '') {
            print '<span class="notion-empty-text"><i class="fas fa-lightbulb pictofixedwidth"></i>' . $langs->trans('ElementLibraryProposed', dol_escape_htmltag($entityElements[$best]->ref ?? '')) . '</span>';
        } elseif (!empty($entityCandidates)) {
            print '<span class="notion-empty-text"><i class="fas fa-question-circle pictofixedwidth"></i>' . $langs->trans('ElementLibraryToChoose', count($entityCandidates)) . '</span>';
        } else {
            print '<span class="notion-empty-text">-</span>';
        }
        print '</td>';

        // What to do: keep, withdraw, bind a GP/UT of the entity (proposed ones first) or create one
        print '<td>';
        print '<select name="target[' . (int) $entity . ']" class="minwidth400 maxwidth400 digiboard-elementlibrary-choice"' . ($proposal !== '' ? ' data-proposal="' . $proposal . '"' : '') . ($permissiontoadd ? '' : ' disabled') . '>';
        if ($isLinked) {
            print '<option value="keep" selected>' . dol_escape_htmltag($langs->transnoentities('ElementLibraryKeep', $link->ref . ' - ' . $link->label)) . '</option>';
            print '<option value="">' . dol_escape_htmltag($langs->transnoentities('ElementLibraryWithdrawChoice')) . '</option>';
        } else {
            print '<option value="" selected>' . dol_escape_htmltag($langs->transnoentities('ElementLibraryNotApplied')) . '</option>';
        }
        if (!empty($entityCandidates)) {
            print '<optgroup label="' . dol_escape_htmltag($langs->transnoentities('ElementLibraryBindProposed')) . '">';
            foreach ($entityCandidates as $elementId => $candidate) {
                if (!isset($entityElements[$elementId]) || ($isLinked && $link->fk_element === $elementId)) {
                    continue;
                }
                $reason = $candidate['reason'] === 'shared' ? $langs->transnoentities('ElementLibraryProposedShared', $candidate['count']) : $langs->transnoentities('ElementLibraryProposedLabel');
                print '<option value="bind:' . (int) $elementId . '">' . dol_escape_htmltag($entityElements[$elementId]->ref . ' - ' . $entityElements[$elementId]->label . ' (' . $reason . ')') . '</option>';
            }
            print '</optgroup>';
        }
        print '<optgroup label="' . dol_escape_htmltag($langs->transnoentities('ElementLibraryCreate')) . '">';
        print '<option value="create:0">' . dol_escape_htmltag($langs->transnoentities('ElementLibraryCreateRoot')) . '</option>';
        foreach ($entityElements as $elementId => $element) {
            if ($element->element_type === 'groupment' && !isset($sourceParents[$elementId])) {
                print '<option value="create:' . (int) $elementId . '">' . str_repeat('&nbsp;&nbsp;', (int) $element->depth) . dol_escape_htmltag($langs->transnoentities('ElementLibraryCreateUnder', $element->ref . ' - ' . $element->label)) . '</option>';
            }
        }
        print '</optgroup>';
        $others = array_filter($entityElements, static fn ($element, $elementId) => $element->element_type === $model->element_type && !isset($entityCandidates[$elementId]) && !isset($linkedElements[$elementId]) && !isset($sourceElements[$elementId]), ARRAY_FILTER_USE_BOTH);
        if (!empty($others)) {
            print '<optgroup label="' . dol_escape_htmltag($langs->transnoentities('ElementLibraryBindOther')) . '">';
            foreach ($others as $elementId => $element) {
                print '<option value="bind:' . (int) $elementId . '">' . str_repeat('&nbsp;&nbsp;', (int) $element->depth) . dol_escape_htmltag($element->ref . ' - ' . $element->label) . '</option>';
            }
            print '</optgroup>';
        }
        print '</select>';
        print '</td>';
        print '</tr>';
    }
    print '</tbody></table>';
    print '</div>';

    print '<div class="digiboard-risklibrary-assign-footer">';
    if ($permissiontoadd && $proposals > 0) {
        print '<button type="button" class="notion-action-btn digiboard-elementlibrary-proposals"><i class="fas fa-lightbulb"></i> ' . $langs->trans('ElementLibraryUseProposals', $proposals) . '</button>';
    }
    print '<span class="digiboard-risklibrary-checked-count" data-label="' . dol_escape_htmltag($langs->transnoentities('ElementLibraryChangedCount', '%s')) . '"></span>';
    print '<a class="button button-cancel" href="' . $listUrl . '">' . $langs->trans('ElementLibraryClose') . '</a>';
    if ($permissiontoadd) {
        print '<input type="submit" class="button button-save" value="' . dol_escape_htmltag($langs->transnoentities('RiskLibrarySharedSaveApplication')) . '">';
    }
    print '</div>';
    print '</form>';
}

print '</div>'; // end notion-wrapper

// Risk models filtered in the form; entities filtered, proposals taken and changes counted in the application
print '<script>
(function () {
    var riskFilter = document.querySelector(".digiboard-elementlibrary-risk-filter");
    if (riskFilter) {
        riskFilter.addEventListener("input", function () {
            var term = this.value.trim().toLowerCase();
            document.querySelectorAll(".digiboard-elementlibrary-risks .digiboard-risklibrary-element").forEach(function (row) {
                row.style.display = term === "" || row.dataset.search.indexOf(term) !== -1 ? "" : "none";
            });
        });
        document.querySelector(".digiboard-elementlibrary-risks").addEventListener("change", function (event) {
            event.target.closest(".digiboard-risklibrary-element").classList.toggle("is-applied", event.target.checked);
        });
    }

    var assign = document.getElementById("digiboard-elementlibrary-assign");
    if (!assign) {
        return;
    }
    var selects = assign.querySelectorAll("select.digiboard-elementlibrary-choice"), counter = assign.querySelector(".digiboard-risklibrary-checked-count");
    var count = function () {
        var changed = Array.prototype.filter.call(selects, function (select) {
            return !select.options[select.selectedIndex].defaultSelected;
        }).length;
        counter.textContent = changed > 0 ? counter.dataset.label.replace("%s", changed) : "";
    };
    assign.addEventListener("change", count);
    var proposals = assign.querySelector(".digiboard-elementlibrary-proposals");
    if (proposals) {
        proposals.addEventListener("click", function () {
            selects.forEach(function (select) {
                if (select.dataset.proposal && select.value === "" && select.closest("tr").style.display !== "none") {
                    select.value = select.dataset.proposal;
                }
            });
            count();
        });
    }
    assign.querySelector(".digiboard-risklibrary-assign-filter").addEventListener("input", function () {
        var term = this.value.trim().toLowerCase();
        assign.querySelectorAll("tbody tr[data-search]").forEach(function (row) {
            row.style.display = term === "" || row.dataset.search.indexOf(term) !== -1 ? "" : "none";
        });
    });
    count();
})();
</script>';

// End of page
llxFooter();
$db->close();
