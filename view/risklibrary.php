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
 * \brief   Shared risk library (#149): the models of generic risks, their application to the GP/UT of every entity,
 *          the import and the export of a library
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
global $conf, $db, $hookmanager, $langs, $mc, $moduleName, $mysoc, $user;

require_once __DIR__ . '/../lib/digiboard_risklibrary.lib.php';

// Load translation files required by the page
saturne_load_langs(['digiboard@digiboard']);
$langs->load('digiriskdolibarr@digiriskdolibarr');

// Security check - The library makes risks in the GP/UT: the rights of the risks apply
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
$action  = GETPOST('action', 'aZ09');
$confirm = GETPOST('confirm', 'alpha');
$modelId = GETPOSTINT('modelid');
$pageUrl = $_SERVER['PHP_SELF'];

$form       = new Form($db);
$categories = digiboard_risklibrary_categories();
$cotations  = digiboard_risklibrary_cotations();
$models     = digiboard_risklibrary_fetch_all($db);

// The entities the user reaches, as the risk list of DigiBoard gets them
$entities = [];
if (isModEnabled('multicompany') && is_object($mc)) {
    $entities = $mc->getEntitiesList(true, false, true);
}
if (empty($entities)) {
    $entities[(int) $conf->entity] = getDolGlobalString('MAIN_INFO_SOCIETE_NOM', $mysoc->name ?? '');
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

// Create or update a model: its change goes to every risk created from it
if (in_array($action, ['addModel', 'updateModel'], true) && $permissiontoadd && !GETPOST('cancel', 'alpha')) {
    $previous = $action === 'updateModel' ? ($models[$modelId] ?? null) : null;
    $values   = [
        'ref'         => trim(GETPOST('ref', 'alphanohtml')),
        'label'       => trim(GETPOST('label', 'alphanohtml')),
        'category'    => GETPOST('category', 'alpha') !== '' ? GETPOSTINT('category') : -1,
        'description' => trim(GETPOST('description', 'alphanohtml')),
        'cotation'    => GETPOSTINT('cotation'),
    ];

    $errors = digiboard_risklibrary_check($models, $categories, $previous ? $previous->rowid : 0, $values);
    if ($action === 'updateModel' && !$previous) {
        $errors[] = $langs->trans('ErrorRecordNotFound');
    }
    if (!empty($errors)) {
        setEventMessages('', $errors, 'errors');
        $action = $previous ? 'edit' : 'create';
    } else {
        $result = digiboard_risklibrary_save_and_propagate($db, $user, $previous, $values);
        if ($result['id'] > 0) {
            setEventMessages($langs->trans('RiskLibrarySharedSaved'), null);
            if ($result['updated'] > 0) {
                setEventMessages($langs->trans('RiskLibrarySharedPropagated', $result['updated']), null);
            }
            if ($result['errors'] > 0) {
                setEventMessages($langs->trans('RiskLibrarySharedPropagateErrors', $result['errors']), null, 'warnings');
            }
            header('Location: ' . $pageUrl);
            exit;
        }
        setEventMessages($db->lasterror(), null, 'errors');
        $action = $previous ? 'edit' : 'create';
    }
}

// Delete a model: the risks already created stay, the library no longer updates them
if ($action === 'confirm_deleteModel' && $confirm === 'yes' && $permissiontoadd && isset($models[$modelId])) {
    if (digiboard_risklibrary_delete($db, $modelId) > 0) {
        setEventMessages($langs->trans('RiskLibrarySharedDeleted'), null);
    } else {
        setEventMessages($db->lasterror(), null, 'errors');
    }
    header('Location: ' . $pageUrl);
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
    header('Location: ' . $pageUrl);
    exit;
}

// Application of a model: a GP/UT checked gets its risk, a GP/UT unchecked has its risk archived
$elements = digiboard_risklibrary_fetch_elements($db, array_keys($entities));
if ($action === 'saveApplication' && $permissiontoadd && isset($models[$modelId])) {
    $checked = array_flip(array_map('intval', GETPOST('elements', 'array')));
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
    header('Location: ' . $pageUrl . '?action=assign&modelid=' . $modelId . '&token=' . newToken());
    exit;
}

/*
 * View
 */

saturne_header(0, '', $title, $helpUrl);

print '<style>
.digiboard-risklibrary-picto { width: 24px; height: 24px; vertical-align: middle; }
.digiboard-risklibrary-cotation { display: inline-block; min-width: 3em; padding: 2px 6px; border-radius: 3px; text-align: center; font-weight: bold; }
.digiboard-risklibrary-form-row { display: flex; flex-wrap: wrap; gap: 8px; margin-bottom: 6px; align-items: center; }
.digiboard-risklibrary-entity { margin: 6px 0; border: 1px solid #ddd; border-radius: 4px; padding: 4px 10px; }
.digiboard-risklibrary-entity summary { cursor: pointer; font-weight: bold; padding: 4px 0; }
.digiboard-risklibrary-element { padding: 3px 0; display: flex; gap: 8px; align-items: center; }
.digiboard-risklibrary-element label { cursor: pointer; }
</style>';

// Cotation as the risk lists show it: a box of the colour of its level
$cotationBadge = static function (int $cotation, string $text = '') use ($langs, $cotations): string {
    $color = digiboard_risklibrary_cotation_color($cotation);
    $level = $cotations[digiboard_risklibrary_cotation_level($cotation)];

    return '<span class="digiboard-risklibrary-cotation" style="background: ' . $color . '; color: ' . ($cotation >= 48 ? '#fff' : '#333') . ';" title="' . dol_escape_htmltag($langs->transnoentities($level)) . '">' . ($text !== '' ? $text : $cotation) . '</span>';
};

if ($action === 'deleteModel' && isset($models[$modelId])) {
    print $form->formconfirm($pageUrl . '?modelid=' . $modelId, $langs->trans('RiskLibrarySharedDeleteModel'), $langs->trans('RiskLibrarySharedConfirmDelete', $models[$modelId]->ref . ' - ' . $models[$modelId]->label), 'confirm_deleteModel', '', 'yes', 1);
}

$buttons  = dolGetButtonTitle($langs->trans('RiskLibrarySharedExport'), '', 'fa fa-file-csv', $pageUrl . '?action=export&token=' . newToken(), '', !empty($models) ? 1 : 0);
$buttons .= dolGetButtonTitle($langs->trans('RiskLibrarySharedNewModel'), '', 'fa fa-plus-circle', $pageUrl . '?action=create&token=' . newToken(), '', $permissiontoadd ? 1 : 0);
print load_fiche_titre($title, $buttons, 'fontawesome_fa-book_fas');

print '<div class="opacitymedium marginbottomonly">' . $langs->trans('SharedRiskLibraryIntro') . '</div>';

// Import of a library
if ($permissiontoadd) {
    print '<form method="POST" action="' . $pageUrl . '" enctype="multipart/form-data" class="marginbottomonly">';
    print '<input type="hidden" name="token" value="' . newToken() . '">';
    print '<input type="hidden" name="action" value="importLibrary">';
    print '<div class="digiboard-risklibrary-form-row">';
    print $form->textwithpicto('<strong>' . $langs->trans('RiskLibrarySharedImport') . '</strong>', $langs->trans('RiskLibrarySharedImportHelp'));
    print '<input type="file" name="libraryfile" accept=".csv,text/csv" required>';
    print '<input type="submit" class="button smallpaddingimp" value="' . dol_escape_htmltag($langs->trans('Import')) . '">';
    print '</div>';
    print '</form>';
}

// Form of a new model, or of the model being edited, in place of its row
$modelForm = static function (?stdClass $model) use ($langs, $pageUrl, $categories, $cotations, $form): string {
    $categoryOptions = [];
    foreach ($categories as $position => $category) {
        $categoryOptions[$position] = $category['name'];
    }
    $cotationOptions = [];
    foreach ($cotations as $cotation => $levelKey) {
        $cotationOptions[$cotation] = $langs->trans($levelKey);
    }

    $out  = '<tr class="oddeven" id="digiboard-risklibrary-form"><td colspan="7">';
    $out .= '<form method="POST" action="' . $pageUrl . '">';
    $out .= '<input type="hidden" name="token" value="' . newToken() . '">';
    $out .= '<input type="hidden" name="action" value="' . ($model ? 'updateModel' : 'addModel') . '">';
    if ($model) {
        $out .= '<input type="hidden" name="modelid" value="' . (int) $model->rowid . '">';
    }
    $out .= '<div class="digiboard-risklibrary-form-row">';
    $out .= '<input type="text" name="ref" class="maxwidth100" maxlength="128" required placeholder="' . dol_escape_htmltag($langs->trans('RiskLibrarySharedCode')) . '" value="' . dol_escape_htmltag(GETPOSTISSET('ref') ? GETPOST('ref', 'alphanohtml') : ($model->ref ?? '')) . '">';
    $out .= '<input type="text" name="label" class="minwidth300" maxlength="255" required placeholder="' . dol_escape_htmltag($langs->trans('Label')) . '" value="' . dol_escape_htmltag(GETPOSTISSET('label') ? GETPOST('label', 'alphanohtml') : ($model->label ?? '')) . '">';
    $out .= $form->selectarray('category', $categoryOptions, GETPOSTISSET('category') ? GETPOST('category', 'alpha') : ($model->category ?? ''), $langs->trans('RiskLibrarySharedCategory'), 0, 0, '', 0, 0, 0, '', 'minwidth300');
    $out .= $form->selectarray('cotation', $cotationOptions, GETPOSTISSET('cotation') ? GETPOSTINT('cotation') : ($model->cotation ?? 0), 0, 0, 0, '', 0, 0, 0, '', 'minwidth150');
    $out .= '</div>';
    $out .= '<textarea name="description" class="centpercent" rows="3" placeholder="' . dol_escape_htmltag($langs->trans('Description')) . '">' . dol_escape_htmltag(GETPOSTISSET('description') ? GETPOST('description', 'alphanohtml') : ($model->description ?? ''), 0, 1) . '</textarea>';
    if ($model) {
        $out .= '<div class="opacitymedium">' . $langs->trans('RiskLibrarySharedEditHelp') . '</div>';
    }
    $out .= '<div class="digiboard-risklibrary-form-row">';
    $out .= '<input type="submit" class="button button-save smallpaddingimp" value="' . dol_escape_htmltag($langs->trans('Save')) . '">';
    $out .= '<a class="button button-cancel smallpaddingimp" href="' . $pageUrl . '">' . $langs->trans('Cancel') . '</a>';
    $out .= '</div>';
    $out .= '</form>';
    $out .= '</td></tr>';

    return $out;
};

$links = digiboard_risklibrary_fetch_links($db);

print '<div class="div-table-responsive-no-min">';
print '<table class="noborder centpercent">';
print '<tr class="liste_titre">';
print '<td>' . $langs->trans('RiskLibrarySharedCode') . '</td>';
print '<td>' . $langs->trans('RiskLibrarySharedCategory') . '</td>';
print '<td>' . $langs->trans('Label') . '</td>';
print '<td>' . $langs->trans('Description') . '</td>';
print '<td class="center">' . $langs->trans('RiskLibrarySharedCotation') . '</td>';
print '<td class="center">' . $langs->trans('RiskLibrarySharedApplication') . '</td>';
print '<td></td>';
print '</tr>';

if ($action === 'create' && $permissiontoadd) {
    print $modelForm(null);
}

if (empty($models) && $action !== 'create') {
    print '<tr><td colspan="7"><span class="opacitymedium">' . $langs->trans('RiskLibrarySharedNoModel') . '</span></td></tr>';
}

foreach ($models as $model) {
    if ($action === 'edit' && $modelId === $model->rowid && $permissiontoadd) {
        print $modelForm($model);
        continue;
    }

    // Where the model is applied: its GP/UT and their entities
    $appliedElements = 0;
    $appliedEntities = [];
    foreach ($links[$model->rowid] ?? [] as $link) {
        if ($link->applied) {
            $appliedElements++;
            $appliedEntities[$link->element_entity] = true;
        }
    }

    print '<tr class="oddeven' . ($action === 'assign' && $modelId === $model->rowid ? ' highlight' : '') . '">';
    print '<td class="nowraponall"><strong>' . dol_escape_htmltag($model->ref) . '</strong></td>';
    print '<td class="tdoverflowmax250">' . digiboard_risklibrary_category_html($categories, $model->category) . '</td>';
    print '<td class="tdoverflowmax200" title="' . dol_escape_htmltag($model->label) . '">' . dol_escape_htmltag($model->label) . '</td>';
    print '<td class="tdoverflowmax300" title="' . dol_escape_htmltag($model->description, 0, 1) . '">' . dol_escape_htmltag($model->description, 0, 1) . '</td>';
    print '<td class="center">' . $cotationBadge($model->cotation) . '</td>';
    print '<td class="center nowraponall">' . $langs->trans('RiskLibrarySharedApplicationCount', $appliedElements, count($appliedEntities)) . '</td>';
    print '<td class="right nowraponall">';
    print '<a class="paddingright" href="' . $pageUrl . '?action=assign&token=' . newToken() . '&modelid=' . $model->rowid . '#digiboard-risklibrary-assign" title="' . dol_escape_htmltag($langs->trans('RiskLibrarySharedApply')) . '"><i class="fas fa-sitemap"></i></a>';
    if ($permissiontoadd) {
        print '<a class="editfielda paddingright" href="' . $pageUrl . '?action=edit&token=' . newToken() . '&modelid=' . $model->rowid . '#digiboard-risklibrary-form">' . img_edit() . '</a>';
        print '<a class="paddingright" href="' . $pageUrl . '?action=deleteModel&token=' . newToken() . '&modelid=' . $model->rowid . '">' . img_delete() . '</a>';
    }
    print '</td>';
    print '</tr>';
}

print '</table>';
print '</div>';

/*
 * Application of a model: the GP/UT of every entity, by entity, in the order of their tree
 */

if ($action === 'assign' && isset($models[$modelId])) {
    $model      = $models[$modelId];
    $modelLinks = $links[$modelId] ?? [];
    $riskList   = dol_buildpath('/digiboard/view/risk_list.php', 1);

    print '<div id="digiboard-risklibrary-assign"></div>';
    print load_fiche_titre(dol_escape_htmltag($langs->transnoentities('RiskLibrarySharedApplyTitle', $model->ref . ' - ' . $model->label)), '', 'fontawesome_fa-sitemap_fas');
    print '<div class="opacitymedium marginbottomonly">' . $langs->trans('RiskLibrarySharedApplyHelp') . '</div>';

    print '<form method="POST" action="' . $pageUrl . '">';
    print '<input type="hidden" name="token" value="' . newToken() . '">';
    print '<input type="hidden" name="action" value="saveApplication">';
    print '<input type="hidden" name="modelid" value="' . $modelId . '">';

    foreach ($entities as $entity => $entityName) {
        $entityElements = $elements[$entity] ?? [];
        $appliedCount   = 0;
        foreach ($entityElements as $elementId => $element) {
            $appliedCount += !empty($modelLinks[$elementId]->applied) ? 1 : 0;
        }

        print '<details class="digiboard-risklibrary-entity"' . ($appliedCount > 0 || count($entities) == 1 ? ' open' : '') . '>';
        print '<summary>' . dol_escape_htmltag((string) $entityName) . ' <span class="opacitymedium">(' . $langs->trans('RiskLibrarySharedEntityCount', $appliedCount, count($entityElements)) . ')</span></summary>';
        if (empty($entityElements)) {
            print '<div class="opacitymedium">' . $langs->trans('RiskLibrarySharedNoElement') . '</div>';
        } else {
            print '<div class="digiboard-risklibrary-element"><label><input type="checkbox" class="digiboard-risklibrary-checkall"' . ($permissiontoadd ? '' : ' disabled') . '> <em>' . $langs->trans('RiskLibrarySharedCheckAll') . '</em></label></div>';
        }
        foreach ($entityElements as $elementId => $element) {
            $link    = $modelLinks[$elementId] ?? null;
            $applied = $link && $link->applied;
            $icon    = $element->element_type === 'groupment' ? 'fa-network-wired' : 'fa-briefcase';

            print '<div class="digiboard-risklibrary-element" style="padding-left: ' . (20 * (int) $element->depth) . 'px;">';
            print '<label><input type="checkbox" name="elements[]" value="' . (int) $elementId . '"' . ($applied ? ' checked' : '') . ($permissiontoadd ? '' : ' disabled') . '> ';
            print '<i class="fas ' . $icon . ' opacitymedium"></i> ' . dol_escape_htmltag($element->ref . ' - ' . $element->label) . '</label>';
            if ($applied && $link->risk_ref !== '') {
                $openUrl = $riskList . '?action=openrisk&open_id=' . $link->fk_risk . '&open_entity=' . (int) $entity . '&token=' . newToken();
                print ' <a href="' . $openUrl . '" class="opacitymedium">' . dol_escape_htmltag($link->risk_ref) . '</a>';
                if ($link->cotation !== null) {
                    print ' ' . $cotationBadge((int) $link->cotation);
                }
            } elseif ($applied) {
                print ' <span class="warning">' . $langs->trans('RiskLibrarySharedRiskMissing') . '</span>';
            } elseif ($link && $link->risk_ref !== '') {
                print ' <span class="opacitymedium">' . $langs->trans('RiskLibrarySharedWithdrawn', dol_escape_htmltag($link->risk_ref)) . '</span>';
            }
            print '</div>';
        }
        print '</details>';
    }

    if ($permissiontoadd) {
        print '<div class="center margintoponly"><input type="submit" class="button button-save" value="' . dol_escape_htmltag($langs->trans('RiskLibrarySharedSaveApplication')) . '"></div>';
    }
    print '</form>';

    print '<script>
document.querySelectorAll(".digiboard-risklibrary-checkall").forEach(function (checkAll) {
    checkAll.addEventListener("change", function () {
        checkAll.closest("details").querySelectorAll("input[name=\'elements[]\']").forEach(function (box) {
            box.checked = checkAll.checked;
        });
    });
});
</script>';
}

// End of page
llxFooter();
$db->close();
