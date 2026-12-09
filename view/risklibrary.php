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
 * \file    view/risklibrary.php
 * \ingroup digiboard
 * \brief   Shared risk library (#149): the models of generic risks with their action plan, their application to the
 *          GP/UT of every entity, the import and the export of a library. Laid out as the simplified risk list.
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

$title   = $langs->transnoentities('SharedRiskLibrary');
$helpUrl = 'FR:Module_' . $moduleName;

if (!isModEnabled('digiriskdolibarr')) {
    saturne_header(0, '', $title, $helpUrl);
    print load_fiche_titre($title, '', 'fa-book');
    print '<div class="warning paddingtopbottom">' . $langs->trans('ModuleDigiriskDolibarrRequired') . '</div>';
    llxFooter();
    $db->close();
    exit;
}

// Get parameters
$action         = GETPOST('action', 'aZ09');
$confirm        = GETPOST('confirm', 'alpha');
$modelId        = GETPOSTINT('modelid');
$searchModel    = trim(GETPOST('search_model', 'alphanohtml'));
$cotationFilter = GETPOST('cotation_filter', 'aZ09') ?: 'all';
$pageUrl        = $_SERVER['PHP_SELF'];

$form       = new Form($db);
$categories = digiboard_risklibrary_categories();
$cotations  = digiboard_risklibrary_cotations();
$models     = digiboard_risklibrary_fetch_all($db);

// Levels of the cotation scale, in the words and the colours of the simplified risk list
$levelKeys   = [0 => 'low', 48 => 'plan', 51 => 'treat', 100 => 'unacceptable'];
$levelLabels = ['low' => 'RiskLow', 'plan' => 'RiskToPlan', 'treat' => 'RiskToTreat', 'unacceptable' => 'RiskUnacceptable'];
if ($cotationFilter !== 'all' && !isset($levelLabels[$cotationFilter])) {
    $cotationFilter = 'all';
}

// The filters follow the links and the forms of the page, the list comes back as it was left
$filterParams = array_filter(['search_model' => $searchModel, 'cotation_filter' => $cotationFilter !== 'all' ? $cotationFilter : '']);
$listUrl      = $pageUrl . (!empty($filterParams) ? '?' . http_build_query($filterParams) : '');
$linkUrl      = static fn (array $params): string => $pageUrl . '?' . http_build_query($params + $filterParams + ['token' => newToken()]);
$filterInputs = '';
foreach ($filterParams as $name => $value) {
    $filterInputs .= '<input type="hidden" name="' . $name . '" value="' . dol_escape_htmltag($value) . '">';
}

// The entities the user reaches, those of the entity selector of Multicompany
$entities = digiboard_risklibrary_entities($db);

/*
 * Actions
 */

// Export of the library, in the format the import reads
if ($action === 'export') {
    $fileName = dol_sanitizeFileName($langs->transnoentities('SharedRiskLibrary') . '_' . dol_print_date(dol_now(), 'dayhourlog')) . '.csv';
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $fileName . '"');
    print digiboard_risklibrary_export_csv($models, $categories);
    exit;
}

// Create or update a model with its action plan: its change goes to every risk created from it
if (in_array($action, ['addModel', 'updateModel'], true) && $permissiontoadd && !GETPOST('cancel', 'alpha')) {
    $previous = $action === 'updateModel' ? ($models[$modelId] ?? null) : null;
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
    if ($action === 'updateModel' && !$previous) {
        $errors[] = $langs->trans('ErrorRecordNotFound');
    }
    if (!empty($errors)) {
        setEventMessages('', $errors, 'errors');
        $action = $previous ? 'edit' : 'create';
    } else {
        $result = digiboard_risklibrary_save_and_propagate($db, $user, $previous, $values, $actionLabels, $newActions);
        if ($result['id'] > 0) {
            setEventMessages($langs->trans('RiskLibrarySharedSaved'), null);
            if ($result['updated'] > 0) {
                setEventMessages($langs->trans('RiskLibrarySharedPropagated', $result['updated']), null);
            }
            if ($result['errors'] > 0) {
                setEventMessages($langs->trans('RiskLibrarySharedPropagateErrors', $result['errors']), null, 'warnings');
            }
            header('Location: ' . $listUrl);
            exit;
        }
        setEventMessages($db->lasterror(), null, 'errors');
        $action = $previous ? 'edit' : 'create';
    }
}

// Delete a model: the risks and the tasks already created stay, the library no longer updates them
if ($action === 'confirm_deleteModel' && $confirm === 'yes' && $permissiontoadd && isset($models[$modelId])) {
    if (digiboard_risklibrary_delete($db, $modelId) > 0) {
        setEventMessages($langs->trans('RiskLibrarySharedDeleted'), null);
    } else {
        setEventMessages($db->lasterror(), null, 'errors');
    }
    header('Location: ' . $listUrl);
    exit;
}

// Import of a library from a CSV file
if ($action === 'importLibrary' && $permissiontoadd) {
    $tmpFile = $_FILES['libraryfile']['tmp_name'] ?? '';
    if (empty($tmpFile) || !is_uploaded_file($tmpFile)) {
        setEventMessages($langs->trans('RiskLibrarySharedImportNoFile'), null, 'errors');
    } else {
        $report = digiboard_risklibrary_import_csv($db, $user, (string) file_get_contents($tmpFile), $categories);
        setEventMessages($langs->trans('RiskLibrarySharedImportDone', $report['created'], $report['updated'], $report['risks']), null, empty($report['errors']) ? 'mesgs' : 'warnings');
        if (!empty($report['errors'])) {
            setEventMessages('', $report['errors'], 'errors');
        }
    }
    header('Location: ' . $listUrl);
    exit;
}

// Application of a model: a GP/UT checked gets its risk and its tasks, a GP/UT unchecked has its risk archived
$elements = digiboard_risklibrary_fetch_elements($db, array_keys($entities));
if ($action === 'saveApplication' && $permissiontoadd && isset($models[$modelId])) {
    $checked = array_flip(array_map('intval', GETPOST('elements', 'array:int')));
    $links   = digiboard_risklibrary_fetch_links($db)[$modelId] ?? [];
    $counts  = ['applied' => 0, 'withdrawn' => 0, 'errors' => 0];

    foreach ($elements as $entity => $entityElements) {
        foreach ($entityElements as $elementId => $element) {
            $link = $links[$elementId] ?? null;
            if (isset($checked[$elementId]) && (!$link || !$link->applied || $link->risk_ref === '')) {
                $result = digiboard_risklibrary_apply($db, $user, $models[$modelId], (int) $entity, (int) $elementId, $link);
                $counts[$result > 0 ? 'applied' : 'errors']++;
            } elseif (!isset($checked[$elementId]) && $link && $link->applied) {
                $result = digiboard_risklibrary_withdraw($db, $user, $link);
                $counts[$result > 0 ? 'withdrawn' : 'errors']++;
            }
        }
    }

    setEventMessages($langs->trans('RiskLibrarySharedApplied', $counts['applied'], $counts['withdrawn']), null, $counts['errors'] > 0 ? 'warnings' : 'mesgs');
    header('Location: ' . $linkUrl(['action' => 'assign', 'modelid' => $modelId]) . '#digiboard-risklibrary-assign');
    exit;
}

/*
 * View
 */

saturne_header(0, '', $title, $helpUrl);

// Cotation as a chip of the colour of its level, the words of the level beside it unless small
$cotationPill = static function (int $cotation, bool $small = false) use ($langs, $levelKeys, $levelLabels): string {
    $level = $levelKeys[digiboard_risklibrary_cotation_level($cotation)];
    $text  = $langs->transnoentities($levelLabels[$level]);

    return '<span class="notion-status-pill status-' . $level . ($small ? ' is-small' : '') . '" title="' . dol_escape_htmltag($text . ' (' . $cotation . ')') . '">' . ($small ? $cotation : dol_escape_htmltag($text) . ' (' . $cotation . ')') . '</span>';
};

if ($action === 'deleteModel' && isset($models[$modelId])) {
    print $form->formconfirm($linkUrl(['modelid' => $modelId]), $langs->trans('RiskLibrarySharedDeleteModel'), $langs->trans('RiskLibrarySharedConfirmDelete', $models[$modelId]->ref . ' - ' . $models[$modelId]->label), 'confirm_deleteModel', '', 'yes', 1);
}

print '<div class="notion-wrapper digiboard-risklibrary">';

$buttons  = dolGetButtonTitle($langs->trans('RiskLibrarySharedExport'), '', 'fa fa-file-csv', $pageUrl . '?action=export&token=' . newToken(), '', !empty($models) ? 1 : 0);
$buttons .= dolGetButtonTitle($langs->trans('RiskLibrarySharedNewModel'), '', 'fa fa-plus-circle', $linkUrl(['action' => 'create']) . '#digiboard-risklibrary-form', '', $permissiontoadd ? 1 : 0);
print load_fiche_titre($title, $buttons, 'fontawesome_fa-book_fas');
print '<div class="digiboard-risklibrary-intro">' . $langs->trans('SharedRiskLibraryIntro') . '</div>';

// Counters of the models by level, which filter the list as those of the simplified risk list
$levelCounts = array_fill_keys(array_keys($levelLabels), 0);
foreach ($models as $model) {
    $levelCounts[$levelKeys[digiboard_risklibrary_cotation_level($model->cotation)]]++;
}
$metricUrl = static fn (string $level): string => $pageUrl . '?' . http_build_query(array_filter(['search_model' => $searchModel, 'cotation_filter' => $level !== 'all' ? $level : '']));
print '<div class="notion-metrics-bar">';
print '<a href="' . $metricUrl('all') . '" class="notion-metric-pill metric-all' . ($cotationFilter === 'all' ? ' active' : '') . '">';
print '<span class="notion-metric-count">' . count($models) . '</span> ' . $langs->trans('RiskLibrarySharedAllModels') . '</a>';
foreach ($levelLabels as $level => $labelKey) {
    print '<a href="' . $metricUrl($level) . '" class="notion-metric-pill metric-' . $level . ($cotationFilter === $level ? ' active' : '') . '">';
    print '<span class="notion-metric-count">' . $levelCounts[$level] . '</span> ' . $langs->trans($labelKey) . '</a>';
}
print '</div>';

// Search on the left, import of a library on the right
print '<div class="notion-filter-card digiboard-risklibrary-toolbar">';
print '<form method="GET" action="' . $pageUrl . '" class="notion-search-group">';
if ($cotationFilter !== 'all') {
    print '<input type="hidden" name="cotation_filter" value="' . $cotationFilter . '">';
}
print '<input type="text" name="search_model" value="' . dol_escape_htmltag($searchModel) . '" placeholder="' . dol_escape_htmltag($langs->transnoentities('RiskLibrarySharedSearch')) . '">';
print '<input type="submit" class="button" value="' . dol_escape_htmltag($langs->transnoentities('Search')) . '">';
if (!empty($filterParams)) {
    print '<a href="' . $pageUrl . '" class="notion-btn-reset" title="' . dol_escape_htmltag($langs->transnoentities('Reset')) . '"><i class="fas fa-times"></i></a>';
}
print '</form>';
if ($permissiontoadd) {
    print '<form method="POST" action="' . $pageUrl . '" enctype="multipart/form-data" class="digiboard-risklibrary-import">';
    print '<input type="hidden" name="token" value="' . newToken() . '">';
    print '<input type="hidden" name="action" value="importLibrary">';
    print $filterInputs;
    print $form->textwithpicto($langs->trans('RiskLibrarySharedImport'), $langs->trans('RiskLibrarySharedImportHelp'));
    print '<input type="file" name="libraryfile" accept=".csv,text/csv" required>';
    print '<input type="submit" class="button" value="' . dol_escape_htmltag($langs->transnoentities('Import')) . '">';
    print '</form>';
}
print '</div>';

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

if ((($action === 'create') || ($action === 'edit' && isset($models[$modelId]))) && $permissiontoadd) {
    $model = $action === 'edit' ? $models[$modelId] : null;

    $categoryOptions = [];
    foreach ($categories as $position => $category) {
        $categoryOptions[$position] = $category['name'];
    }
    $cotationOptions = [];
    foreach ($cotations as $cotation => $levelKey) {
        $cotationOptions[$cotation] = $langs->transnoentities($levelLabels[$levelKeys[$cotation]]) . ' (' . $cotation . ')';
    }

    print '<form method="POST" action="' . $pageUrl . '" class="digiboard-risklibrary-form" id="digiboard-risklibrary-form">';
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
    print '<div class="digiboard-risklibrary-field"><label for="label">' . $langs->trans('Label') . '</label>';
    print '<input type="text" id="label" name="label" maxlength="255" required value="' . dol_escape_htmltag(GETPOSTISSET('label') ? GETPOST('label', 'alphanohtml') : ($model->label ?? '')) . '"></div>';
    print '<div class="digiboard-risklibrary-field"><label for="category">' . $langs->trans('RiskLibrarySharedCategory') . '</label>';
    print $form->selectarray('category', $categoryOptions, GETPOSTISSET('category') ? GETPOST('category', 'alpha') : ($model->category ?? ''), 1, 0, 0, '', 0, 0, 0, '', '', 1) . '</div>';
    print '<div class="digiboard-risklibrary-field"><label for="cotation">' . $langs->trans('RiskLibrarySharedCotation') . '</label>';
    print $form->selectarray('cotation', $cotationOptions, GETPOSTISSET('cotation') ? GETPOSTINT('cotation') : ($model->cotation ?? 0), 0, 0, 0, '', 0, 0, 0, '', '', 1) . '</div>';
    print '<div class="digiboard-risklibrary-field is-wide"><label for="description">' . $langs->trans('Description') . '</label>';
    print '<textarea id="description" name="description" rows="3">' . dol_escape_htmltag(GETPOSTISSET('description') ? GETPOST('description', 'alphanohtml') : ($model->description ?? ''), 0, 1) . '</textarea></div>';

    // Action plan: the actions of the model, then the lines added and not saved yet (form sent back on an error)
    $postedLabels = GETPOST('action_label', 'array:alphanohtml');
    print '<div class="digiboard-risklibrary-field is-wide"><label>' . $langs->trans('RiskLibrarySharedActionPlan') . '</label>';
    print '<div class="digiboard-risklibrary-hint">' . $langs->trans('RiskLibrarySharedActionPlanHelp') . '</div>';
    print '<div class="digiboard-risklibrary-actions">';
    foreach ($model ? $model->actions : [] as $actionId => $modelAction) {
        print $actionRow('action_label[' . (int) $actionId . ']', (string) ($postedLabels[$actionId] ?? $modelAction->label));
    }
    foreach (GETPOST('action_new', 'array:alphanohtml') as $newLabel) {
        if (trim((string) $newLabel) !== '') {
            print $actionRow('action_new[]', (string) $newLabel);
        }
    }
    print '<button type="button" class="notion-action-btn digiboard-risklibrary-action-add"><i class="fas fa-plus"></i> ' . $langs->trans('RiskLibrarySharedAddAction') . '</button>';
    print '</div>';
    print '<template id="digiboard-risklibrary-action-template">' . $actionRow('action_new[]', '') . '</template>';
    print '</div>';
    print '</div>';

    if ($model) {
        print '<div class="digiboard-risklibrary-form-help"><i class="fas fa-sync-alt"></i>' . $langs->trans('RiskLibrarySharedEditHelp') . '</div>';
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

$links = digiboard_risklibrary_fetch_links($db);

// Models the filters keep: their level, and the search in their code, label, description, category and actions
$visibleModels = array_filter($models, static function (stdClass $model) use ($cotationFilter, $searchModel, $levelKeys, $categories): bool {
    if ($cotationFilter !== 'all' && $levelKeys[digiboard_risklibrary_cotation_level($model->cotation)] !== $cotationFilter) {
        return false;
    }
    if ($searchModel === '') {
        return true;
    }
    $haystack = implode(' ', array_merge([$model->ref, $model->label, $model->description, $categories[$model->category]['name'] ?? ''], array_map(fn ($action) => $action->label, $model->actions)));

    return mb_stripos($haystack, $searchModel) !== false;
});

print '<div class="notion-table-card">';
print '<table class="notion-table">';
print '<thead><tr>';
print '<th class="notion-col-ref">' . $langs->trans('RiskLibrarySharedCode') . '</th>';
print '<th class="center notion-col-category">' . $langs->trans('RiskLibrarySharedCategoryShort') . '</th>';
print '<th class="notion-col-description">' . $langs->trans('RiskLibrarySharedModel') . '</th>';
print '<th class="digiboard-risklibrary-col-cotation">' . $langs->trans('RiskLibrarySharedCotation') . '</th>';
print '<th class="digiboard-risklibrary-col-plan"><i class="fas fa-tasks"></i> ' . $langs->trans('RiskLibrarySharedActionPlan') . '</th>';
print '<th class="digiboard-risklibrary-col-application">' . $langs->trans('RiskLibrarySharedApplication') . '</th>';
print '<th class="digiboard-risklibrary-col-buttons"></th>';
print '</tr></thead>';
print '<tbody>';

if (empty($visibleModels)) {
    print '<tr><td colspan="7"><span class="notion-empty-text">' . $langs->trans(empty($models) ? 'RiskLibrarySharedNoModel' : 'RiskLibrarySharedNoMatch') . '</span></td></tr>';
}

foreach ($visibleModels as $model) {
    // Where the model is applied: its GP/UT and their entities
    $appliedElements = 0;
    $appliedEntities = [];
    foreach ($links[$model->rowid] ?? [] as $link) {
        if ($link->applied) {
            $appliedElements++;
            $appliedEntities[$link->element_entity] = true;
        }
    }
    $isSelected = in_array($action, ['assign', 'edit'], true) && $modelId === $model->rowid;

    print '<tr' . ($isSelected ? ' class="is-selected"' : '') . '>';
    print '<td class="nowraponall notion-col-ref"><span class="notion-badge-ref">' . dol_escape_htmltag($model->ref) . '</span></td>';
    print '<td class="center notion-col-category">' . digiboard_risklibrary_category_picto($categories, $model->category) . '</td>';

    print '<td class="notion-col-description">';
    print '<div class="notion-description">' . dol_escape_htmltag($model->label) . '</div>';
    if ($model->description !== '') {
        print '<div class="digiboard-risklibrary-description">' . dol_nl2br(dol_escape_htmltag($model->description, 0, 1)) . '</div>';
    }
    print '<div class="notion-description-category">' . dol_escape_htmltag((string) ($categories[$model->category]['name'] ?? '')) . '</div>';
    print '</td>';

    print '<td class="digiboard-risklibrary-col-cotation">' . $cotationPill($model->cotation) . '</td>';

    print '<td class="digiboard-risklibrary-col-plan">';
    if (empty($model->actions)) {
        print '<span class="notion-empty-text">' . $langs->trans('RiskLibrarySharedNoAction') . '</span>';
    } else {
        print '<div class="notion-task-summary"><span class="notion-task-summary-label">' . $langs->trans('RiskLibrarySharedActionCount', count($model->actions)) . '</span></div>';
        print '<div class="notion-task-list">';
        foreach ($model->actions as $modelAction) {
            print '<div class="notion-task-item digiboard-risklibrary-plan-item">';
            print '<div class="notion-task-check pending"><i class="far fa-circle"></i></div>';
            print '<div class="notion-task-content"><span class="notion-task-title">' . dol_escape_htmltag($modelAction->label) . '</span></div>';
            print '</div>';
        }
        print '</div>';
    }
    print '</td>';

    print '<td class="digiboard-risklibrary-col-application"><div class="digiboard-risklibrary-application">';
    if ($appliedElements === 0) {
        print '<span class="notion-empty-text">' . $langs->trans('RiskLibrarySharedNotApplied') . '</span>';
    } else {
        print '<span class="notion-tag notion-tag-workunit"><i class="fas fa-sitemap pictofixedwidth"></i> ' . $langs->trans('RiskLibrarySharedElementCount', $appliedElements) . '</span>';
        print '<span class="notion-tag notion-tag-establishment"><i class="fas fa-building pictofixedwidth"></i> ' . $langs->trans('RiskLibrarySharedEntityCountShort', count($appliedEntities)) . '</span>';
    }
    print '</div></td>';

    print '<td class="digiboard-risklibrary-col-buttons"><div class="digiboard-risklibrary-buttons">';
    print '<a class="notion-action-btn is-primary" href="' . $linkUrl(['action' => 'assign', 'modelid' => $model->rowid]) . '#digiboard-risklibrary-assign"><i class="fas fa-sitemap"></i> ' . $langs->trans('RiskLibrarySharedApply') . '</a>';
    if ($permissiontoadd) {
        print '<a class="notion-action-btn is-icon" href="' . $linkUrl(['action' => 'edit', 'modelid' => $model->rowid]) . '#digiboard-risklibrary-form" title="' . dol_escape_htmltag($langs->transnoentities('Modify')) . '"><i class="fas fa-pen"></i></a>';
        print '<a class="notion-action-btn is-icon is-danger" href="' . $linkUrl(['action' => 'deleteModel', 'modelid' => $model->rowid]) . '" title="' . dol_escape_htmltag($langs->transnoentities('Delete')) . '"><i class="fas fa-trash-alt"></i></a>';
    }
    print '</div></td>';
    print '</tr>';
}

print '</tbody>';
print '</table>';
print '</div>';

/*
 * Application of a model: the GP/UT of every entity, by entity, in the order of their tree
 */

if ($action === 'assign' && isset($models[$modelId])) {
    $model      = $models[$modelId];
    $modelLinks = $links[$modelId] ?? [];
    $riskList   = dol_buildpath('/digiboard/view/risk_list.php', 1);

    print '<form method="POST" action="' . $pageUrl . '" class="digiboard-risklibrary-assign" id="digiboard-risklibrary-assign">';
    print '<input type="hidden" name="token" value="' . newToken() . '">';
    print '<input type="hidden" name="action" value="saveApplication">';
    print '<input type="hidden" name="modelid" value="' . $modelId . '">';
    print $filterInputs;

    print '<div class="digiboard-risklibrary-assign-head">';
    print '<div class="digiboard-risklibrary-form-title"><i class="fas fa-sitemap"></i> ' . dol_escape_htmltag($langs->transnoentities('RiskLibrarySharedApplyTitle', $model->ref . ' - ' . $model->label)) . '</div>';
    print '<input type="search" class="digiboard-risklibrary-assign-filter" placeholder="' . dol_escape_htmltag($langs->transnoentities('RiskLibrarySharedFilterElements')) . '">';
    print '</div>';
    print '<div class="digiboard-risklibrary-hint">' . $langs->trans('RiskLibrarySharedApplyHelp') . '</div>';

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
            print '<label><input type="checkbox" name="elements[]" value="' . (int) $elementId . '"' . ($applied ? ' checked' : '') . ($permissiontoadd ? '' : ' disabled') . '>';
            print '<i class="fas ' . ($isGroupment ? 'fa-folder digiboard-risklibrary-icon-groupment' : 'fa-sitemap digiboard-risklibrary-icon-workunit') . '" title="' . dol_escape_htmltag($langs->transnoentities($isGroupment ? 'Groupment' : 'WorkUnit')) . '"></i>';
            print '<span class="digiboard-risklibrary-element-name">' . dol_escape_htmltag($name) . '</span></label>';
            if ($applied && $link->risk_ref !== '') {
                $openUrl = $riskList . '?action=openrisk&open_id=' . $link->fk_risk . '&open_entity=' . (int) $entity . '&token=' . newToken();
                print '<a href="' . $openUrl . '" class="notion-badge-ref">' . dol_escape_htmltag($link->risk_ref) . '</a>';
                if ($link->cotation !== null) {
                    print $cotationPill((int) $link->cotation, true);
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
    print '<span class="digiboard-risklibrary-checked-count" data-label="' . dol_escape_htmltag($langs->transnoentities('RiskLibrarySharedCheckedCount', '%s')) . '"></span>';
    print '<a class="button button-cancel" href="' . $listUrl . '">' . $langs->trans('RiskLibrarySharedClose') . '</a>';
    if ($permissiontoadd) {
        print '<input type="submit" class="button button-save" value="' . dol_escape_htmltag($langs->transnoentities('RiskLibrarySharedSaveApplication')) . '">';
    }
    print '</div>';
    print '</form>';
}

print '</div>'; // end notion-wrapper

// Action plan lines added and withdrawn, application tree checked by entity, filtered and counted
print '<script>
(function () {
    var actions = document.querySelector(".digiboard-risklibrary-actions");
    if (actions) {
        actions.querySelector(".digiboard-risklibrary-action-add").addEventListener("click", function () {
            var row = document.getElementById("digiboard-risklibrary-action-template").content.firstElementChild.cloneNode(true);
            actions.insertBefore(row, this);
            row.querySelector("input").focus();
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
    var count = function () {
        var checked = Array.prototype.filter.call(boxes, function (box) { return box.checked; }).length;
        counter.textContent = counter.dataset.label.replace("%s", checked);
    };
    assign.addEventListener("change", function (event) {
        if (event.target.classList.contains("digiboard-risklibrary-checkall-box")) {
            event.target.closest("details").querySelectorAll("input[name=\'elements[]\']").forEach(function (box) {
                if (box.closest(".digiboard-risklibrary-element").style.display !== "none") {
                    box.checked = event.target.checked;
                }
            });
        }
        count();
    });
    assign.querySelector(".digiboard-risklibrary-assign-filter").addEventListener("input", function () {
        var term = this.value.trim().toLowerCase();
        assign.querySelectorAll("details.digiboard-risklibrary-entity").forEach(function (entity) {
            var entityMatch = term === "" || entity.dataset.search.indexOf(term) !== -1, shown = 0;
            entity.querySelectorAll(".digiboard-risklibrary-element[data-search]").forEach(function (element) {
                var match = entityMatch || element.dataset.search.indexOf(term) !== -1;
                element.style.display = match ? "" : "none";
                shown += match ? 1 : 0;
            });
            entity.style.display = entityMatch || shown > 0 ? "" : "none";
            if (term !== "" && shown > 0) {
                entity.open = true;
            }
        });
    });
    count();
})();
</script>';

// End of page
llxFooter();
$db->close();
