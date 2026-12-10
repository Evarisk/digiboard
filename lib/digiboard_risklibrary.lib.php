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
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

/**
 * \file    lib/digiboard_risklibrary.lib.php
 * \ingroup digiboard
 * \brief   Shared risk library (#149): generic risks managed once from DigiBoard and applied to the GP/UT of every
 *          entity, without the sharing of Multicompany. Each GP/UT targeted gets a real risk of its own entity,
 *          created from the model: the risk lists, the DU, the statistics read it like any other risk. A change of
 *          the model is applied to every risk created from it.
 *
 * Tables: llx_digiboard_risklibrary (the models, in the entity that manages the library),
 * llx_digiboard_risklibrary_action (the action plan of a model), llx_digiboard_risklibrary_element (the application of
 * a model to a GP/UT of any entity, with the risk created there) and llx_digiboard_risklibrary_task (the task created
 * for an action on each of these risks).
 *
 * A change reaches hundreds of GP/UT, one risk after the other: it is done in batches, each a request of a few seconds.
 * What a change of a model still has to bring to each risk is kept in sync_status, so it goes on where it stopped.
 */

require_once __DIR__ . '/digiboard.lib.php';

/**
 * Library of generic risks Evarisk publishes on GitHub, read when no other address is set up
 */
const DIGIBOARD_RISKLIBRARY_GITHUB_DEFAULT_URL = 'https://raw.githubusercontent.com/Evarisk/digiboard/main/library/risk-library.csv';

/**
 * Seconds a request spends on the GP/UT of a change before it answers, the next request going on with the others
 */
const DIGIBOARD_RISKLIBRARY_BATCH_SECONDS = 5;

/**
 * What a change of a model still has to bring to a risk (sync_status of its application, 0 for nothing, negative once it
 * failed): the category, the description and the action plan; a new assessment too; the same for a risk reassessed on site
 */
const DIGIBOARD_RISKLIBRARY_SYNC_REPORT = 1;
const DIGIBOARD_RISKLIBRARY_SYNC_ASSESS = 2;
const DIGIBOARD_RISKLIBRARY_SYNC_RESET  = 3;

/**
 * Cotations offered for a model: those of the standard method of Digirisk. A model imported from a risk carries the exact
 * cotation of the risk, any from 0 to 100
 *
 * @return array<int, string> Translation key of the level, by cotation
 */
function digiboard_risklibrary_cotations(): array
{
    return [0 => 'GreyRisk', 48 => 'OrangeRisk', 51 => 'RedRisk', 100 => 'BlackRisk'];
}

/**
 * Colour of the level of a cotation, as Digirisk paints it
 *
 * @param  int    $cotation Cotation
 * @return string           CSS colour
 */
function digiboard_risklibrary_cotation_color(int $cotation): string
{
    if ($cotation >= 80) {
        return '#2b2b2b';
    }
    if ($cotation >= 51) {
        return '#e05353';
    }
    if ($cotation >= 48) {
        return '#e9ad4f';
    }

    return '#ececec';
}

/**
 * Level of the scale a cotation falls into, as a cotation a model can carry (0-47, 48-50, 51-79, 80-100)
 *
 * @param  int $cotation Any cotation from 0 to 100
 * @return int           Cotation of the level, a key of digiboard_risklibrary_cotations()
 */
function digiboard_risklibrary_cotation_level(int $cotation): int
{
    if ($cotation >= 80) {
        return 100;
    }
    if ($cotation >= 51) {
        return 51;
    }
    if ($cotation >= 48) {
        return 48;
    }

    return 0;
}

/**
 * Danger categories of the risks, from the JSON file of Digirisk
 *
 * @return array<int, array<string, mixed>> Category (name, thumbnail_name, position), by position
 */
function digiboard_risklibrary_categories(): array
{
    $categories = [];

    $file = dol_buildpath('/digiriskdolibarr/js/json/dangerCategories.json', 0);
    if (file_exists($file)) {
        $json = json_decode((string) file_get_contents($file), true);
        foreach ($json[0]['risk'] ?? [] as $category) {
            $categories[(int) $category['position']] = $category;
        }
    }

    return $categories;
}

/**
 * Picto of a danger category, as the simplified risk list shows it
 *
 * @param  array<int, array<string, mixed>> $categories Categories, from digiboard_risklibrary_categories()
 * @param  int                              $category   Position of the category
 * @return string                                       HTML of the picto, a warning sign when the category has none
 */
function digiboard_risklibrary_category_picto(array $categories, int $category): string
{
    $name = (string) ($categories[$category]['name'] ?? '');
    if (empty($categories[$category]['thumbnail_name'])) {
        return '<i class="fas fa-exclamation-triangle notion-category-fallback" title="' . dol_escape_htmltag($name) . '"></i>';
    }

    return '<img src="' . dol_buildpath('/digiriskdolibarr/img/categorieDangers/' . $categories[$category]['thumbnail_name'] . '.png', 1) . '" class="notion-category-picto" alt="' . dol_escape_htmltag($name) . '" title="' . dol_escape_htmltag($name) . '">';
}

/**
 * Options of the danger categories for a select, each with its picto as the simplified risk list shows them
 *
 * @param  array<int, array<string, mixed>>        $categories Categories, from digiboard_risklibrary_categories()
 * @return array<int, array{label: string, data-html: string}> Option, by position of the category
 */
function digiboard_risklibrary_category_options(array $categories): array
{
    $options = [];
    foreach ($categories as $position => $category) {
        $picto = '';
        if (!empty($category['thumbnail_name'])) {
            $picto = '<img src="' . dol_buildpath('/digiriskdolibarr/img/categorieDangers/' . $category['thumbnail_name'] . '.png', 1) . '" class="notion-category-option-picto">';
        }
        $options[$position] = ['label' => (string) $category['name'], 'data-html' => $picto . dol_escape_htmltag((string) $category['name'])];
    }

    return $options;
}

/**
 * Script showing the picto of the category chosen in a select of the danger categories, as in its list of choices: the
 * same select2 settings as the category filter of the simplified risk list
 *
 * @param  string $htmlName Name of the select
 * @return string           HTML of the script
 */
function digiboard_risklibrary_category_select_script(string $htmlName): string
{
    return '<script nonce="' . getNonce() . '">
$(document).ready(function () {
    var select = $("#' . dol_escape_js($htmlName) . '");
    if (!$.fn.select2 || !select.data("select2")) {
        return;
    }
    var withPicto = function (item) {
        if (item.element && $(item.element).attr("data-html") !== undefined && typeof htmlEntityDecodeJs === "function") {
            return htmlEntityDecodeJs($(item.element).attr("data-html"));
        }
        return item.text;
    };
    select.select2({templateResult: withPicto, templateSelection: withPicto, escapeMarkup: function (markup) { return markup; }, containerCssClass: ":all:", selectionCssClass: ":all:", dropdownCssClass: "ui-dialog"});
});
</script>';
}

/**
 * Level of the scale of a cotation, in the words and the colours of the simplified risk list
 *
 * @param  int    $cotation Cotation
 * @return string           Key of the level: low, plan, treat or unacceptable
 */
function digiboard_risklibrary_level_key(int $cotation): string
{
    return [0 => 'low', 48 => 'plan', 51 => 'treat', 100 => 'unacceptable'][digiboard_risklibrary_cotation_level($cotation)];
}

/**
 * Translation keys of the levels of the scale, by key of level
 *
 * @return array<string, string> Translation key, by key of level
 */
function digiboard_risklibrary_level_labels(): array
{
    return ['low' => 'RiskLow', 'plan' => 'RiskToPlan', 'treat' => 'RiskToTreat', 'unacceptable' => 'RiskUnacceptable'];
}

/**
 * Cotation as a chip of the colour of its level, the words of the level beside it unless small
 *
 * @param  int    $cotation Cotation
 * @param  bool   $small    Number alone
 * @param  string $title    Tooltip, the level and the cotation when empty
 * @param  string $morecss  More classes
 * @return string           HTML of the chip
 */
function digiboard_risklibrary_cotation_pill(int $cotation, bool $small = false, string $title = '', string $morecss = ''): string
{
    global $langs;

    $level = digiboard_risklibrary_level_key($cotation);
    $text  = $langs->transnoentities(digiboard_risklibrary_level_labels()[$level]);

    return '<span class="notion-status-pill status-' . $level . ($small ? ' is-small' : '') . ($morecss ? ' ' . $morecss : '') . '" title="' . dol_escape_htmltag($title ?: $text . ' (' . $cotation . ')') . '">' . ($small ? $cotation : dol_escape_htmltag($text) . ' (' . $cotation . ')') . '</span>';
}

/**
 * Entities the user reaches, with their name, as Multicompany lists them in its entity selector
 *
 * @param  DoliDB             $db Database handler
 * @return array<int, string>     Name of the entity, by ID; the current entity alone without Multicompany
 */
function digiboard_risklibrary_entities(DoliDB $db): array
{
    global $conf, $mysoc;

    // Read without loading the constants of each entity, ten seconds for a hundred entities otherwise (#153)
    $entities = digiboard_get_entities($db);
    if (empty($entities)) {
        $entities[(int) $conf->entity] = getDolGlobalString('MAIN_INFO_SOCIETE_NOM', $mysoc->name ?? '');
    }

    return $entities;
}

/**
 * Entities of digiboard_risklibrary_entities() shared out by the right of the user on the risks of each: the right asked
 * in the current entity says nothing of the others
 *
 * @param  DoliDB $db    Database handler
 * @param  User   $user  User
 * @param  string $right Right on the risks of Digirisk: read or write
 * @return array{granted: array<int, string>, denied: array<int, string>} Name of the entities where the user has the right,
 *                                                                        and of those using Digirisk where it has not, by ID
 */
function digiboard_risklibrary_entities_by_right(DoliDB $db, User $user, string $right): array
{
    $entities = digiboard_risklibrary_entities($db);
    $enabled  = array_flip(digiboard_entities_with_const($db, array_keys($entities), 'MAIN_MODULE_DIGIRISKDOLIBARR'));
    $granted  = array_flip(digiboard_entities_with_right($db, $user, array_keys($entities), 'digiriskdolibarr', 'risk', $right));

    return [
        'granted' => array_intersect_key($entities, $granted),
        'denied'  => array_diff_key(array_intersect_key($entities, $enabled), $granted),
    ];
}

/**
 * Entities where a model is applied and where the user cannot change the risks: a change of the model would rewrite
 * their risks, so the model is not for this user to change, only to apply in its own entities
 *
 * @param  array<int, stdClass> $modelLinks Applications of the model, from digiboard_risklibrary_fetch_links()
 * @param  array<int, string>   $denied     Entities denied to the user, from digiboard_risklibrary_entities_by_right()
 * @return array<int>                       Entities that keep the model from being changed
 */
function digiboard_risklibrary_locking_entities(array $modelLinks, array $denied): array
{
    $locking = [];
    foreach ($modelLinks as $link) {
        if ($link->applied && $link->risk_ref !== '' && isset($denied[$link->element_entity])) {
            $locking[$link->element_entity] = (int) $link->element_entity;
        }
    }

    return array_values($locking);
}

/**
 * Address of the library Evarisk publishes on GitHub, the one set up or the default one; a link to a file on github.com
 * is turned into the address of its raw content
 *
 * @return string Address of the CSV file
 */
function digiboard_risklibrary_github_url(): string
{
    $url = trim(getDolGlobalString('DIGIBOARD_RISKLIBRARY_GITHUB_URL'));
    if ($url === '') {
        $url = DIGIBOARD_RISKLIBRARY_GITHUB_DEFAULT_URL;
    }

    return (string) preg_replace('#^https://github\.com/([^/]+)/([^/]+)/blob/(.+)$#', 'https://raw.githubusercontent.com/$1/$2/$3', $url);
}

/**
 * Read the library Evarisk publishes on GitHub
 *
 * @param  string                                 $url Address of the CSV file, https only
 * @return array{content: string, error: string}      Content of the file, or the reason it could not be read
 */
function digiboard_risklibrary_fetch_remote(string $url): array
{
    if (!preg_match('#^https://#i', $url)) {
        return ['content' => '', 'error' => 'https'];
    }

    require_once DOL_DOCUMENT_ROOT . '/core/lib/geturl.lib.php';
    $result = getURLContent($url, 'GET', '', 1, [], ['https'], 0);

    $code = (int) ($result['http_code'] ?? 0);
    if ($code !== 200) {
        return ['content' => '', 'error' => $code > 0 ? 'HTTP ' . $code : (string) ($result['curl_error_msg'] ?? 'network')];
    }
    $content = (string) ($result['content'] ?? '');
    if ($content === '' || strlen($content) > 2097152) {
        return ['content' => '', 'error' => $content === '' ? 'empty' : 'size'];
    }

    return ['content' => $content, 'error' => ''];
}

/**
 * A code free in the library, the one given with a number added when it is taken
 *
 * @param  array<int, stdClass> $models Models of the library
 * @param  string               $ref    Code wanted
 * @return string                       Code free
 */
function digiboard_risklibrary_free_ref(array $models, string $ref): string
{
    $taken = array_map(fn ($model) => dol_strtolower($model->ref), $models);
    $free  = $ref;
    for ($number = 2; in_array(dol_strtolower($free), $taken, true); $number++) {
        $free = $ref . '-' . $number;
    }

    return $free;
}

/**
 * Return the actions of the action plans of the models of the current entity, in their order
 *
 * @param  DoliDB                           $db      Database handler
 * @param  bool                             $removed True: the actions removed, whose tasks are still to withdraw
 * @return array<int, array<int, stdClass>>          Actions (rowid, label, position), by model ID then action ID
 */
function digiboard_risklibrary_fetch_actions(DoliDB $db, bool $removed = false): array
{
    global $conf;

    $actions = [];

    $sql  = 'SELECT rowid, fk_risklibrary, label, position FROM ' . MAIN_DB_PREFIX . 'digiboard_risklibrary_action';
    $sql .= ' WHERE entity = ' . (int) $conf->entity . ' AND removed = ' . ($removed ? 1 : 0);
    $sql .= ' ORDER BY fk_risklibrary ASC, position ASC, rowid ASC';

    $resql = $db->query($sql);
    if (!$resql) {
        dol_syslog(__FUNCTION__ . ': ' . $db->lasterror(), LOG_ERR);
        return $actions;
    }
    while ($obj = $db->fetch_object($resql)) {
        $obj->rowid    = (int) $obj->rowid;
        $obj->position = (int) $obj->position;

        $actions[(int) $obj->fk_risklibrary][$obj->rowid] = $obj;
    }
    $db->free($resql);

    return $actions;
}

/**
 * Return the models of the library of the current entity, by code, with their action plan
 *
 * @param  DoliDB               $db Database handler
 * @return array<int, stdClass>     Models (rowid, ref, label, category, description, cotation, actions), by ID
 */
function digiboard_risklibrary_fetch_all(DoliDB $db): array
{
    global $conf;

    $models  = [];
    $actions = digiboard_risklibrary_fetch_actions($db);

    $sql  = 'SELECT rowid, ref, label, category, description, cotation FROM ' . MAIN_DB_PREFIX . 'digiboard_risklibrary';
    $sql .= ' WHERE entity = ' . (int) $conf->entity;
    $sql .= ' ORDER BY ref ASC, rowid ASC';

    $resql = $db->query($sql);
    if (!$resql) {
        dol_syslog(__FUNCTION__ . ': ' . $db->lasterror(), LOG_ERR);
        return $models;
    }
    while ($obj = $db->fetch_object($resql)) {
        $obj->rowid       = (int) $obj->rowid;
        $obj->category    = (int) $obj->category;
        $obj->cotation    = (int) $obj->cotation;
        $obj->description = (string) $obj->description;
        $obj->actions     = $actions[$obj->rowid] ?? [];

        $models[$obj->rowid] = $obj;
    }
    $db->free($resql);

    return $models;
}

/**
 * Return the applications of the models to the GP/UT, with the risk created in each GP/UT and its current cotation
 *
 * @param  DoliDB                           $db      Database handler
 * @param  int                              $modelId Model, 0 for all of them
 * @return array<int, array<int, stdClass>>          Application (element_entity, fk_risk, applied, sync_status, risk_ref,
 *                                                   risk_status, risk_category, risk_description, cotation), by model ID
 *                                                   then GP/UT ID; risk_ref is empty when the risk is gone
 */
function digiboard_risklibrary_fetch_links(DoliDB $db, int $modelId = 0): array
{
    global $conf;

    $links = [];

    // The current assessment of a risk is its active one (status 1), the older ones are set back to 0
    $sql  = 'SELECT l.rowid, l.fk_risklibrary, l.element_entity, l.fk_element, l.fk_risk, l.applied, l.date_sync, l.sync_status,';
    $sql .= ' r.ref AS risk_ref, r.status AS risk_status, r.category AS risk_category, r.description AS risk_description, ra.cotation';
    $sql .= ' FROM ' . MAIN_DB_PREFIX . 'digiboard_risklibrary_element l';
    $sql .= ' LEFT JOIN ' . MAIN_DB_PREFIX . 'digiriskdolibarr_risk r ON r.rowid = l.fk_risk';
    $sql .= ' LEFT JOIN ' . MAIN_DB_PREFIX . 'digiriskdolibarr_riskassessment ra ON ra.fk_risk = r.rowid AND ra.status = 1';
    $sql .= ' WHERE l.entity = ' . (int) $conf->entity . ($modelId > 0 ? ' AND l.fk_risklibrary = ' . $modelId : '');
    $sql .= ' ORDER BY l.rowid ASC';

    $resql = $db->query($sql);
    if (!$resql) {
        dol_syslog(__FUNCTION__ . ': ' . $db->lasterror(), LOG_ERR);
        return $links;
    }
    while ($obj = $db->fetch_object($resql)) {
        $obj->rowid          = (int) $obj->rowid;
        $obj->element_entity = (int) $obj->element_entity;
        $obj->fk_risk        = (int) $obj->fk_risk;
        $obj->applied        = (int) $obj->applied;
        $obj->sync_status    = (int) $obj->sync_status;
        $obj->risk_ref       = (string) $obj->risk_ref;
        $obj->risk_status    = (int) $obj->risk_status;
        $obj->risk_category  = $obj->risk_category !== null ? (int) $obj->risk_category : null;
        $obj->cotation       = $obj->cotation !== null ? (int) $obj->cotation : null;
        // The model keeps one kind of line break, see digiboard_risklibrary_save_and_propagate()
        $obj->risk_description = str_replace(["\r\n", "\r"], "\n", (string) $obj->risk_description);

        $links[(int) $obj->fk_risklibrary][(int) $obj->fk_element] = $obj;
    }
    $db->free($resql);

    return $links;
}

/**
 * Tell whether the risk of an application had its category or its description changed in its GP/UT since the last
 * report of the model: the next change of the model replaces them. Not while a change of the model is on its way.
 *
 * @param  stdClass $link  Application, from digiboard_risklibrary_fetch_links()
 * @param  stdClass $model Model, from digiboard_risklibrary_fetch_all()
 * @return bool            True when the risk differs from the model
 */
function digiboard_risklibrary_is_modified(stdClass $link, stdClass $model): bool
{
    if ($link->risk_ref === '' || $link->risk_category === null || $link->sync_status !== 0) {
        return false;
    }

    return $link->risk_category !== (int) $model->category || $link->risk_description !== str_replace(["\r\n", "\r"], "\n", (string) $model->description);
}

/**
 * Tell whether the risk of an application was reassessed in its GP/UT: its cotation is no longer the one of the model,
 * which is not on its way to it either
 *
 * @param  stdClass $link  Application, from digiboard_risklibrary_fetch_links()
 * @param  stdClass $model Model, from digiboard_risklibrary_fetch_all()
 * @return bool            True when the cotation of the risk differs from the model's
 */
function digiboard_risklibrary_is_reassessed(stdClass $link, stdClass $model): bool
{
    return $link->risk_ref !== '' && $link->cotation !== null && $link->cotation !== (int) $model->cotation && abs($link->sync_status) < DIGIBOARD_RISKLIBRARY_SYNC_ASSESS;
}

/**
 * Count the risks a change of their model still has to reach
 *
 * @param  array<int, stdClass> $modelLinks Applications of models, from digiboard_risklibrary_fetch_links()
 * @return array{waiting: int, failed: int} Risks to bring up to date, and those that could not be
 */
function digiboard_risklibrary_pending(array $modelLinks): array
{
    $counts = ['waiting' => 0, 'failed' => 0];
    foreach ($modelLinks as $link) {
        if ($link->applied && $link->sync_status !== 0) {
            $counts[$link->sync_status > 0 ? 'waiting' : 'failed']++;
        }
    }

    return $counts;
}

/**
 * Return the active GP/UT of the entities, in the order of their tree, the way the Digirisk tree shows them: an element
 * under a binned or archived element is left out
 *
 * @param  DoliDB                           $db        Database handler
 * @param  array<int>                       $entityIds Entities
 * @return array<int, array<int, stdClass>>            GP/UT (rowid, ref, label, element_type, depth), by entity then ID
 */
function digiboard_risklibrary_fetch_elements(DoliDB $db, array $entityIds): array
{
    $byParent = [];
    $elements = [];

    if (empty($entityIds)) {
        return [];
    }

    $sql  = 'SELECT rowid, ref, label, fk_parent, element_type, entity FROM ' . MAIN_DB_PREFIX . 'digiriskdolibarr_digiriskelement';
    $sql .= ' WHERE status = 1 AND entity IN (' . implode(',', array_map('intval', $entityIds)) . ')';
    $sql .= ' ORDER BY entity ASC, ranks ASC, ref ASC';

    $resql = $db->query($sql);
    if (!$resql) {
        dol_syslog(__FUNCTION__ . ': ' . $db->lasterror(), LOG_ERR);
        return [];
    }
    while ($obj = $db->fetch_object($resql)) {
        $obj->rowid  = (int) $obj->rowid;
        $obj->entity = (int) $obj->entity;

        $elements[$obj->rowid]                                = $obj;
        $byParent[$obj->entity][(int) $obj->fk_parent][] = $obj->rowid;
    }
    $db->free($resql);

    // Walk down from the roots of each entity, depth first, to keep the order of the tree
    $tree = [];
    foreach ($byParent as $entity => $children) {
        $stack = array_map(fn ($id) => [$id, 0], array_reverse($children[0] ?? []));
        while (!empty($stack)) {
            [$id, $depth] = array_pop($stack);
            if (isset($tree[$entity][$id])) {
                continue;
            }
            $elements[$id]->depth = $depth;
            $tree[$entity][$id]   = $elements[$id];
            foreach (array_reverse($children[$id] ?? []) as $childId) {
                $stack[] = [$childId, $depth + 1];
            }
        }
    }

    return $tree;
}

/**
 * Run a callback as if the session were in another entity: the numbering of the refs, the triggers and the agenda
 * events of the risks created or changed there then follow the entity of the GP/UT, not the one of the library
 *
 * @param  int      $entity   Entity to run in
 * @param  callable $callback Callback
 * @return mixed              What the callback returns
 */
function digiboard_risklibrary_in_entity(int $entity, callable $callback)
{
    global $conf;

    $currentEntity = $conf->entity;
    $conf->entity  = $entity;
    try {
        return $callback();
    } finally {
        $conf->entity = $currentEntity;
    }
}

/**
 * Value of a constant in an entity, its own or the global one: the session only loaded those of its entity
 *
 * @param  DoliDB $db     Database handler
 * @param  string $name   Name of the constant
 * @param  int    $entity Entity
 * @return string         Value, empty when not set
 */
function digiboard_risklibrary_entity_const(DoliDB $db, string $name, int $entity): string
{
    $sql  = 'SELECT value FROM ' . MAIN_DB_PREFIX . "const WHERE name = '" . $db->escape($name) . "'";
    $sql .= ' AND entity IN (0, ' . $entity . ') ORDER BY entity DESC';

    $resql = $db->query($sql);
    $obj   = $resql ? $db->fetch_object($resql) : null;

    return $obj ? (string) $obj->value : '';
}

/**
 * Numbering modules of the risks and of their assessments in an entity
 *
 * @param  DoliDB              $db     Database handler
 * @param  int                 $entity Entity
 * @return array{0: object, 1: object}  Numbering module of the risks, then of the assessments
 */
function digiboard_risklibrary_numbering(DoliDB $db, int $entity): array
{
    static $cache = [];

    if (!isset($cache[$entity])) {
        $riskAddon       = digiboard_risklibrary_entity_const($db, 'DIGIRISKDOLIBARR_RISK_ADDON', $entity) ?: getDolGlobalString('DIGIRISKDOLIBARR_RISK_ADDON', 'mod_risk_standard');
        $assessmentAddon = digiboard_risklibrary_entity_const($db, 'DIGIRISKDOLIBARR_RISKASSESSMENT_ADDON', $entity) ?: getDolGlobalString('DIGIRISKDOLIBARR_RISKASSESSMENT_ADDON', 'mod_riskassessment_standard');

        $cache[$entity] = saturne_require_objects_mod(['riskanalysis/risk' => $riskAddon, 'riskanalysis/riskassessment' => $assessmentAddon], 'digiriskdolibarr');
    }

    return $cache[$entity];
}

/**
 * Create or update a model of the library
 *
 * @param  DoliDB        $db       Database handler
 * @param  User          $user     User saving the model
 * @param  stdClass|null $previous Model to update, null to create one
 * @param  array{ref: string, label: string, category: int, description: string, cotation: int} $values Values of the model
 * @return int                     ID of the model, <= 0 on error
 */
function digiboard_risklibrary_save(DoliDB $db, User $user, ?stdClass $previous, array $values): int
{
    global $conf;

    if ($previous) {
        $sql  = 'UPDATE ' . MAIN_DB_PREFIX . 'digiboard_risklibrary SET';
        $sql .= " ref = '" . $db->escape($values['ref']) . "',";
        $sql .= " label = '" . $db->escape($values['label']) . "',";
        $sql .= ' category = ' . (int) $values['category'] . ',';
        $sql .= " description = '" . $db->escape($values['description']) . "',";
        $sql .= ' cotation = ' . (int) $values['cotation'] . ',';
        $sql .= ' fk_user_modif = ' . (int) $user->id;
        $sql .= ' WHERE rowid = ' . (int) $previous->rowid . ' AND entity = ' . (int) $conf->entity;

        return $db->query($sql) ? (int) $previous->rowid : -1;
    }

    $sql  = 'INSERT INTO ' . MAIN_DB_PREFIX . 'digiboard_risklibrary (entity, ref, date_creation, label, category, description, cotation, fk_user_creat)';
    $sql .= ' VALUES (' . (int) $conf->entity . ", '" . $db->escape($values['ref']) . "', '" . $db->idate(dol_now()) . "', '" . $db->escape($values['label']) . "', ";
    $sql .= (int) $values['category'] . ", '" . $db->escape($values['description']) . "', " . (int) $values['cotation'] . ', ' . (int) $user->id . ')';
    if (!$db->query($sql)) {
        return -1;
    }

    return (int) $db->last_insert_id(MAIN_DB_PREFIX . 'digiboard_risklibrary');
}

/**
 * Delete a model of the library with its applications and its action plan: the risks and the tasks created in the
 * GP/UT stay, as risks and tasks of their own that the library no longer updates
 *
 * @param  DoliDB $db      Database handler
 * @param  int    $modelId Model to delete
 * @return int             1 if OK, < 0 on error
 */
function digiboard_risklibrary_delete(DoliDB $db, int $modelId): int
{
    global $conf;

    $db->begin();

    $actionIds = 'SELECT rowid FROM ' . MAIN_DB_PREFIX . 'digiboard_risklibrary_action WHERE fk_risklibrary = ' . $modelId;
    $queries   = [
        'DELETE FROM ' . MAIN_DB_PREFIX . 'digiboard_risklibrary_task WHERE fk_action IN (' . $actionIds . ')',
        'DELETE FROM ' . MAIN_DB_PREFIX . 'digiboard_risklibrary_action WHERE fk_risklibrary = ' . $modelId . ' AND entity = ' . (int) $conf->entity,
        'DELETE FROM ' . MAIN_DB_PREFIX . 'digiboard_risklibrary_element WHERE fk_risklibrary = ' . $modelId . ' AND entity = ' . (int) $conf->entity,
        'DELETE FROM ' . MAIN_DB_PREFIX . 'digiboard_risklibrary WHERE rowid = ' . $modelId . ' AND entity = ' . (int) $conf->entity,
    ];
    foreach ($queries as $sql) {
        if (!$db->query($sql)) {
            $db->rollback();
            return -1;
        }
    }

    $db->commit();

    return 1;
}

/**
 * Save the action plan of a model: labels changed in place, actions added at the end; the actions emptied leave the plan
 * but stay known until their tasks are withdrawn from the risks, see digiboard_risklibrary_purge_actions()
 *
 * @param  DoliDB             $db        Database handler
 * @param  User               $user      User saving the model
 * @param  int                $modelId   Model
 * @param  array<int, stdClass> $actions Current actions of the model, from digiboard_risklibrary_fetch_actions()
 * @param  array<int, string> $labels    New label of each current action, by action ID; empty to remove the action
 * @param  array<string>      $newLabels Labels of the actions to add
 * @return int                           1 if the plan changed, 0 if it did not, < 0 on error
 */
function digiboard_risklibrary_save_actions(DoliDB $db, User $user, int $modelId, array $actions, array $labels, array $newLabels): int
{
    global $conf;

    $changed  = 0;
    $position = 0;
    foreach ($actions as $actionId => $action) {
        // The label fits its column, a long cell of an imported file included
        $label = dol_trunc(trim((string) ($labels[$actionId] ?? $action->label)), 255, 'right', 'UTF-8', 1);
        if ($label === '') {
            if (!$db->query('UPDATE ' . MAIN_DB_PREFIX . 'digiboard_risklibrary_action SET removed = 1, fk_user_modif = ' . (int) $user->id . ' WHERE rowid = ' . (int) $actionId)) {
                return -1;
            }
            $changed = 1;
            continue;
        }
        $position = max($position, (int) $action->position);
        if ($label !== $action->label) {
            $sql = 'UPDATE ' . MAIN_DB_PREFIX . "digiboard_risklibrary_action SET label = '" . $db->escape($label) . "', fk_user_modif = " . (int) $user->id . ' WHERE rowid = ' . (int) $actionId;
            if (!$db->query($sql)) {
                return -1;
            }
            $changed = 1;
        }
    }

    foreach ($newLabels as $label) {
        $label = dol_trunc(trim((string) $label), 255, 'right', 'UTF-8', 1);
        if ($label === '') {
            continue;
        }
        $position++;
        $sql  = 'INSERT INTO ' . MAIN_DB_PREFIX . 'digiboard_risklibrary_action (entity, date_creation, fk_risklibrary, label, position, fk_user_creat)';
        $sql .= ' VALUES (' . (int) $conf->entity . ", '" . $db->idate(dol_now()) . "', " . $modelId . ", '" . $db->escape($label) . "', " . $position . ', ' . (int) $user->id . ')';
        if (!$db->query($sql)) {
            return -1;
        }
        $changed = 1;
    }

    return $changed;
}

/**
 * Numbering module of the tasks in an entity
 *
 * @param  DoliDB $db     Database handler
 * @param  int    $entity Entity
 * @return object         Numbering module of the tasks
 */
function digiboard_risklibrary_task_numbering(DoliDB $db, int $entity): object
{
    static $cache = [];

    if (!isset($cache[$entity])) {
        $addon = digiboard_risklibrary_entity_const($db, 'PROJECT_TASK_ADDON', $entity) ?: getDolGlobalString('PROJECT_TASK_ADDON', 'mod_task_simple');
        $addon = preg_replace('/[^a-z0-9_]/i', '', $addon);
        require_once DOL_DOCUMENT_ROOT . '/core/modules/project/task/' . $addon . '.php';

        $cache[$entity] = new $addon();
    }

    return $cache[$entity];
}

/**
 * Bring the tasks of a risk in line with the action plan of its model: a task for each action, created if missing,
 * renamed with its action; the task of an action removed goes if nobody worked on it yet, otherwise it stays as a task
 * of the GP/UT. The progress of each task stays the GP/UT's own.
 *
 * @param  DoliDB     $db        Database handler
 * @param  User       $user      User applying the library
 * @param  stdClass   $model     Model, with its actions and the IDs of the actions removed (removed_actions)
 * @param  Risk       $risk      Risk of the GP/UT, the session already in its entity
 * @return int                   Number of tasks created, renamed or removed, < 0 on error
 */
function digiboard_risklibrary_sync_tasks(DoliDB $db, User $user, stdClass $model, Risk $risk): int
{
    global $conf, $langs;

    require_once DOL_DOCUMENT_ROOT . '/projet/class/task.class.php';

    $changed = 0;
    $links   = [];

    $sql  = 'SELECT l.rowid, l.fk_action, l.fk_task, t.rowid AS task_id, t.label FROM ' . MAIN_DB_PREFIX . 'digiboard_risklibrary_task l';
    $sql .= ' LEFT JOIN ' . MAIN_DB_PREFIX . 'projet_task t ON t.rowid = l.fk_task';
    $sql .= ' WHERE l.fk_risk = ' . (int) $risk->id;
    $resql = $db->query($sql);
    if (!$resql) {
        return -1;
    }
    while ($obj = $db->fetch_object($resql)) {
        $links[(int) $obj->fk_action] = $obj;
    }
    $db->free($resql);

    foreach ($model->actions ?? [] as $actionId => $action) {
        $link = $links[$actionId] ?? null;
        if ($link && $link->task_id) {
            if ((string) $link->label !== (string) $action->label) {
                $task = new Task($db);
                if ($task->fetch((int) $link->task_id) <= 0) {
                    return -1;
                }
                $task->label = (string) $action->label;
                if ($task->update($user) <= 0) {
                    setEventMessages($task->error, $task->errors, 'errors');
                    return -1;
                }
                $changed++;
            }
            continue;
        }

        // A task for the action, in the DU project of the risk, tied to the risk the way Digirisk ties its tasks
        $task                                   = new Task($db);
        $task->entity                           = (int) $risk->entity;
        $task->ref                              = digiboard_risklibrary_task_numbering($db, (int) $risk->entity)->getNextValue(null, $task);
        $task->label                            = (string) $action->label;
        $task->description                      = $langs->transnoentities('RiskLibrarySharedTaskDescription', $model->ref . ' - ' . $model->label);
        $task->fk_project                       = (int) $risk->fk_projet;
        $task->fk_task_parent                   = 0;
        $task->date_start                       = dol_now();
        $task->array_options['options_fk_risk'] = (int) $risk->id;
        $taskId = $task->create($user);
        if ($taskId <= 0) {
            setEventMessages($task->error, $task->errors, 'errors');
            return -1;
        }

        $sql = $link
            ? 'UPDATE ' . MAIN_DB_PREFIX . 'digiboard_risklibrary_task SET fk_task = ' . (int) $taskId . ' WHERE rowid = ' . (int) $link->rowid
            : 'INSERT INTO ' . MAIN_DB_PREFIX . 'digiboard_risklibrary_task (entity, date_creation, fk_action, fk_risk, fk_task) VALUES (' . (int) $conf->entity . ", '" . $db->idate(dol_now()) . "', " . (int) $actionId . ', ' . (int) $risk->id . ', ' . (int) $taskId . ')';
        if (!$db->query($sql)) {
            return -1;
        }
        $changed++;
    }

    // Actions removed from the model: their task goes only if nothing was done on it
    foreach ($model->removed_actions ?? [] as $actionId) {
        $link = $links[$actionId] ?? null;
        if (!$link) {
            continue;
        }
        if ($link->task_id) {
            $task = new Task($db);
            if ($task->fetch((int) $link->task_id) > 0 && empty($task->progress) && (int) $task->hasTimeSpent() === 0) {
                if ($task->delete($user) <= 0) {
                    setEventMessages($task->error, $task->errors, 'errors');
                    return -1;
                }
            }
        }
        if (!$db->query('DELETE FROM ' . MAIN_DB_PREFIX . 'digiboard_risklibrary_task WHERE rowid = ' . (int) $link->rowid)) {
            return -1;
        }
        $changed++;
    }

    return $changed;
}

/**
 * Give a risk a new current assessment at the cotation of the model: the former ones stay in its history
 *
 * @param  DoliDB   $db       Database handler
 * @param  User     $user     User applying the library
 * @param  stdClass $model    Model, from digiboard_risklibrary_fetch_all()
 * @param  Risk     $risk     Risk of the GP/UT, already in its entity
 * @param  string   $comment  Translation key of the comment of the assessment
 * @return int                ID of the assessment, <= 0 on error
 */
function digiboard_risklibrary_assess(DoliDB $db, User $user, stdClass $model, Risk $risk, string $comment): int
{
    global $langs;

    [, $refEvaluationMod] = digiboard_risklibrary_numbering($db, (int) $risk->entity);

    $assessment                      = new RiskAssessment($db);
    $assessment->entity              = (int) $risk->entity;
    $assessment->ref                 = $refEvaluationMod->getNextValue($assessment);
    $assessment->fk_risk             = (int) $risk->id;
    $assessment->cotation            = (int) $model->cotation;
    // The standard method only knows its own cotations: Digirisk shows any other one as 0
    $assessment->method              = isset(digiboard_risklibrary_cotations()[$assessment->cotation]) ? 'standard' : 'advanced';
    $assessment->status              = 1;
    $assessment->comment             = $langs->transnoentities($comment, $model->ref . ' - ' . $model->label);
    $assessment->date_riskassessment = dol_now();

    $result = $assessment->create($user);
    if ($result <= 0) {
        setEventMessages($assessment->error, $assessment->errors, 'errors');
    }

    return $result;
}

/**
 * Report the model on a risk created from it: category, description and action plan, and a new assessment when asked
 *
 * @param  DoliDB   $db      Database handler
 * @param  User     $user    User applying the library
 * @param  stdClass $model   Model, from digiboard_risklibrary_fetch_all()
 * @param  Risk     $risk    Risk of the GP/UT
 * @param  string   $comment Translation key of the comment of a new assessment at the cotation of the model, empty for none
 * @return int               1 if the risk changed, 0 if it was up to date, < 0 on error
 */
function digiboard_risklibrary_sync_risk(DoliDB $db, User $user, stdClass $model, Risk $risk, string $comment): int
{
    return digiboard_risklibrary_in_entity((int) $risk->entity, function () use ($db, $user, $model, $risk, $comment) {
        $changed = 0;

        if ((int) $risk->category !== (int) $model->category || (string) $risk->description !== (string) $model->description) {
            $risk->category    = (int) $model->category;
            $risk->description = (string) $model->description;
            if ($risk->update($user) <= 0) {
                setEventMessages($risk->error, $risk->errors, 'errors');
                return -1;
            }
            $changed = 1;
        }

        if ($comment !== '') {
            if (digiboard_risklibrary_assess($db, $user, $model, $risk, $comment) <= 0) {
                return -1;
            }
            $changed = 1;
        }

        $tasks = digiboard_risklibrary_sync_tasks($db, $user, $model, $risk);
        if ($tasks < 0) {
            return -1;
        }

        return ($changed || $tasks > 0) ? 1 : 0;
    });
}

/**
 * Apply a model to a GP/UT of any entity
 *
 * The GP/UT gets a risk of its own entity, created from the model with a first assessment at its cotation; one it had
 * before, withdrawn since, is restored and brought up to date instead, without a duplicate.
 *
 * @param  DoliDB        $db        Database handler
 * @param  User          $user      User applying the library
 * @param  stdClass      $model     Model, from digiboard_risklibrary_fetch_all()
 * @param  int           $entity    Entity of the GP/UT
 * @param  int           $elementId GP/UT
 * @param  stdClass|null $link      Former application of the model to the GP/UT, from digiboard_risklibrary_fetch_links()
 * @return int                      1 if OK, < 0 on error with the error in the messages
 */
function digiboard_risklibrary_apply(DoliDB $db, User $user, stdClass $model, int $entity, int $elementId, ?stdClass $link): int
{
    global $conf, $langs;

    dol_include_once('/digiriskdolibarr/class/riskanalysis/risk.class.php');
    dol_include_once('/digiriskdolibarr/class/riskanalysis/riskassessment.class.php');

    $risk = new Risk($db);
    if ($link && $link->fk_risk > 0 && $risk->fetch($link->fk_risk) <= 0) {
        $risk = new Risk($db);
    }

    $db->begin();

    if ($risk->id > 0) {
        // Withdrawn before: the same risk comes back, with what the model became meanwhile
        $result = digiboard_risklibrary_in_entity((int) $risk->entity, function () use ($user, $risk) {
            return $risk->status == Risk::STATUS_ARCHIVED ? $risk->setUnarchived($user) : 1;
        });
        if ($result < 0 || digiboard_risklibrary_sync_risk($db, $user, $model, $risk, '') < 0) {
            setEventMessages($risk->error, $risk->errors, 'errors');
            $db->rollback();
            return -1;
        }
    } else {
        $projectId = (int) digiboard_risklibrary_entity_const($db, 'DIGIRISKDOLIBARR_DU_PROJECT', $entity);
        if ($projectId <= 0) {
            setEventMessages($langs->trans('RiskLibrarySharedNoDUProject', $entity), null, 'errors');
            $db->rollback();
            return -1;
        }

        $result = digiboard_risklibrary_in_entity($entity, function () use ($db, $user, $model, $entity, $elementId, $projectId, &$risk) {
            [$refRiskMod] = digiboard_risklibrary_numbering($db, $entity);

            $risk->entity      = $entity;
            $risk->ref         = $refRiskMod->getNextValue($risk);
            $risk->fk_element  = $elementId;
            $risk->fk_projet   = $projectId;
            $risk->category    = (int) $model->category;
            $risk->description = (string) $model->description;
            $risk->type        = 'risk';
            $risk->status      = Risk::STATUS_VALIDATED;
            if ($risk->create($user) <= 0) {
                setEventMessages($risk->error, $risk->errors, 'errors');
                return -1;
            }

            if (digiboard_risklibrary_assess($db, $user, $model, $risk, 'RiskLibrarySharedAssessmentCreated') <= 0) {
                return -1;
            }

            // Its action plan: a task for each action of the model
            return digiboard_risklibrary_sync_tasks($db, $user, $model, $risk) < 0 ? -1 : 1;
        });
        if ($result <= 0) {
            $db->rollback();
            return -1;
        }
    }

    if ($link) {
        $sql  = 'UPDATE ' . MAIN_DB_PREFIX . 'digiboard_risklibrary_element SET applied = 1, sync_status = 0, fk_risk = ' . (int) $risk->id . ',';
        $sql .= " date_sync = '" . $db->idate(dol_now()) . "', fk_user_modif = " . (int) $user->id . ' WHERE rowid = ' . (int) $link->rowid;
    } else {
        $sql  = 'INSERT INTO ' . MAIN_DB_PREFIX . 'digiboard_risklibrary_element (entity, date_creation, fk_risklibrary, element_entity, fk_element, fk_risk, applied, date_sync, fk_user_creat)';
        $sql .= ' VALUES (' . (int) $conf->entity . ", '" . $db->idate(dol_now()) . "', " . (int) $model->rowid . ', ' . $entity . ', ' . $elementId . ', ' . (int) $risk->id . ", 1, '" . $db->idate(dol_now()) . "', " . (int) $user->id . ')';
    }
    if (!$db->query($sql)) {
        setEventMessages($db->lasterror(), null, 'errors');
        $db->rollback();
        return -1;
    }

    $db->commit();

    return 1;
}

/**
 * Withdraw a model from a GP/UT: its risk is archived, with its assessments and its tasks, and kept to be restored
 *
 * @param  DoliDB   $db   Database handler
 * @param  User     $user User applying the library
 * @param  stdClass $link Application of the model to the GP/UT, from digiboard_risklibrary_fetch_links()
 * @return int            1 if OK, < 0 on error with the error in the messages
 */
function digiboard_risklibrary_withdraw(DoliDB $db, User $user, stdClass $link): int
{
    dol_include_once('/digiriskdolibarr/class/riskanalysis/risk.class.php');

    $db->begin();

    $risk = new Risk($db);
    if ($link->fk_risk > 0 && $risk->fetch($link->fk_risk) > 0 && $risk->status != Risk::STATUS_ARCHIVED) {
        $result = digiboard_risklibrary_in_entity((int) $risk->entity, function () use ($user, $risk) {
            return $risk->setArchived($user);
        });
        if ($result <= 0) {
            setEventMessages($risk->error, $risk->errors, 'errors');
            $db->rollback();
            return -1;
        }
    }

    $sql = 'UPDATE ' . MAIN_DB_PREFIX . 'digiboard_risklibrary_element SET applied = 0, sync_status = 0, fk_user_modif = ' . (int) $user->id . ' WHERE rowid = ' . (int) $link->rowid;
    if (!$db->query($sql)) {
        $db->rollback();
        return -1;
    }

    $db->commit();

    return 1;
}

/**
 * Set risks aside for digiboard_risklibrary_sync(), which brings them what their model became
 *
 * @param  DoliDB     $db      Database handler
 * @param  array<int> $linkIds Applications of the model to the GP/UT of these risks
 * @param  int        $status  What to bring, DIGIBOARD_RISKLIBRARY_SYNC_*; what a former change still had to bring stays
 * @return int                 1 if OK, < 0 on error
 */
function digiboard_risklibrary_mark(DoliDB $db, array $linkIds, int $status): int
{
    if (empty($linkIds)) {
        return 1;
    }

    $sql  = 'UPDATE ' . MAIN_DB_PREFIX . 'digiboard_risklibrary_element SET sync_status = GREATEST(ABS(sync_status), ' . $status . ')';
    $sql .= ' WHERE rowid IN (' . implode(',', array_map('intval', $linkIds)) . ')';

    return $db->query($sql) ? 1 : -1;
}

/**
 * Set aside the risks a change of their model must reach
 *
 * Category, description and action plan go to every risk. A new cotation goes only to the risks still at the former
 * cotation of the model: a risk reassessed in its GP/UT keeps its own, the assessment of the real exposure of the GP/UT.
 *
 * @param  DoliDB   $db               Database handler
 * @param  stdClass $model            Model, as saved
 * @param  int|null $previousCotation Former cotation of the model when it changed, null when it did not
 * @return array{pending: int, kept: int}|null Risks to bring up to date, risks reassessed on site that keep their cotation;
 *                                             null on error
 */
function digiboard_risklibrary_mark_change(DoliDB $db, stdClass $model, ?int $previousCotation): ?array
{
    $counts  = ['pending' => 0, 'kept' => 0];
    $linkIds = [DIGIBOARD_RISKLIBRARY_SYNC_REPORT => [], DIGIBOARD_RISKLIBRARY_SYNC_ASSESS => []];

    foreach (digiboard_risklibrary_fetch_links($db, (int) $model->rowid)[(int) $model->rowid] ?? [] as $link) {
        if (!$link->applied || $link->risk_ref === '') {
            continue;
        }

        $status = DIGIBOARD_RISKLIBRARY_SYNC_REPORT;
        if ($previousCotation !== null) {
            // A risk still waiting for an assessment since an older change is at an older cotation of the model
            if ($link->cotation === null || $link->cotation === $previousCotation || abs($link->sync_status) >= DIGIBOARD_RISKLIBRARY_SYNC_ASSESS) {
                $status = DIGIBOARD_RISKLIBRARY_SYNC_ASSESS;
            } elseif ($link->cotation !== (int) $model->cotation) {
                $counts['kept']++;
            }
        }
        $linkIds[$status][] = $link->rowid;
        $counts['pending']++;
    }

    foreach ($linkIds as $status => $ids) {
        if (digiboard_risklibrary_mark($db, $ids, $status) < 0) {
            return null;
        }
    }

    return $counts;
}

/**
 * Set aside the risks reassessed in their GP/UT, to be brought back to the cotation of the model: each then gets a new
 * assessment at the cotation of the model, its own staying in the history
 *
 * @param  DoliDB   $db    Database handler
 * @param  stdClass $model Model, from digiboard_risklibrary_fetch_all()
 * @return int             1 if OK, < 0 on error
 */
function digiboard_risklibrary_mark_reset(DoliDB $db, stdClass $model): int
{
    $linkIds = [];
    foreach (digiboard_risklibrary_fetch_links($db, (int) $model->rowid)[(int) $model->rowid] ?? [] as $link) {
        if ($link->applied && digiboard_risklibrary_is_reassessed($link, $model)) {
            $linkIds[] = $link->rowid;
        }
    }

    return digiboard_risklibrary_mark($db, $linkIds, DIGIBOARD_RISKLIBRARY_SYNC_RESET);
}

/**
 * Bring a risk what its model became, as set aside in sync_status
 *
 * @param  DoliDB   $db    Database handler
 * @param  User     $user  User changing the model
 * @param  stdClass $model Model, with the IDs of the actions removed (removed_actions)
 * @param  stdClass $link  Application of the model, from digiboard_risklibrary_fetch_links()
 * @return int             1 if the risk changed, 0 if it was up to date, < 0 on error
 */
function digiboard_risklibrary_sync_link(DoliDB $db, User $user, stdClass $model, stdClass $link): int
{
    $db->begin();

    // Taken by one request only, should two of them bring the same risks up to date
    $resql = $db->query('UPDATE ' . MAIN_DB_PREFIX . "digiboard_risklibrary_element SET sync_status = 0, date_sync = '" . $db->idate(dol_now()) . "' WHERE rowid = " . (int) $link->rowid . ' AND sync_status > 0');
    if (!$resql || $db->affected_rows($resql) <= 0) {
        $db->commit();
        return $resql ? 0 : -1;
    }

    // A risk deleted or archived in its GP/UT since takes nothing anymore
    $result = 0;
    $risk   = new Risk($db);
    if ($risk->fetch($link->fk_risk) > 0 && $risk->status != Risk::STATUS_ARCHIVED) {
        $comment = '';
        if ($link->sync_status >= DIGIBOARD_RISKLIBRARY_SYNC_ASSESS && $link->cotation !== (int) $model->cotation) {
            $comment = $link->sync_status === DIGIBOARD_RISKLIBRARY_SYNC_RESET ? 'RiskLibrarySharedAssessmentReset' : 'RiskLibrarySharedAssessmentUpdated';
        }
        $result = digiboard_risklibrary_sync_risk($db, $user, $model, $risk, $comment);
    }

    if ($result < 0) {
        // Kept aside, to be tried again on demand
        $db->rollback();
        $db->query('UPDATE ' . MAIN_DB_PREFIX . 'digiboard_risklibrary_element SET sync_status = -ABS(sync_status) WHERE rowid = ' . (int) $link->rowid);
        return -1;
    }

    $db->commit();

    return $result;
}

/**
 * Bring up to date the risks a change of their model set aside, until the time is up: one at least, the next call goes on
 * with the others
 *
 * @param  DoliDB               $db       Database handler
 * @param  User                 $user     User changing the models
 * @param  array<int, stdClass> $models   Models whose risks to bring up to date, by ID
 * @param  float                $deadline Time to stop at, as microtime(true) gives it
 * @return array{done: int, updated: int, errors: int, left: int} Risks looked at, changed, in error, left to the next call
 */
function digiboard_risklibrary_sync(DoliDB $db, User $user, array $models, float $deadline): array
{
    dol_include_once('/digiriskdolibarr/class/riskanalysis/risk.class.php');
    dol_include_once('/digiriskdolibarr/class/riskanalysis/riskassessment.class.php');

    $counts  = ['done' => 0, 'updated' => 0, 'errors' => 0, 'left' => 0];
    $removed = digiboard_risklibrary_fetch_actions($db, true);

    foreach (digiboard_risklibrary_fetch_links($db, count($models) === 1 ? (int) key($models) : 0) as $modelId => $modelLinks) {
        if (!isset($models[$modelId])) {
            continue;
        }

        $model                  = $models[$modelId];
        $model->removed_actions = array_keys($removed[$modelId] ?? []);

        $left = 0;
        foreach ($modelLinks as $link) {
            if (!$link->applied || $link->sync_status <= 0) {
                continue;
            }
            if ($counts['done'] > 0 && microtime(true) >= $deadline) {
                $left++;
                continue;
            }

            $result = digiboard_risklibrary_sync_link($db, $user, $model, $link);
            $counts['done']++;
            $counts[$result < 0 ? 'errors' : 'updated'] += abs($result);
        }

        if ($left === 0) {
            digiboard_risklibrary_purge_actions($db, (int) $modelId);
        }
        $counts['left'] += $left;
    }

    return $counts;
}

/**
 * Try again the risks that could not be brought up to date
 *
 * @param  DoliDB     $db       Database handler
 * @param  array<int> $modelIds Models
 * @return void
 */
function digiboard_risklibrary_retry(DoliDB $db, array $modelIds): void
{
    if (!empty($modelIds)) {
        $db->query('UPDATE ' . MAIN_DB_PREFIX . 'digiboard_risklibrary_element SET sync_status = -sync_status WHERE sync_status < 0 AND fk_risklibrary IN (' . implode(',', array_map('intval', $modelIds)) . ')');
    }
}

/**
 * Forget the actions removed from a model, once their tasks are withdrawn from all its risks
 *
 * @param  DoliDB $db      Database handler
 * @param  int    $modelId Model
 * @return void
 */
function digiboard_risklibrary_purge_actions(DoliDB $db, int $modelId): void
{
    $resql = $db->query('SELECT rowid FROM ' . MAIN_DB_PREFIX . 'digiboard_risklibrary_element WHERE fk_risklibrary = ' . $modelId . ' AND applied = 1 AND sync_status <> 0');
    if (!$resql || $db->num_rows($resql) > 0) {
        return;
    }

    $db->query('DELETE FROM ' . MAIN_DB_PREFIX . 'digiboard_risklibrary_task WHERE fk_action IN (SELECT rowid FROM ' . MAIN_DB_PREFIX . 'digiboard_risklibrary_action WHERE fk_risklibrary = ' . $modelId . ' AND removed = 1)');
    $db->query('DELETE FROM ' . MAIN_DB_PREFIX . 'digiboard_risklibrary_action WHERE fk_risklibrary = ' . $modelId . ' AND removed = 1');
}

/**
 * Save a model with its action plan and set aside the risks created from it, for digiboard_risklibrary_sync() to bring
 * them its change
 *
 * @param  DoliDB             $db           Database handler
 * @param  User               $user         User saving the model
 * @param  stdClass|null      $previous     Model to update, null to create one
 * @param  array{ref: string, label: string, category: int, description: string, cotation: int} $values Values of the model
 * @param  array<int, string> $actionLabels New label of each current action, by action ID; empty to remove the action
 * @param  array<string>      $newActions   Labels of the actions to add
 * @return array{id: int, pending: int, kept: int, locked: int} ID of the model (<= 0 on error), risks to bring up to date,
 *                                                                risks reassessed on site that keep their cotation,
 *                                                                entities out of the rights of the user that kept the
 *                                                                model from being changed
 */
function digiboard_risklibrary_save_and_propagate(DoliDB $db, User $user, ?stdClass $previous, array $values, array $actionLabels = [], array $newActions = []): array
{
    $failed = ['id' => -1, 'pending' => 0, 'kept' => 0, 'locked' => 0];

    // A browser posts a textarea with CRLF and a CSV may carry them: one kind of line break, or a model saved as it
    // was would look changed and rewrite all its risks
    $values['description'] = str_replace(["\r\n", "\r"], "\n", $values['description']);

    $db->begin();
    $modelId = digiboard_risklibrary_save($db, $user, $previous, $values);
    $plan    = $modelId > 0 ? digiboard_risklibrary_save_actions($db, $user, $modelId, $previous ? $previous->actions : [], $actionLabels, $newActions) : -1;
    if ($plan < 0) {
        $db->rollback();
        return $failed;
    }

    $withCotation = $previous && (int) $values['cotation'] !== (int) $previous->cotation;
    $changed      = $withCotation || $plan > 0 || ($previous && ((int) $values['category'] !== (int) $previous->category || (string) $values['description'] !== (string) $previous->description));
    if (!$previous || !$changed) {
        $db->commit();
        return ['id' => $modelId] + $failed;
    }

    // The change goes to the risks of every entity: refused as a whole when some are out of the rights of the user, a
    // model changed here and not there would be two models
    $links  = digiboard_risklibrary_fetch_links($db, $modelId)[$modelId] ?? [];
    $locked = count(digiboard_risklibrary_locking_entities($links, digiboard_risklibrary_entities_by_right($db, $user, 'write')['denied']));
    $marked = $locked > 0 ? null : digiboard_risklibrary_mark_change($db, digiboard_risklibrary_fetch_all($db)[$modelId], $withCotation ? (int) $previous->cotation : null);
    if ($marked === null) {
        $db->rollback();
        return ['locked' => $locked] + $failed;
    }
    $db->commit();

    // Applied nowhere: nothing to withdraw the actions removed from
    digiboard_risklibrary_purge_actions($db, $modelId);

    return ['id' => $modelId, 'pending' => $marked['pending'], 'kept' => $marked['kept'], 'locked' => 0];
}

/**
 * Answer a request of a change sent in batches, and stop
 *
 * @param  DoliDB               $db   Database handler
 * @param  array<string, mixed> $data Progress (total, left), then what the next request must post (next) or the page to
 *                                    go to once all is done (url)
 * @return void
 */
function digiboard_risklibrary_answer(DoliDB $db, array $data): void
{
    header('Content-Type: application/json');
    print json_encode($data);
    $db->close();
    exit;
}

/**
 * Counts of a change sent in batches, those of the requests before this one included
 *
 * @param  array<string, int> $counts Counts of this request
 * @return array<string, int>         Counts since the first request
 */
function digiboard_risklibrary_add_counts(array $counts): array
{
    foreach (GETPOST('counts', 'array:int') as $name => $count) {
        if (isset($counts[$name])) {
            $counts[$name] += (int) $count;
        }
    }

    return $counts;
}

/**
 * Bring up to date the risks that wait for a change of their model, as one of the requests of a change sent in batches
 *
 * @param  DoliDB                $db      Database handler
 * @param  User                  $user    User changing the models
 * @param  array<int, stdClass>  $models  Models whose risks to bring up to date, by ID
 * @param  array<string, string> $params  Parameters the next request must carry
 * @param  string                $backUrl Page to go to once all is done
 * @return void
 */
function digiboard_risklibrary_answer_sync(DoliDB $db, User $user, array $models, array $params, string $backUrl): void
{
    global $langs;

    if (GETPOSTINT('retry') > 0) {
        digiboard_risklibrary_retry($db, array_keys($models));
    }

    $report = digiboard_risklibrary_sync($db, $user, $models, microtime(true) + DIGIBOARD_RISKLIBRARY_BATCH_SECONDS);
    $counts = digiboard_risklibrary_add_counts(['updated' => $report['updated'], 'errors' => $report['errors']]);
    $total  = GETPOSTINT('total') ?: $report['done'] + $report['left'];

    if ($report['left'] > 0) {
        $next = ['action' => 'syncRisks', 'batch' => 1, 'total' => $total, 'counts' => $counts, 'token' => newToken()];
        digiboard_risklibrary_answer($db, ['total' => $total, 'left' => $report['left'], 'next' => http_build_query($next + $params)]);
    }

    setEventMessages($langs->trans('RiskLibrarySharedPropagated', $counts['updated']), null);
    if ($counts['errors'] > 0) {
        setEventMessages($langs->trans('RiskLibrarySharedPropagateErrors', $counts['errors']), null, 'warnings');
    }
    digiboard_risklibrary_answer($db, ['total' => $total, 'left' => 0, 'url' => $backUrl]);
}

/**
 * Progress of a change sent in batches, shown by digiboard_risklibrary_batch_script()
 *
 * @return string HTML of the progress
 */
function digiboard_risklibrary_progress(): string
{
    global $langs;

    $out  = '<div class="digiboard-risklibrary-progress" hidden data-progress="' . dol_escape_htmltag($langs->transnoentities('RiskLibrarySharedProgress', '%s', '%s')) . '"';
    $out .= ' data-interrupted="' . dol_escape_htmltag($langs->transnoentities('RiskLibrarySharedInterrupted', '%s', '%s')) . '">';
    $out .= '<progress></progress><span>' . $langs->trans('RiskLibrarySharedProgressStart') . '</span>';
    $out .= '<button type="button" class="notion-action-btn" hidden><i class="fas fa-redo"></i> ' . $langs->trans('RiskLibrarySharedResume') . '</button>';
    $out .= '</div>';

    return $out;
}

/**
 * Band telling how many risks wait for a change of their model, with the button that brings them up to date and the
 * progress of it; it starts by itself when the page comes after the change (sync in its address)
 *
 * @param  array{waiting: int, failed: int} $pending Risks waiting, from digiboard_risklibrary_pending()
 * @param  string                           $pageUrl Page
 * @param  array<string, string>            $params  Parameters the requests must carry
 * @param  bool                             $allowed The user may bring these risks up to date
 * @return string                                    HTML of the band, empty when no risk waits
 */
function digiboard_risklibrary_sync_band(array $pending, string $pageUrl, array $params, bool $allowed): string
{
    global $langs;

    $total = $pending['waiting'] + $pending['failed'];
    if ($total === 0) {
        return '';
    }

    $out  = '<form method="POST" action="' . $pageUrl . '" class="digiboard-risklibrary-sync"' . ($allowed && $pending['waiting'] > 0 && GETPOSTINT('sync') > 0 ? ' data-auto="1"' : '') . '>';
    $out .= '<input type="hidden" name="token" value="' . newToken() . '">';
    $out .= '<input type="hidden" name="action" value="syncRisks">';
    foreach ($params as $name => $value) {
        $out .= '<input type="hidden" name="' . $name . '" value="' . dol_escape_htmltag($value) . '">';
    }
    $out .= '<i class="fas fa-sync-alt"></i>';
    $out .= '<span class="digiboard-risklibrary-sync-text">' . ($pending['failed'] > 0 ? $langs->trans('RiskLibrarySharedPendingFailed', $total, $pending['failed']) : $langs->trans('RiskLibrarySharedPending', $total)) . '</span>';
    if ($allowed) {
        $out .= '<button type="submit" class="notion-action-btn is-primary">' . $langs->trans('RiskLibrarySharedPendingRun') . '</button>';
    }
    $out .= digiboard_risklibrary_progress();
    $out .= '</form>';

    return $out;
}

/**
 * Script sending a change in batches: digiboardBatch() posts a body, then what each answer asks for, until the answer
 * gives a page to go to. It also drives the band of digiboard_risklibrary_sync_band().
 *
 * @param  string $pageUrl Address of the page, read again for a fresh token when a request fails
 * @return string          HTML of the script
 */
function digiboard_risklibrary_batch_script(string $pageUrl): string
{
    return '<script nonce="' . getNonce() . '">
window.digiboardBatch = function (progress, url, body) {
    var bar = progress.querySelector("progress"), text = progress.querySelector("span"), resume = progress.querySelector("button");
    var done = 0, total = 0, retried = false;
    var show = function (message) {
        text.textContent = progress.dataset[message].replace("%s", done).replace("%s", total);
    };
    var warn = function (event) {
        event.preventDefault();
        event.returnValue = "";
    };
    var interrupt = function (body) {
        progress.classList.add("is-interrupted");
        show("interrupted");
        resume.hidden  = false;
        resume.onclick = function () {
            retry(body);
        };
    };
    // The token may have changed since, in another tab: the page gives the current one
    var retry = function (body) {
        fetch("' . dol_escape_js($pageUrl) . '", {credentials: "same-origin"}).then(function (response) {
            return response.text();
        }).then(function (html) {
            var meta = new DOMParser().parseFromString(html, "text/html").querySelector("meta[name=anti-csrf-newtoken]");
            if (!meta) {
                throw new Error("token");
            }
            body.set("token", meta.content);
            send(body);
        }).catch(function () {
            interrupt(body);
        });
    };
    var send = function (body) {
        progress.classList.remove("is-interrupted");
        resume.hidden = true;
        fetch(url, {method: "POST", body: body, credentials: "same-origin"}).then(function (response) {
            if (!response.ok) {
                throw new Error(response.status);
            }
            return response.json();
        }).then(function (answer) {
            retried   = false;
            total     = answer.total;
            done      = total - answer.left;
            bar.max   = Math.max(total, 1);
            bar.value = total > 0 ? done : 1;
            show("progress");
            if (answer.next) {
                send(new URLSearchParams(answer.next));
                return;
            }
            window.removeEventListener("beforeunload", warn);
            var target = new URL(answer.url, window.location.href);
            if (target.pathname + target.search === window.location.pathname + window.location.search) {
                window.location.reload();
            } else {
                window.location.replace(target.href);
            }
        }).catch(function () {
            if (retried) {
                interrupt(body);
            } else {
                retried = true;
                retry(body);
            }
        });
    };
    progress.hidden = false;
    window.addEventListener("beforeunload", warn);
    send(body);
};
document.querySelectorAll("form.digiboard-risklibrary-sync").forEach(function (form) {
    var start = function (again) {
        var body = new URLSearchParams(new FormData(form));
        body.set("batch", "1");
        if (again) {
            body.set("retry", "1");
        }
        form.classList.add("is-running");
        window.digiboardBatch(form.querySelector(".digiboard-risklibrary-progress"), form.getAttribute("action"), body);
    };
    form.addEventListener("submit", function (event) {
        event.preventDefault();
        start(true);
    });
    if (form.dataset.auto) {
        start(false);
    }
});
</script>';
}

/**
 * Check the values of a model before saving it
 *
 * @param  array<int, stdClass>             $models     Models of the library, to keep the codes unique
 * @param  array<int, array<string, mixed>> $categories Danger categories
 * @param  int                              $modelId    Model being updated, 0 for a new one
 * @param  array{ref: string, label: string, category: int, description: string, cotation: int} $values Values of the model
 * @return array<string>                                Errors, translated
 */
function digiboard_risklibrary_check(array $models, array $categories, int $modelId, array $values): array
{
    global $langs;

    $errors = [];
    if ($values['ref'] === '') {
        $errors[] = $langs->trans('ErrorFieldRequired', $langs->transnoentities('RiskLibrarySharedCode'));
    }
    foreach ($models as $model) {
        if ($model->rowid !== $modelId && strcasecmp($model->ref, $values['ref']) === 0) {
            $errors[] = $langs->trans('RiskLibrarySharedCodeUsed', $values['ref']);
        }
    }
    if ($values['label'] === '') {
        $errors[] = $langs->trans('ErrorFieldRequired', $langs->transnoentities('Label'));
    }
    if (!isset($categories[$values['category']])) {
        $errors[] = $langs->trans('ErrorFieldRequired', $langs->transnoentities('RiskLibrarySharedCategory'));
    }
    if ($values['cotation'] < 0 || $values['cotation'] > 100) {
        $errors[] = $langs->trans('ErrorFieldRequired', $langs->transnoentities('RiskLibrarySharedCotation'));
    }

    return $errors;
}

/**
 * Columns of the CSV file of a library, in their order, with the headers the import also recognises
 *
 * @return array<string, array<string>> Headers recognised, by column
 */
function digiboard_risklibrary_csv_columns(): array
{
    return [
        'ref'         => ['ref', 'code', 'reference', 'référence'],
        'label'       => ['label', 'libelle', 'libellé', 'nom', 'name'],
        'category'    => ['category', 'categorie', 'catégorie', 'danger'],
        'description' => ['description'],
        'cotation'    => ['cotation', 'evaluation', 'évaluation'],
        'actions'     => ['actions', 'plan d\'action', 'plan d\'actions', 'action plan'],
    ];
}

/**
 * Write the library as a CSV file, the format the import reads
 *
 * @param  array<int, stdClass>             $models     Models of the library
 * @param  array<int, array<string, mixed>> $categories Danger categories
 * @return string                                       CSV content, UTF-8 with a BOM for spreadsheets
 */
function digiboard_risklibrary_export_csv(array $models, array $categories): string
{
    $stream = fopen('php://temp', 'r+');
    fputcsv($stream, array_keys(digiboard_risklibrary_csv_columns()), ';');
    foreach ($models as $model) {
        $actions = implode("\n", array_map(fn ($action) => $action->label, $model->actions ?? []));
        fputcsv($stream, [$model->ref, $model->label, $categories[$model->category]['name'] ?? $model->category, $model->description, $model->cotation, $actions], ';');
    }
    rewind($stream);
    $content = (string) stream_get_contents($stream);
    fclose($stream);

    return "\xEF\xBB\xBF" . $content;
}

/**
 * Import a library from a CSV file: a code already known updates its model, and the change goes to every risk created
 * from it; a new code creates a model
 *
 * Columns: code, label, danger category (its name or its position), description, cotation (any value from 0 to 100,
 * brought back to the level of the scale). Separator ; or , and header line required.
 *
 * @param  DoliDB                           $db         Database handler
 * @param  User                             $user       User importing
 * @param  string                           $content    Content of the file
 * @param  array<int, array<string, mixed>> $categories Danger categories
 * @return array{created: int, updated: int, pending: int, kept: int, errors: array<string>} Models created and updated, risks to bring up to date, risks reassessed on site that kept their cotation, errors by line
 */
function digiboard_risklibrary_import_csv(DoliDB $db, User $user, string $content, array $categories): array
{
    global $langs;

    $report  = ['created' => 0, 'updated' => 0, 'pending' => 0, 'kept' => 0, 'errors' => []];
    $content = preg_replace('/^\xEF\xBB\xBF/', '', $content);
    if (!mb_check_encoding($content, 'UTF-8')) {
        $content = mb_convert_encoding($content, 'UTF-8', 'Windows-1252');
    }

    $firstLine = strtok($content, "\n");
    $separator = substr_count((string) $firstLine, ';') >= substr_count((string) $firstLine, ',') ? ';' : ',';

    $stream = fopen('php://temp', 'r+');
    fwrite($stream, $content);
    rewind($stream);

    // Columns by their header
    $header  = array_map(fn ($cell) => dol_strtolower(trim((string) $cell)), fgetcsv($stream, 0, $separator) ?: []);
    $indexes = [];
    foreach (digiboard_risklibrary_csv_columns() as $column => $names) {
        foreach ($header as $index => $cell) {
            if (in_array($cell, $names, true)) {
                $indexes[$column] = $index;
                break;
            }
        }
    }
    foreach (['ref', 'label', 'category'] as $required) {
        if (!isset($indexes[$required])) {
            $report['errors'][] = $langs->trans('RiskLibrarySharedImportMissingColumn', $required);
        }
    }
    if (!empty($report['errors'])) {
        fclose($stream);
        return $report;
    }

    $categoriesByName = [];
    foreach ($categories as $position => $category) {
        $categoriesByName[dol_strtolower((string) $category['name'])] = $position;
    }

    $models = digiboard_risklibrary_fetch_all($db);
    $line   = 1;
    while (($row = fgetcsv($stream, 0, $separator)) !== false) {
        $line++;
        if (count(array_filter($row, fn ($cell) => trim((string) $cell) !== '')) === 0) {
            continue;
        }

        $cell     = fn (string $column) => isset($indexes[$column]) ? trim((string) ($row[$indexes[$column]] ?? '')) : '';
        $category = $cell('category');
        $category = is_numeric($category) ? (int) $category : ($categoriesByName[dol_strtolower($category)] ?? -1);
        $cotation = $cell('cotation');

        $previous = null;
        foreach ($models as $model) {
            if (strcasecmp($model->ref, $cell('ref')) === 0) {
                $previous = $model;
            }
        }

        $values = [
            'ref'         => $cell('ref'),
            'label'       => $cell('label'),
            'category'    => $category,
            'description' => $cell('description'),
            'cotation'    => $cotation === '' ? ($previous ? $previous->cotation : 0) : (int) $cotation,
        ];

        // A category given but not found is named, the check alone would only say it is missing
        if ($cell('category') !== '' && !isset($categories[$category])) {
            $report['errors'][] = $langs->trans('RiskLibrarySharedImportLine', $line) . ' ' . $langs->trans('RiskLibrarySharedImportUnknownCategory', $cell('category'));
            continue;
        }

        $errors = digiboard_risklibrary_check($models, $categories, $previous ? $previous->rowid : 0, $values);
        if (!empty($errors)) {
            $report['errors'][] = $langs->trans('RiskLibrarySharedImportLine', $line) . ' ' . implode(', ', $errors);
            continue;
        }

        // Action plan, one action per line of the cell (or separated by « | »): an action of the same label is kept,
        // the others of the model are removed. Without the column, the plan stays as it is.
        $actionLabels = [];
        $newActions   = [];
        if (isset($indexes['actions'])) {
            $wanted = array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n|\s\|\s/', $cell('actions')) ?: []), fn ($label) => $label !== ''));
            foreach ($previous ? $previous->actions : [] as $actionId => $action) {
                $index                   = array_search($action->label, $wanted, true);
                $actionLabels[$actionId] = $index === false ? '' : $action->label;
                if ($index !== false) {
                    unset($wanted[$index]);
                }
            }
            $newActions = array_values($wanted);
        }

        $result = digiboard_risklibrary_save_and_propagate($db, $user, $previous, $values, $actionLabels, $newActions);
        if ($result['id'] <= 0) {
            $report['errors'][] = $langs->trans('RiskLibrarySharedImportLine', $line) . ' ' . ($result['locked'] > 0 ? $langs->trans('RiskLibrarySharedLocked', $result['locked']) : $db->lasterror());
            continue;
        }

        $report[$previous ? 'updated' : 'created']++;
        $report['pending'] += $result['pending'];
        $report['kept']    += $result['kept'];

        // As saved, its action plan with it: a code met again further down the file compares with this plan
        $models[$result['id']] = (object) array_merge($values, ['rowid' => $result['id'], 'actions' => digiboard_risklibrary_fetch_actions($db)[$result['id']] ?? []]);
    }
    fclose($stream);

    return $report;
}
