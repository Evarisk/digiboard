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
 * \brief   Shared risk library (#149): the models of generic risks with their action plan, the import and the export
 *          of a library. Laid out as the simplified risk list; each model opens on its card (risklibrary_card.php).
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
$cardUrl        = dol_buildpath('/digiboard/view/risklibrary_card.php', 1);

$form        = new Form($db);
$categories  = digiboard_risklibrary_categories();
$models      = digiboard_risklibrary_fetch_all($db);
$levelLabels = digiboard_risklibrary_level_labels();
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

// Import of a library: a CSV file of the user, or the library Evarisk publishes on GitHub
if (in_array($action, ['importLibrary', 'importGithub'], true) && $permissiontoadd) {
    $content = '';
    if ($action === 'importGithub') {
        $remote = digiboard_risklibrary_fetch_remote(digiboard_risklibrary_github_url());
        if ($remote['error'] !== '') {
            setEventMessages($langs->trans('RiskLibrarySharedImportGithubError', $remote['error']), null, 'errors');
        }
        $content = $remote['content'];
    } else {
        $tmpFile = $_FILES['libraryfile']['tmp_name'] ?? '';
        if (empty($tmpFile) || !is_uploaded_file($tmpFile)) {
            setEventMessages($langs->trans('RiskLibrarySharedImportNoFile'), null, 'errors');
        } else {
            $content = (string) file_get_contents($tmpFile);
        }
    }
    if ($content !== '') {
        $report = digiboard_risklibrary_import_csv($db, $user, $content, $categories);
        setEventMessages($langs->trans('RiskLibrarySharedImportDone', $report['created'], $report['updated'], $report['risks']), null, empty($report['errors']) ? 'mesgs' : 'warnings');
        if (!empty($report['errors'])) {
            setEventMessages('', $report['errors'], 'errors');
        }
    }
    header('Location: ' . $listUrl);
    exit;
}

/*
 * View
 */

saturne_header(0, '', $title, $helpUrl);

if ($action === 'deleteModel' && isset($models[$modelId])) {
    print $form->formconfirm($linkUrl(['modelid' => $modelId]), $langs->trans('RiskLibrarySharedDeleteModel'), $langs->trans('RiskLibrarySharedConfirmDelete', $models[$modelId]->ref . ' - ' . $models[$modelId]->label), 'confirm_deleteModel', '', 'yes', 1);
}

print '<div class="notion-wrapper digiboard-risklibrary">';

$buttons  = dolGetButtonTitle($langs->trans('RiskLibrarySharedExport'), '', 'fa fa-file-csv', $pageUrl . '?action=export&token=' . newToken(), '', !empty($models) ? 1 : 0);
$buttons .= dolGetButtonTitle($langs->trans('RiskLibrarySharedNewModel'), '', 'fa fa-plus-circle', $cardUrl . '?action=create', '', $permissiontoadd ? 1 : 0);
print load_fiche_titre($title, $buttons, 'fontawesome_fa-book_fas');
print '<div class="digiboard-risklibrary-intro">' . $langs->trans('SharedRiskLibraryIntro') . '</div>';

// Counters of the models by level, which filter the list as those of the simplified risk list
$levelCounts = array_fill_keys(array_keys($levelLabels), 0);
foreach ($models as $model) {
    $levelCounts[digiboard_risklibrary_level_key($model->cotation)]++;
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

// Search on the left, import of a library on the right: a file of the user, or the library of Evarisk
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
    print '<div class="digiboard-risklibrary-imports">';
    print '<form method="POST" action="' . $pageUrl . '" enctype="multipart/form-data" class="digiboard-risklibrary-import">';
    print '<input type="hidden" name="token" value="' . newToken() . '">';
    print '<input type="hidden" name="action" value="importLibrary">';
    print $filterInputs;
    print $form->textwithpicto($langs->trans('RiskLibrarySharedImport'), $langs->trans('RiskLibrarySharedImportHelp'));
    print '<input type="file" name="libraryfile" accept=".csv,text/csv" required>';
    print '<input type="submit" class="button" value="' . dol_escape_htmltag($langs->transnoentities('Import')) . '">';
    print '</form>';
    print '<form method="POST" action="' . $pageUrl . '" class="digiboard-risklibrary-import" onsubmit="return confirm(this.dataset.confirm);" data-confirm="' . dol_escape_htmltag($langs->transnoentities('RiskLibrarySharedImportGithubConfirm')) . '">';
    print '<input type="hidden" name="token" value="' . newToken() . '">';
    print '<input type="hidden" name="action" value="importGithub">';
    print $filterInputs;
    print '<button type="submit" class="notion-action-btn is-primary" title="' . dol_escape_htmltag($langs->transnoentities('RiskLibrarySharedImportGithubHelp', digiboard_risklibrary_github_url())) . '"><i class="fab fa-github"></i> ' . $langs->trans('RiskLibrarySharedImportGithub') . '</button>';
    print '</form>';
    print '</div>';
}
print '</div>';

/*
 * List of the models
 */

$links = digiboard_risklibrary_fetch_links($db);

// Models the filters keep: their level, and the search in their code, label, description, category and actions
$visibleModels = array_filter($models, static function (stdClass $model) use ($cotationFilter, $searchModel, $categories): bool {
    if ($cotationFilter !== 'all' && digiboard_risklibrary_level_key($model->cotation) !== $cotationFilter) {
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
    $modelUrl = $cardUrl . '?id=' . $model->rowid;

    print '<tr>';
    print '<td class="nowraponall notion-col-ref"><a href="' . $modelUrl . '" class="notion-badge-ref">' . dol_escape_htmltag($model->ref) . '</a></td>';
    print '<td class="center notion-col-category">' . digiboard_risklibrary_category_picto($categories, $model->category) . '</td>';

    print '<td class="notion-col-description">';
    print '<a href="' . $modelUrl . '" class="notion-description digiboard-risklibrary-model-link">' . dol_escape_htmltag($model->label) . '</a>';
    if ($model->description !== '') {
        print '<div class="digiboard-risklibrary-description">' . dol_nl2br(dol_escape_htmltag($model->description, 0, 1)) . '</div>';
    }
    print '<div class="notion-description-category">' . dol_escape_htmltag((string) ($categories[$model->category]['name'] ?? '')) . '</div>';
    print '</td>';

    print '<td class="digiboard-risklibrary-col-cotation">' . digiboard_risklibrary_cotation_pill($model->cotation) . '</td>';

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
    print '<a class="notion-action-btn is-primary" href="' . $modelUrl . '"><i class="fas fa-sitemap"></i> ' . $langs->trans('RiskLibrarySharedApply') . '</a>';
    if ($permissiontoadd) {
        print '<a class="notion-action-btn is-icon" href="' . $modelUrl . '&action=edit" title="' . dol_escape_htmltag($langs->transnoentities('Modify')) . '"><i class="fas fa-pen"></i></a>';
        print '<a class="notion-action-btn is-icon is-danger" href="' . $linkUrl(['action' => 'deleteModel', 'modelid' => $model->rowid]) . '" title="' . dol_escape_htmltag($langs->transnoentities('Delete')) . '"><i class="fas fa-trash-alt"></i></a>';
    }
    print '</div></td>';
    print '</tr>';
}

print '</tbody>';
print '</table>';
print '</div>';

print '</div>'; // end notion-wrapper

// End of page
llxFooter();
$db->close();
