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
 * Tables: llx_digiboard_risklibrary (the models, in the entity that manages the library) and
 * llx_digiboard_risklibrary_element (the application of a model to a GP/UT of any entity, with the risk created there).
 */

/**
 * Cotations a model can carry: the lowest value of each level of the standard method of Digirisk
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
 * Picto of a danger category
 *
 * @param  array<int, array<string, mixed>> $categories Categories, from digiboard_risklibrary_categories()
 * @param  int                              $category   Position of the category
 * @return string                                       HTML of the picto followed by the name of the category
 */
function digiboard_risklibrary_category_html(array $categories, int $category): string
{
    if (!isset($categories[$category])) {
        return '';
    }

    $name = (string) $categories[$category]['name'];
    $out  = '';
    if (!empty($categories[$category]['thumbnail_name'])) {
        $out .= '<img src="' . dol_buildpath('/digiriskdolibarr/img/categorieDangers/' . $categories[$category]['thumbnail_name'] . '.png', 1) . '" class="digiboard-risklibrary-picto" alt="" title="' . dol_escape_htmltag($name) . '"> ';
    }

    return $out . dol_escape_htmltag($name);
}

/**
 * Return the models of the library of the current entity, by code
 *
 * @param  DoliDB               $db Database handler
 * @return array<int, stdClass>     Models (rowid, ref, label, category, description, cotation), by ID
 */
function digiboard_risklibrary_fetch_all(DoliDB $db): array
{
    global $conf;

    $models = [];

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

        $models[$obj->rowid] = $obj;
    }
    $db->free($resql);

    return $models;
}

/**
 * Return the applications of the models to the GP/UT, with the risk created in each GP/UT and its current cotation
 *
 * @param  DoliDB                           $db Database handler
 * @return array<int, array<int, stdClass>>     Application (element_entity, fk_risk, applied, risk_ref, risk_status,
 *                                              cotation), by model ID then GP/UT ID; risk_ref is empty when the risk is gone
 */
function digiboard_risklibrary_fetch_links(DoliDB $db): array
{
    global $conf;

    $links = [];

    // The current assessment of a risk is its active one (status 1), the older ones are set back to 0
    $sql  = 'SELECT l.rowid, l.fk_risklibrary, l.element_entity, l.fk_element, l.fk_risk, l.applied, l.date_sync,';
    $sql .= ' r.ref AS risk_ref, r.status AS risk_status, ra.cotation';
    $sql .= ' FROM ' . MAIN_DB_PREFIX . 'digiboard_risklibrary_element l';
    $sql .= ' LEFT JOIN ' . MAIN_DB_PREFIX . 'digiriskdolibarr_risk r ON r.rowid = l.fk_risk';
    $sql .= ' LEFT JOIN ' . MAIN_DB_PREFIX . 'digiriskdolibarr_riskassessment ra ON ra.fk_risk = r.rowid AND ra.status = 1';
    $sql .= ' WHERE l.entity = ' . (int) $conf->entity;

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
        $obj->risk_ref       = (string) $obj->risk_ref;
        $obj->risk_status    = (int) $obj->risk_status;
        $obj->cotation       = $obj->cotation !== null ? (int) $obj->cotation : null;

        $links[(int) $obj->fk_risklibrary][(int) $obj->fk_element] = $obj;
    }
    $db->free($resql);

    return $links;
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
 * Delete a model of the library with its applications: the risks created in the GP/UT stay, as risks of their own
 * that the library no longer updates
 *
 * @param  DoliDB $db      Database handler
 * @param  int    $modelId Model to delete
 * @return int             1 if OK, < 0 on error
 */
function digiboard_risklibrary_delete(DoliDB $db, int $modelId): int
{
    global $conf;

    $db->begin();

    $sqlLinks = 'DELETE FROM ' . MAIN_DB_PREFIX . 'digiboard_risklibrary_element WHERE fk_risklibrary = ' . $modelId . ' AND entity = ' . (int) $conf->entity;
    $sqlModel = 'DELETE FROM ' . MAIN_DB_PREFIX . 'digiboard_risklibrary WHERE rowid = ' . $modelId . ' AND entity = ' . (int) $conf->entity;
    if (!$db->query($sqlLinks) || !$db->query($sqlModel)) {
        $db->rollback();
        return -1;
    }

    $db->commit();

    return 1;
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
    $assessment->method              = 'standard';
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
 * Report the model on a risk created from it: category and description, and a new assessment when asked
 *
 * @param  DoliDB   $db           Database handler
 * @param  User     $user         User applying the library
 * @param  stdClass $model        Model, from digiboard_risklibrary_fetch_all()
 * @param  Risk     $risk         Risk of the GP/UT
 * @param  bool     $withCotation Give the risk a new assessment at the cotation of the model
 * @return int                    1 if the risk changed, 0 if it was up to date, < 0 on error
 */
function digiboard_risklibrary_sync_risk(DoliDB $db, User $user, stdClass $model, Risk $risk, bool $withCotation): int
{
    return digiboard_risklibrary_in_entity((int) $risk->entity, function () use ($db, $user, $model, $risk, $withCotation) {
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

        if ($withCotation) {
            if (digiboard_risklibrary_assess($db, $user, $model, $risk, 'RiskLibrarySharedAssessmentUpdated') <= 0) {
                return -1;
            }
            $changed = 1;
        }

        return $changed;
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
        if ($result < 0 || digiboard_risklibrary_sync_risk($db, $user, $model, $risk, false) < 0) {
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

            return digiboard_risklibrary_assess($db, $user, $model, $risk, 'RiskLibrarySharedAssessmentCreated');
        });
        if ($result <= 0) {
            $db->rollback();
            return -1;
        }
    }

    if ($link) {
        $sql  = 'UPDATE ' . MAIN_DB_PREFIX . 'digiboard_risklibrary_element SET applied = 1, fk_risk = ' . (int) $risk->id . ',';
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

    $sql = 'UPDATE ' . MAIN_DB_PREFIX . 'digiboard_risklibrary_element SET applied = 0, fk_user_modif = ' . (int) $user->id . ' WHERE rowid = ' . (int) $link->rowid;
    if (!$db->query($sql)) {
        $db->rollback();
        return -1;
    }

    $db->commit();

    return 1;
}

/**
 * Report a change of a model on every risk created from it, in every entity
 *
 * @param  DoliDB   $db           Database handler
 * @param  User     $user         User changing the model
 * @param  stdClass $model        Model, as saved
 * @param  bool     $withCotation The cotation of the model changed: give each risk a new assessment
 * @return array{updated: int, errors: int} Risks updated, risks in error
 */
function digiboard_risklibrary_propagate(DoliDB $db, User $user, stdClass $model, bool $withCotation): array
{
    dol_include_once('/digiriskdolibarr/class/riskanalysis/risk.class.php');
    dol_include_once('/digiriskdolibarr/class/riskanalysis/riskassessment.class.php');

    $counts = ['updated' => 0, 'errors' => 0];

    $links = digiboard_risklibrary_fetch_links($db)[(int) $model->rowid] ?? [];
    foreach ($links as $link) {
        if (!$link->applied || $link->fk_risk <= 0) {
            continue;
        }

        $risk = new Risk($db);
        if ($risk->fetch($link->fk_risk) <= 0 || $risk->status == Risk::STATUS_ARCHIVED) {
            continue;
        }

        $db->begin();
        $result = digiboard_risklibrary_sync_risk($db, $user, $model, $risk, $withCotation);
        if ($result < 0) {
            $db->rollback();
            $counts['errors']++;
            continue;
        }
        $db->query('UPDATE ' . MAIN_DB_PREFIX . "digiboard_risklibrary_element SET date_sync = '" . $db->idate(dol_now()) . "' WHERE rowid = " . (int) $link->rowid);
        $db->commit();

        $counts['updated'] += $result;
    }

    return $counts;
}

/**
 * Save a model and report its change on the risks created from it
 *
 * @param  DoliDB        $db       Database handler
 * @param  User          $user     User saving the model
 * @param  stdClass|null $previous Model to update, null to create one
 * @param  array{ref: string, label: string, category: int, description: string, cotation: int} $values Values of the model
 * @return array{id: int, updated: int, errors: int} ID of the model (<= 0 on error), risks updated, risks in error
 */
function digiboard_risklibrary_save_and_propagate(DoliDB $db, User $user, ?stdClass $previous, array $values): array
{
    // A browser posts a textarea with CRLF and a CSV may carry them: one kind of line break, or a model saved as it
    // was would look changed and rewrite all its risks
    $values['description'] = str_replace(["\r\n", "\r"], "\n", $values['description']);

    $modelId = digiboard_risklibrary_save($db, $user, $previous, $values);
    if ($modelId <= 0 || !$previous) {
        return ['id' => $modelId, 'updated' => 0, 'errors' => 0];
    }

    $model = (object) array_merge((array) $previous, $values, ['rowid' => $modelId]);

    $withCotation = (int) $values['cotation'] !== (int) $previous->cotation;
    $changed      = $withCotation || (int) $values['category'] !== (int) $previous->category || (string) $values['description'] !== (string) $previous->description;
    if (!$changed) {
        return ['id' => $modelId, 'updated' => 0, 'errors' => 0];
    }

    return ['id' => $modelId] + digiboard_risklibrary_propagate($db, $user, $model, $withCotation);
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
    if (!isset(digiboard_risklibrary_cotations()[$values['cotation']])) {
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
        fputcsv($stream, [$model->ref, $model->label, $categories[$model->category]['name'] ?? $model->category, $model->description, $model->cotation], ';');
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
 * @return array{created: int, updated: int, risks: int, errors: array<string>} Models created and updated, risks updated, errors by line
 */
function digiboard_risklibrary_import_csv(DoliDB $db, User $user, string $content, array $categories): array
{
    global $langs;

    $report  = ['created' => 0, 'updated' => 0, 'risks' => 0, 'errors' => []];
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
            'cotation'    => $cotation === '' ? ($previous ? $previous->cotation : 0) : digiboard_risklibrary_cotation_level((int) $cotation),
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

        $result = digiboard_risklibrary_save_and_propagate($db, $user, $previous, $values);
        if ($result['id'] <= 0) {
            $report['errors'][] = $langs->trans('RiskLibrarySharedImportLine', $line) . ' ' . $db->lasterror();
            continue;
        }

        $report[$previous ? 'updated' : 'created']++;
        $report['risks'] += $result['updated'];

        $models[$result['id']] = (object) array_merge($values, ['rowid' => $result['id']]);
    }
    fclose($stream);

    return $report;
}
