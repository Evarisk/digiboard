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
$searchModel       = trim(GETPOST('search_model', 'alphanohtml'));
$cotationFilter    = GETPOST('cotation_filter', 'aZ09') ?: 'all';
$categoryFilter    = GETPOST('category_id', 'alpha') !== '' && GETPOSTINT('category_id') >= 0 ? GETPOSTINT('category_id') : -1;
$applicationFilter = GETPOST('application_filter', 'aZ09');
$filterEntity      = GETPOSTINT('filter_entity');
$sortfield         = GETPOST('sortfield', 'aZ09');
$sortorder         = strtoupper(GETPOST('sortorder', 'aZ09')) === 'DESC' ? 'DESC' : 'ASC';
$page              = max(0, GETPOSTISSET('pageplusone') ? GETPOSTINT('pageplusone') - 1 : GETPOSTINT('page'));
$limit             = GETPOSTINT('limit') > 0 ? GETPOSTINT('limit') : $conf->liste_limit;
$pageUrl           = $_SERVER['PHP_SELF'];
$cardUrl           = dol_buildpath('/digiboard/view/risklibrary_card.php', 1);

$form        = new Form($db);
$categories  = digiboard_risklibrary_categories();
$models      = digiboard_risklibrary_fetch_all($db);
$links       = digiboard_risklibrary_fetch_links($db);
$levelLabels = digiboard_risklibrary_level_labels();

// The entities where the user changes the risks, or sees them if it cannot change any, and the models it cannot change
// since they are applied out of them
$entitiesByRight = digiboard_risklibrary_entities_by_right($db, $user, $permissiontoadd ? 'write' : 'read');
$entities        = $entitiesByRight['granted'];
$locked          = array_map(static fn (array $modelLinks): int => count(digiboard_risklibrary_locking_entities($modelLinks, $entitiesByRight['denied'])), $links);
if ($cotationFilter !== 'all' && !isset($levelLabels[$cotationFilter])) {
    $cotationFilter = 'all';
}
if (!isset($categories[$categoryFilter])) {
    $categoryFilter = -1;
}
if (!in_array($applicationFilter, ['applied', 'notapplied'], true)) {
    $applicationFilter = '';
}
if (!isset($entities[$filterEntity])) {
    $filterEntity = 0;
}
if (!in_array($sortfield, ['ref', 'category', 'label', 'cotation', 'application'], true)) {
    $sortfield = 'ref';
}

// The filters, the sort and the page follow the links and the forms, the list comes back as it was left
$filterParams = array_filter([
    'search_model'       => $searchModel,
    'cotation_filter'    => $cotationFilter !== 'all' ? $cotationFilter : '',
    'category_id'        => $categoryFilter >= 0 ? (string) $categoryFilter : '',
    'application_filter' => $applicationFilter,
    'filter_entity'      => $filterEntity > 0 ? (string) $filterEntity : '',
    'limit'              => $limit != $conf->liste_limit ? (string) $limit : '',
], static fn (string $value): bool => $value !== '');
$listParams   = $filterParams + ['sortfield' => $sortfield, 'sortorder' => $sortorder] + ($page > 0 ? ['page' => $page] : []);
$listUrl      = $pageUrl . '?' . http_build_query($listParams);
$linkUrl      = static fn (array $params): string => $pageUrl . '?' . http_build_query($params + $listParams + ['token' => newToken()]);
$param        = !empty($filterParams) ? '&' . http_build_query($filterParams) : '';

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

// Bring the risks of the models what these became, in batches: those of the models the user can change
$syncModels = array_filter($models, static fn (stdClass $model): bool => empty($locked[$model->rowid]));
if ($action === 'syncRisks' && $permissiontoadd && GETPOSTINT('batch') > 0) {
    digiboard_risklibrary_answer_sync($db, $user, $syncModels, [], $listUrl);
}

// Delete a model: the risks and the tasks already created stay, the library no longer updates them
if ($action === 'confirm_deleteModel' && $confirm === 'yes' && $permissiontoadd && isset($models[$modelId])) {
    if (!empty($locked[$modelId])) {
        setEventMessages($langs->trans('RiskLibrarySharedLocked', $locked[$modelId]), null, 'errors');
    } elseif (digiboard_risklibrary_delete($db, $modelId) > 0) {
        setEventMessages($langs->trans('RiskLibrarySharedDeleted'), null);
    } else {
        setEventMessages($db->lasterror(), null, 'errors');
    }
    header('Location: ' . $listUrl);
    exit;
}

// Import of a library: a CSV file of the user, or the library Evarisk publishes on GitHub, once confirmed
if (($action === 'importLibrary' || ($action === 'confirm_importGithub' && $confirm === 'yes')) && $permissiontoadd) {
    $content = '';
    if ($action === 'confirm_importGithub') {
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
        setEventMessages($langs->trans('RiskLibrarySharedImportDone', $report['created'], $report['updated'], $report['pending']), null, empty($report['errors']) ? 'mesgs' : 'warnings');
        if ($report['kept'] > 0) {
            setEventMessages($langs->trans('RiskLibrarySharedKeptLocal', $report['kept']), null);
        }
        if (!empty($report['errors'])) {
            setEventMessages('', $report['errors'], 'errors');
        }
    }
    header('Location: ' . $listUrl . (!empty($report['pending']) ? '&sync=1' : ''));
    exit;
}

/*
 * View
 */

saturne_header(0, '', $title, $helpUrl);

if ($action === 'deleteModel' && isset($models[$modelId]) && empty($locked[$modelId])) {
    print $form->formconfirm($linkUrl(['modelid' => $modelId]), $langs->trans('RiskLibrarySharedDeleteModel'), $langs->trans('RiskLibrarySharedConfirmDelete', $models[$modelId]->ref . ' - ' . $models[$modelId]->label), 'confirm_deleteModel', '', 'yes', 1);
}
if ($action === 'importGithub' && $permissiontoadd) {
    print $form->formconfirm($linkUrl([]), $langs->trans('RiskLibrarySharedImportGithub'), $langs->trans('RiskLibrarySharedImportGithubConfirm') . '<br><span class="opacitymedium">' . dol_escape_htmltag(digiboard_risklibrary_github_url()) . '</span>', 'confirm_importGithub', '', 'yes', 1);
}

print '<div class="notion-wrapper digiboard-risklibrary">';

$buttons = dolGetButtonTitle($langs->trans('RiskLibrarySharedExport'), '', 'fa fa-file-csv', $pageUrl . '?action=export&token=' . newToken(), '', !empty($models) ? 1 : 0);
// Import of a CSV file: the button opens the choice of the file, the file chosen is sent at once
if ($permissiontoadd) {
    $buttons .= '<a role="button" tabindex="0" class="btnTitle classfortooltip digiboard-risklibrary-import-button" title="' . dol_escape_htmltag($langs->transnoentities('RiskLibrarySharedImport') . ' : ' . $langs->transnoentities('RiskLibrarySharedImportHelp')) . '" onclick="document.getElementById(\'digiboard-risklibrary-file\').click();">';
    $buttons .= '<span class="fa fa-file-import valignmiddle btnTitle-icon"></span></a>';
}
$buttons .= dolGetButtonTitle($langs->trans('RiskLibrarySharedImportGithub'), $langs->trans('RiskLibrarySharedImportGithubHelp', digiboard_risklibrary_github_url()), 'fab fa-github', $linkUrl(['action' => 'importGithub']), '', $permissiontoadd ? 1 : 0);
$buttons .= dolGetButtonTitle($langs->trans('RiskLibrarySharedNewModel'), '', 'fa fa-plus-circle', $cardUrl . '?action=create', '', $permissiontoadd ? 1 : 0);
// First of the title, as on the page of the GP/UT library: the way to the other library (#155)
$buttons = dolGetButtonTitle($langs->trans('ElementLibraryMenu'), '', 'fa fa-sitemap', dol_buildpath('/digiboard/view/elementlibrary.php', 1)) . $buttons;
print load_fiche_titre($title, $buttons, 'fontawesome_fa-book_fas');
print '<div class="digiboard-risklibrary-intro">' . $langs->trans('SharedRiskLibraryIntro') . '</div>';

// Risks waiting for a change of their model, after an import for instance
$syncLinks = array_merge([], ...array_values(array_map('array_values', array_intersect_key($links, $syncModels))));
print digiboard_risklibrary_sync_band(digiboard_risklibrary_pending($syncLinks), $pageUrl, [], $permissiontoadd);

// Counters of the models by level, which filter the list as those of the simplified risk list
$levelCounts = array_fill_keys(array_keys($levelLabels), 0);
foreach ($models as $model) {
    $levelCounts[digiboard_risklibrary_level_key($model->cotation)]++;
}
$metricUrl = static fn (string $level): string => $pageUrl . '?' . http_build_query(array_merge(array_diff_key($filterParams, ['cotation_filter' => 1]), $level !== 'all' ? ['cotation_filter' => $level] : [], ['sortfield' => $sortfield, 'sortorder' => $sortorder]));
print '<div class="notion-metrics-bar">';
print '<a href="' . $metricUrl('all') . '" class="notion-metric-pill metric-all' . ($cotationFilter === 'all' ? ' active' : '') . '">';
print '<span class="notion-metric-count">' . count($models) . '</span> ' . $langs->trans('RiskLibrarySharedAllModels') . '</a>';
foreach ($levelLabels as $level => $labelKey) {
    print '<a href="' . $metricUrl($level) . '" class="notion-metric-pill metric-' . $level . ($cotationFilter === $level ? ' active' : '') . '">';
    print '<span class="notion-metric-count">' . $levelCounts[$level] . '</span> ' . $langs->trans($labelKey) . '</a>';
}
print '</div>';

// Filters: where it is applied, its category, applied or not, and a search in its words
print '<form method="GET" action="' . $pageUrl . '" class="notion-filter-card digiboard-risklibrary-filters">';
if ($cotationFilter !== 'all') {
    print '<input type="hidden" name="cotation_filter" value="' . $cotationFilter . '">';
}
print '<input type="hidden" name="sortfield" value="' . $sortfield . '">';
print '<input type="hidden" name="sortorder" value="' . $sortorder . '">';
if ($limit != $conf->liste_limit) {
    print '<input type="hidden" name="limit" value="' . $limit . '">';
}
if (count($entities) > 1) {
    print '<div class="notion-filter-group">';
    print '<span class="opacitymedium" title="' . dol_escape_htmltag($langs->transnoentities('RiskLibrarySharedFilterEntity')) . '"><i class="fas fa-building pictofixedwidth"></i></span>';
    print $form->selectarray('filter_entity', [0 => '-- ' . $langs->transnoentities('AllEstablishments') . ' --'] + $entities, $filterEntity, 0, 0, 0, '', 0, 0, 0, '', 'minwidth200', 1);
    print '</div>';
}
print '<div class="notion-filter-group">';
print '<span class="opacitymedium" title="' . dol_escape_htmltag($langs->transnoentities('RiskLibrarySharedCategory')) . '"><i class="fas fa-exclamation-triangle pictofixedwidth"></i></span>';
$allCategories = '-- ' . $langs->transnoentities('AllCategories') . ' --';
print $form->selectarray('category_id', [-1 => ['label' => $allCategories, 'data-html' => dol_escape_htmltag($allCategories)]] + digiboard_risklibrary_category_options($categories), $categoryFilter, 0, 0, 0, '', 0, 0, 0, '', 'minwidth220 digiboard-risklibrary-category-select', 1);
print '</div>';
print '<div class="notion-filter-group">';
print '<span class="opacitymedium" title="' . dol_escape_htmltag($langs->transnoentities('RiskLibrarySharedApplication')) . '"><i class="fas fa-sitemap pictofixedwidth"></i></span>';
print $form->selectarray('application_filter', ['' => '-- ' . $langs->transnoentities('RiskLibrarySharedAllApplications') . ' --', 'applied' => $langs->transnoentities('RiskLibrarySharedAppliedSomewhere'), 'notapplied' => $langs->transnoentities('RiskLibrarySharedNotApplied')], $applicationFilter, 0, 0, 0, '', 0, 0, 0, '', 'minwidth150', 1);
print '</div>';
print '<div class="notion-search-group">';
print '<input type="text" name="search_model" class="centpercent" value="' . dol_escape_htmltag($searchModel) . '" placeholder="' . dol_escape_htmltag($langs->transnoentities('RiskLibrarySharedSearch')) . '">';
print '<input type="submit" class="button small" value="' . dol_escape_htmltag($langs->transnoentities('Search')) . '">';
if (!empty(array_diff_key($filterParams, ['limit' => 1]))) {
    print '<a href="' . $pageUrl . '" class="notion-btn-reset" title="' . dol_escape_htmltag($langs->transnoentities('Reset')) . '"><i class="fas fa-times"></i></a>';
}
print '</div>';
print '</form>';

// Form of the import of a CSV file, sent by its button in the title
if ($permissiontoadd) {
    print '<form method="POST" action="' . $pageUrl . '" enctype="multipart/form-data" style="display: none;">';
    print '<input type="hidden" name="token" value="' . newToken() . '">';
    print '<input type="hidden" name="action" value="importLibrary">';
    foreach ($listParams as $name => $value) {
        print '<input type="hidden" name="' . $name . '" value="' . dol_escape_htmltag((string) $value) . '">';
    }
    print '<input type="file" id="digiboard-risklibrary-file" name="libraryfile" accept=".csv,text/csv" onchange="if (this.files.length) { this.form.submit(); }">';
    print '</form>';
}

/*
 * List of the models
 */

// Where each model is applied: its GP/UT and their entities
$applications = [];
foreach ($models as $model) {
    $applications[$model->rowid] = ['elements' => 0, 'entities' => []];
    foreach ($links[$model->rowid] ?? [] as $link) {
        if ($link->applied) {
            $applications[$model->rowid]['elements']++;
            $applications[$model->rowid]['entities'][$link->element_entity] = true;
        }
    }
}

// Models the filters keep: their level, category, application, and the search in their words and actions
$visibleModels = array_filter($models, static function (stdClass $model) use ($cotationFilter, $categoryFilter, $applicationFilter, $filterEntity, $searchModel, $categories, $applications): bool {
    $application = $applications[$model->rowid];
    if ($cotationFilter !== 'all' && digiboard_risklibrary_level_key($model->cotation) !== $cotationFilter) {
        return false;
    }
    if ($categoryFilter >= 0 && $model->category !== $categoryFilter) {
        return false;
    }
    if (($applicationFilter === 'applied' && $application['elements'] === 0) || ($applicationFilter === 'notapplied' && $application['elements'] > 0)) {
        return false;
    }
    if ($filterEntity > 0 && !isset($application['entities'][$filterEntity])) {
        return false;
    }
    if ($searchModel === '') {
        return true;
    }
    $haystack = implode(' ', array_merge([$model->ref, $model->label, $model->description, $categories[$model->category]['name'] ?? ''], array_map(fn ($action) => $action->label, $model->actions)));

    return mb_stripos($haystack, $searchModel) !== false;
});

// Sorted by the column chosen, then by code
uasort($visibleModels, static function (stdClass $a, stdClass $b) use ($sortfield, $sortorder, $categories, $applications): int {
    switch ($sortfield) {
        case 'category':
            $result = strcoll((string) ($categories[$a->category]['name'] ?? ''), (string) ($categories[$b->category]['name'] ?? ''));
            break;
        case 'label':
            $result = strcasecmp($a->label, $b->label);
            break;
        case 'cotation':
            $result = $a->cotation <=> $b->cotation;
            break;
        case 'application':
            $result = $applications[$a->rowid]['elements'] <=> $applications[$b->rowid]['elements'];
            break;
        default:
            $result = 0;
    }
    $result = $result ?: strnatcasecmp($a->ref, $b->ref);

    return $sortorder === 'DESC' ? -$result : $result;
});

// The page asked, the last one when the filters left fewer models
$total = count($visibleModels);
if ($page * $limit >= $total) {
    $page = max(0, (int) ceil($total / $limit) - 1);
}
$pageModels = array_slice($visibleModels, $page * $limit, $limit, true);

// Count and pages, the limit chosen sends the form back
print '<form method="GET" action="' . $pageUrl . '" id="searchFormList">';
foreach (array_diff_key($filterParams, ['limit' => 1]) + ['sortfield' => $sortfield, 'sortorder' => $sortorder] as $name => $value) {
    print '<input type="hidden" name="' . $name . '" value="' . dol_escape_htmltag((string) $value) . '">';
}
// Lines left from this page on, one more than the limit at most: what tells print_barre_liste() a next page exists
print_barre_liste('', $page, $pageUrl, $param, $sortfield, $sortorder, '', min($total - $page * $limit, $limit + 1), $total, 'fa-book', 0, '', '', $limit, 0, 0, 1);
print '</form>';

print '<div class="notion-table-card">';
print '<table class="notion-table">';
print '<thead><tr>';
print_liste_field_titre('RiskLibrarySharedCode', $pageUrl, 'ref', '', $param, '', $sortfield, $sortorder, 'nowrap notion-col-ref ');
print_liste_field_titre('RiskLibrarySharedCategoryShort', $pageUrl, 'category', '', $param, '', $sortfield, $sortorder, 'center nowrap notion-col-category ');
print_liste_field_titre('RiskLibrarySharedModel', $pageUrl, 'label', '', $param, '', $sortfield, $sortorder, 'notion-col-description ');
print_liste_field_titre('RiskLibrarySharedCotation', $pageUrl, 'cotation', '', $param, '', $sortfield, $sortorder, 'nowrap digiboard-risklibrary-col-cotation ');
print '<th class="digiboard-risklibrary-col-plan"><i class="fas fa-tasks"></i> ' . $langs->trans('RiskLibrarySharedActionPlan') . '</th>';
print_liste_field_titre('RiskLibrarySharedApplication', $pageUrl, 'application', '', $param, '', $sortfield, $sortorder, 'nowrap digiboard-risklibrary-col-application ');
print '<th class="digiboard-risklibrary-col-buttons"></th>';
print '</tr></thead>';
print '<tbody>';

if (empty($pageModels)) {
    print '<tr><td colspan="7"><span class="notion-empty-text">' . $langs->trans(empty($models) ? 'RiskLibrarySharedNoModel' : 'RiskLibrarySharedNoMatch') . '</span></td></tr>';
}

foreach ($pageModels as $model) {
    $appliedElements = $applications[$model->rowid]['elements'];
    $appliedEntities = $applications[$model->rowid]['entities'];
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
    if ($permissiontoadd && !empty($locked[$model->rowid])) {
        print '<span class="notion-action-btn is-icon digiboard-risklibrary-locked" title="' . dol_escape_htmltag($langs->transnoentities('RiskLibrarySharedLocked', $locked[$model->rowid])) . '"><i class="fas fa-lock"></i></span>';
    } elseif ($permissiontoadd) {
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

print digiboard_risklibrary_category_select_script('category_id');
print digiboard_risklibrary_batch_script($pageUrl);

// End of page
llxFooter();
$db->close();
