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
 * \file    lib/digiboard_elementlibrary.lib.php
 * \ingroup digiboard
 * \brief   GP/UT models of the shared library (#155): a generic GP or UT managed once from DigiBoard, with the risk models
 *          of #149 it carries. Applied to an entity, it creates a real GP/UT there, or binds the one the entity already
 *          has; its label and description are imposed on all of them, and its risk models are applied to each with the
 *          mechanism of #149. On a bound GP/UT, the shared risks imported from the generic GP/UT are withdrawn as their
 *          copy arrives.
 *
 * Tables: llx_digiboard_elementlibrary (the models), llx_digiboard_elementlibrary_risk (the risk models of a model, with
 * the risk they were imported from) and llx_digiboard_elementlibrary_element (the GP/UT of each entity linked to a model).
 */

require_once __DIR__ . '/digiboard_risklibrary.lib.php';

/** Seconds of work after which a batch answers: a model applied to a hundred entities outlasts the time limit of a server */
const DIGIBOARD_ELEMENTLIBRARY_BATCH_SECONDS = 5;

/**
 * Return the GP/UT models of the library of the current entity, with their risk models
 *
 * @param  DoliDB               $db Database handler
 * @return array<int, stdClass>     Models (rowid, ref, element_type, label, description, source_entity, fk_source_element,
 *                                  risks: source risk ID or 0, by risk model ID), by ID
 */
function digiboard_elementlibrary_fetch_all(DoliDB $db): array
{
    global $conf;

    $models = [];

    $sql  = 'SELECT rowid, ref, element_type, label, description, source_entity, fk_source_element FROM ' . MAIN_DB_PREFIX . 'digiboard_elementlibrary';
    $sql .= ' WHERE entity = ' . (int) $conf->entity;
    $sql .= ' ORDER BY ref ASC, rowid ASC';

    $resql = $db->query($sql);
    if (!$resql) {
        dol_syslog(__FUNCTION__ . ': ' . $db->lasterror(), LOG_ERR);
        return $models;
    }
    while ($obj = $db->fetch_object($resql)) {
        $obj->rowid             = (int) $obj->rowid;
        $obj->description       = (string) $obj->description;
        $obj->source_entity     = (int) $obj->source_entity;
        $obj->fk_source_element = (int) $obj->fk_source_element;
        $obj->risks             = [];

        $models[$obj->rowid] = $obj;
    }
    $db->free($resql);

    $sql   = 'SELECT fk_elementlibrary, fk_risklibrary, fk_source_risk FROM ' . MAIN_DB_PREFIX . 'digiboard_elementlibrary_risk';
    $sql  .= ' WHERE entity = ' . (int) $conf->entity . ' ORDER BY rowid ASC';
    $resql = $db->query($sql);
    while ($resql && ($obj = $db->fetch_object($resql))) {
        if (isset($models[(int) $obj->fk_elementlibrary])) {
            $models[(int) $obj->fk_elementlibrary]->risks[(int) $obj->fk_risklibrary] = (int) $obj->fk_source_risk;
        }
    }

    return $models;
}

/**
 * Return the GP/UT linked to the models, with their ref, label and status as they are now
 *
 * @param  DoliDB                           $db Database handler
 * @return array<int, array<int, stdClass>>     Link (rowid, element_entity, fk_element, origin, applied, former_label,
 *                                              former_description, former_imports, ref, label, status), by model ID then
 *                                              entity; ref is empty when the GP/UT is gone
 */
function digiboard_elementlibrary_fetch_links(DoliDB $db): array
{
    global $conf;

    $links = [];

    $sql  = 'SELECT l.rowid, l.fk_elementlibrary, l.element_entity, l.fk_element, l.origin, l.applied, l.date_sync,';
    $sql .= ' l.former_label, l.former_description, l.former_imports,';
    $sql .= ' e.ref, e.label, e.status';
    $sql .= ' FROM ' . MAIN_DB_PREFIX . 'digiboard_elementlibrary_element l';
    $sql .= ' LEFT JOIN ' . MAIN_DB_PREFIX . 'digiriskdolibarr_digiriskelement e ON e.rowid = l.fk_element';
    $sql .= ' WHERE l.entity = ' . (int) $conf->entity;
    $sql .= ' ORDER BY l.applied ASC, l.rowid ASC';

    $resql = $db->query($sql);
    if (!$resql) {
        dol_syslog(__FUNCTION__ . ': ' . $db->lasterror(), LOG_ERR);
        return $links;
    }
    while ($obj = $db->fetch_object($resql)) {
        $obj->rowid          = (int) $obj->rowid;
        $obj->element_entity = (int) $obj->element_entity;
        $obj->fk_element     = (int) $obj->fk_element;
        $obj->applied        = (int) $obj->applied;
        $obj->ref            = (string) $obj->ref;
        $obj->label          = (string) $obj->label;
        $obj->status         = (int) $obj->status;

        // One link per model and entity: the applied one wins over a former one, read first
        $links[(int) $obj->fk_elementlibrary][$obj->element_entity] = $obj;
    }
    $db->free($resql);

    return $links;
}

/**
 * Entities shared out by the rights of the user on the risks and on the GP/UT of each: the library changes both, and the
 * rights asked in the current entity say nothing of the others
 *
 * @param  DoliDB $db    Database handler
 * @param  User   $user  User
 * @param  string $right Right on the risks and the GP/UT of Digirisk: read or write
 * @return array{granted: array<int, string>, denied: array<int, string>} Name of the entities where the user has both rights,
 *                                                                        and of those using Digirisk where it has not, by ID
 */
function digiboard_elementlibrary_entities_by_right(DoliDB $db, User $user, string $right): array
{
    $entities = digiboard_risklibrary_entities_by_right($db, $user, $right);
    $granted  = array_flip(digiboard_entities_with_right($db, $user, array_keys($entities['granted']), 'digiriskdolibarr', 'digiriskelement', $right));

    return [
        'granted' => array_intersect_key($entities['granted'], $granted),
        'denied'  => $entities['denied'] + array_diff_key($entities['granted'], $granted),
    ];
}

/**
 * Number of entities where a model is applied and where the user has not the rights: a change of the model would rewrite
 * their GP/UT, so the model is not for this user to change, only to apply in its own entities
 *
 * @param  array<int, stdClass> $modelLinks Links of the model, from digiboard_elementlibrary_fetch_links()
 * @param  array<int, string>   $denied     Entities denied to the user, from digiboard_elementlibrary_entities_by_right()
 * @return int                              Entities that keep the model from being changed
 */
function digiboard_elementlibrary_locked(array $modelLinks, array $denied): int
{
    return count(array_filter($modelLinks, static fn (stdClass $link): bool => $link->applied && $link->ref !== '' && isset($denied[$link->element_entity])));
}

/**
 * Run a callback in the entity of a GP/UT with the constants of that entity that DigiriskElement::create() reads from
 * the session: the numbering of the GP/UT and the standard they belong to are the entity's own
 *
 * @param  DoliDB   $db       Database handler
 * @param  int      $entity   Entity to run in
 * @param  callable $callback Callback
 * @return mixed              What the callback returns
 */
function digiboard_elementlibrary_in_entity(DoliDB $db, int $entity, callable $callback)
{
    global $conf;

    $names = ['DIGIRISKDOLIBARR_ACTIVE_STANDARD', 'DIGIRISKDOLIBARR_GROUPMENT_ADDON', 'DIGIRISKDOLIBARR_WORKUNIT_ADDON'];
    $saved = [];
    foreach ($names as $name) {
        $saved[$name] = $conf->global->$name ?? null;
        $value        = digiboard_risklibrary_entity_const($db, $name, $entity);
        if ($value !== '') {
            $conf->global->$name = $value;
        }
    }

    try {
        return digiboard_risklibrary_in_entity($entity, $callback);
    } finally {
        foreach ($saved as $name => $value) {
            $conf->global->$name = $value;
        }
    }
}

/**
 * Create or update a GP/UT model
 *
 * @param  DoliDB        $db       Database handler
 * @param  User          $user     User saving the model
 * @param  stdClass|null $previous Model to update, null to create one
 * @param  array{ref: string, element_type: string, label: string, description: string, source_entity?: int, fk_source_element?: int} $values Values
 * @return int                     ID of the model, <= 0 on error
 */
function digiboard_elementlibrary_save(DoliDB $db, User $user, ?stdClass $previous, array $values): int
{
    global $conf;

    if ($previous) {
        $sql  = 'UPDATE ' . MAIN_DB_PREFIX . 'digiboard_elementlibrary SET';
        $sql .= " ref = '" . $db->escape($values['ref']) . "',";
        $sql .= " element_type = '" . $db->escape($values['element_type']) . "',";
        $sql .= " label = '" . $db->escape($values['label']) . "',";
        $sql .= " description = '" . $db->escape($values['description']) . "',";
        // An import keeps the GP/UT the model came from up to date
        if (!empty($values['fk_source_element'])) {
            $sql .= ' source_entity = ' . (int) $values['source_entity'] . ', fk_source_element = ' . (int) $values['fk_source_element'] . ',';
        }
        $sql .= ' fk_user_modif = ' . (int) $user->id;
        $sql .= ' WHERE rowid = ' . (int) $previous->rowid . ' AND entity = ' . (int) $conf->entity;

        return $db->query($sql) ? (int) $previous->rowid : -1;
    }

    $sql  = 'INSERT INTO ' . MAIN_DB_PREFIX . 'digiboard_elementlibrary (entity, ref, date_creation, element_type, label, description, source_entity, fk_source_element, fk_user_creat)';
    $sql .= ' VALUES (' . (int) $conf->entity . ", '" . $db->escape($values['ref']) . "', '" . $db->idate(dol_now()) . "', '" . $db->escape($values['element_type']) . "', ";
    $sql .= "'" . $db->escape($values['label']) . "', '" . $db->escape($values['description']) . "', ";
    $sql .= (!empty($values['source_entity']) ? (int) $values['source_entity'] : 'NULL') . ', ' . (!empty($values['fk_source_element']) ? (int) $values['fk_source_element'] : 'NULL') . ', ' . (int) $user->id . ')';
    if (!$db->query($sql)) {
        return -1;
    }

    return (int) $db->last_insert_id(MAIN_DB_PREFIX . 'digiboard_elementlibrary');
}

/**
 * Set the risk models a GP/UT model carries
 *
 * @param  DoliDB          $db          Database handler
 * @param  int             $modelId     GP/UT model
 * @param  array<int, int> $current     Risk models it carries now, source risk by risk model ID
 * @param  array<int, int> $wanted      Risk models it must carry, source risk (0 if none) by risk model ID
 * @return array{added: array<int>, removed: array<int>}|int Risk models added and removed, < 0 on error
 */
function digiboard_elementlibrary_save_risks(DoliDB $db, int $modelId, array $current, array $wanted)
{
    global $conf;

    $added   = array_keys(array_diff_key($wanted, $current));
    $removed = array_keys(array_diff_key($current, $wanted));

    foreach ($added as $riskModelId) {
        $sql  = 'INSERT INTO ' . MAIN_DB_PREFIX . 'digiboard_elementlibrary_risk (entity, date_creation, fk_elementlibrary, fk_risklibrary, fk_source_risk)';
        $sql .= ' VALUES (' . (int) $conf->entity . ", '" . $db->idate(dol_now()) . "', " . $modelId . ', ' . (int) $riskModelId . ', ' . (!empty($wanted[$riskModelId]) ? (int) $wanted[$riskModelId] : 'NULL') . ')';
        if (!$db->query($sql)) {
            return -1;
        }
    }
    // A model imported again keeps the risk it came from up to date
    foreach (array_intersect_key($wanted, $current) as $riskModelId => $sourceRisk) {
        if ($sourceRisk > 0 && $sourceRisk !== (int) $current[$riskModelId]) {
            $db->query('UPDATE ' . MAIN_DB_PREFIX . 'digiboard_elementlibrary_risk SET fk_source_risk = ' . (int) $sourceRisk . ' WHERE fk_elementlibrary = ' . $modelId . ' AND fk_risklibrary = ' . (int) $riskModelId);
        }
    }
    if (!empty($removed)) {
        $sql = 'DELETE FROM ' . MAIN_DB_PREFIX . 'digiboard_elementlibrary_risk WHERE fk_elementlibrary = ' . $modelId . ' AND fk_risklibrary IN (' . implode(',', array_map('intval', $removed)) . ')';
        if (!$db->query($sql)) {
            return -1;
        }
    }

    return ['added' => $added, 'removed' => $removed];
}

/**
 * Delete a GP/UT model: the GP/UT and the risks already made stay, the library no longer updates them
 *
 * @param  DoliDB $db      Database handler
 * @param  int    $modelId Model to delete
 * @return int             1 if OK, < 0 on error
 */
function digiboard_elementlibrary_delete(DoliDB $db, int $modelId): int
{
    global $conf;

    $db->begin();
    foreach (['digiboard_elementlibrary_element', 'digiboard_elementlibrary_risk'] as $table) {
        if (!$db->query('DELETE FROM ' . MAIN_DB_PREFIX . $table . ' WHERE fk_elementlibrary = ' . $modelId . ' AND entity = ' . (int) $conf->entity)) {
            $db->rollback();
            return -1;
        }
    }
    if (!$db->query('DELETE FROM ' . MAIN_DB_PREFIX . 'digiboard_elementlibrary WHERE rowid = ' . $modelId . ' AND entity = ' . (int) $conf->entity)) {
        $db->rollback();
        return -1;
    }
    $db->commit();

    return 1;
}

/**
 * GP/UT of the entities that look like the model, to bind instead of creating a new one: those that imported the shared
 * risks of the GP/UT the model came from, then those of the same type and label
 *
 * The models compete for the GP/UT of a site: a site UT often imports the risks of its own generic UT and the « common
 * risks » of the head office, shared with every UT of the site. A GP/UT is a candidate of the model it matches best only:
 * same label first, then being the only GP/UT of its entity the model's risks were shared with, then the larger share
 * of the model's risks. It is proposed by default (sure) when it also has the label of the model or is that only GP/UT;
 * the others are listed, for the user to choose.
 *
 * @param  DoliDB               $db        Database handler
 * @param  stdClass             $model     GP/UT model
 * @param  array<int, stdClass> $models    All the GP/UT models, by ID
 * @param  array<int>           $entityIds Entities
 * @param  array<int, int>      $linked    GP/UT left out (linked to another model, or a model source), by ID
 * @return array<int, array<int, array{reason: string, count: int, sure: bool}>> Candidates, by entity then GP/UT ID, sure ones first
 */
function digiboard_elementlibrary_candidates(DoliDB $db, stdClass $model, array $models, array $entityIds, array $linked): array
{
    $candidates = [];
    if (empty($entityIds)) {
        return $candidates;
    }
    $entityList = implode(',', array_map('intval', $entityIds));
    $labelKey   = static fn (string $label): string => dol_strtolower(trim($label));

    // The models of the same type, by the GP/UT they came from and by label
    $sources  = [];
    $byLabel  = [];
    foreach ($models as $other) {
        if ($other->element_type !== $model->element_type) {
            continue;
        }
        if ($other->fk_source_element > 0) {
            $sources[(int) $other->fk_source_element] = $other;
        }
        $byLabel[$labelKey((string) $other->label)][] = (int) $other->rowid;
    }

    $source = (int) $model->fk_source_element;
    if ($source > 0 && isset($sources[$source])) {
        // Every GP/UT of the entities that imported the risks of a model's GP/UT, with how many, from which
        $sql  = 'SELECT r.fk_element AS source, t.rowid, t.entity, t.label, COUNT(*) AS nb FROM ' . MAIN_DB_PREFIX . 'element_element ee';
        $sql .= ' INNER JOIN ' . MAIN_DB_PREFIX . 'digiriskdolibarr_risk r ON r.rowid = ee.fk_source AND r.fk_element IN (' . implode(',', array_keys($sources)) . ')';
        $sql .= ' INNER JOIN ' . MAIN_DB_PREFIX . 'digiriskdolibarr_digiriskelement t ON t.rowid = ee.fk_target';
        $sql .= " WHERE ee.sourcetype = 'digiriskdolibarr_risk' AND ee.targettype = 'digiriskdolibarr_digiriskelement'";
        $sql .= ' AND t.status = 1 AND t.entity IN (' . $entityList . ") AND t.element_type = '" . $db->escape($model->element_type) . "'";
        $sql .= ' GROUP BY r.fk_element, t.rowid, t.entity, t.label';
        $shares  = [];
        $targets = [];
        $spread  = [];
        $resql   = $db->query($sql);
        while ($resql && ($obj = $db->fetch_object($resql))) {
            $shares[(int) $obj->rowid][(int) $obj->source]  = (int) $obj->nb;
            $targets[(int) $obj->rowid]                      = ['entity' => (int) $obj->entity, 'label' => $labelKey((string) $obj->label)];
            $spread[(int) $obj->source][(int) $obj->entity] = ($spread[(int) $obj->source][(int) $obj->entity] ?? 0) + 1;
        }

        // How well a model matches a GP/UT: same label, only GP/UT of its entity the model's risks went to, share of them
        $score = static function (stdClass $candidateModel, int $target) use ($shares, $targets, $spread, $labelKey): array {
            $from = (int) $candidateModel->fk_source_element;

            return [
                (int) ($targets[$target]['label'] === $labelKey((string) $candidateModel->label)),
                (int) (($spread[$from][$targets[$target]['entity']] ?? 0) === 1),
                min(1, ($shares[$target][$from] ?? 0) / max(1, count($candidateModel->risks))),
            ];
        };

        foreach ($shares as $target => $bySource) {
            if (!isset($bySource[$source]) || isset($linked[$target])) {
                continue;
            }
            $own  = $score($model, $target);
            $tied = false;
            // Models of the same label as the GP/UT compete too, even when it did not import their risks
            $rivals = array_merge(array_map(static fn ($id) => $sources[$id], array_keys($bySource)), array_map(static fn ($id) => $models[$id], $byLabel[$targets[$target]['label']] ?? []));
            foreach ($rivals as $rival) {
                if ((int) $rival->rowid === (int) $model->rowid) {
                    continue;
                }
                $theirs = $score($rival, $target);
                if ($theirs > $own) {
                    continue 2;
                }
                $tied = $tied || $theirs == $own;
            }
            $candidates[$targets[$target]['entity']][$target] = ['reason' => 'shared', 'count' => $bySource[$source], 'sure' => !$tied && ($own[0] === 1 || $own[1] === 1)];
        }
    }

    $sql  = 'SELECT rowid, entity FROM ' . MAIN_DB_PREFIX . 'digiriskdolibarr_digiriskelement';
    $sql .= ' WHERE status = 1 AND entity IN (' . $entityList . ") AND element_type = '" . $db->escape($model->element_type) . "'";
    $sql .= " AND LOWER(TRIM(label)) = '" . $db->escape($labelKey((string) $model->label)) . "'";
    $sql .= $source > 0 ? ' AND rowid <> ' . $source : '';
    $resql = $db->query($sql);
    while ($resql && ($obj = $db->fetch_object($resql))) {
        if (!isset($linked[(int) $obj->rowid]) && !isset($candidates[(int) $obj->entity][(int) $obj->rowid])) {
            $candidates[(int) $obj->entity][(int) $obj->rowid] = ['reason' => 'label', 'count' => 0, 'sure' => true];
        }
    }

    // Sure ones first, then the GP/UT that imported the most risks of the model
    foreach ($candidates as &$entityCandidates) {
        uksort($entityCandidates, static fn (int $a, int $b): int => [(int) !$entityCandidates[$a]['sure'], -$entityCandidates[$a]['count'], $a] <=> [(int) !$entityCandidates[$b]['sure'], -$entityCandidates[$b]['count'], $b]);
    }
    unset($entityCandidates);

    return $candidates;
}

/**
 * What binding a GP/UT to a model would take from it, for each GP/UT that has something to lose: imports of the shared
 * risks the model brings a copy of, a description of its own
 *
 * @param  DoliDB     $db        Database handler
 * @param  stdClass   $model     GP/UT model
 * @param  array<int> $entityIds Entities
 * @return array<int, array{imports: int, description: bool}> Imports withdrawn and description replaced, by GP/UT ID
 */
function digiboard_elementlibrary_losses(DoliDB $db, stdClass $model, array $entityIds): array
{
    $losses = [];
    if (empty($entityIds)) {
        return $losses;
    }
    $ofEntities = 'e.status = 1 AND e.entity IN (' . implode(',', array_map('intval', $entityIds)) . ')';

    $sourceRisks = array_filter($model->risks);
    if (!empty($sourceRisks)) {
        $sql   = 'SELECT e.rowid, COUNT(*) AS nb FROM ' . MAIN_DB_PREFIX . 'element_element ee';
        $sql  .= ' INNER JOIN ' . MAIN_DB_PREFIX . 'digiriskdolibarr_digiriskelement e ON e.rowid = ee.fk_target AND ' . $ofEntities;
        $sql  .= " WHERE ee.sourcetype = 'digiriskdolibarr_risk' AND ee.targettype = 'digiriskdolibarr_digiriskelement'";
        $sql  .= ' AND ee.fk_source IN (' . implode(',', array_map('intval', $sourceRisks)) . ') GROUP BY e.rowid';
        $resql = $db->query($sql);
        while ($resql && ($obj = $db->fetch_object($resql))) {
            $losses[(int) $obj->rowid] = ['imports' => (int) $obj->nb, 'description' => false];
        }
    }

    if ($model->description !== '') {
        $sql   = 'SELECT e.rowid FROM ' . MAIN_DB_PREFIX . 'digiriskdolibarr_digiriskelement e WHERE ' . $ofEntities;
        $sql  .= " AND e.description <> '' AND e.description <> '" . $db->escape($model->description) . "'";
        $resql = $db->query($sql);
        while ($resql && ($obj = $db->fetch_object($resql))) {
            $losses[(int) $obj->rowid] = ['imports' => $losses[(int) $obj->rowid]['imports'] ?? 0, 'description' => true];
        }
    }

    return $losses;
}

/**
 * Bring a GP/UT in line with its model: the label and the description of the model are imposed, but for an empty
 * description, which leaves the GP/UT its own
 *
 * @param  DoliDB          $db      Database handler
 * @param  User            $user    User applying the library
 * @param  stdClass        $model   GP/UT model
 * @param  DigiriskElement $element GP/UT of any entity
 * @return int                      1 if it changed, 0 if it was up to date, < 0 on error
 */
function digiboard_elementlibrary_sync_element(DoliDB $db, User $user, stdClass $model, DigiriskElement $element): int
{
    $description = (string) ($model->description !== '' ? $model->description : $element->description);
    if ((string) $element->label === (string) $model->label && (string) $element->description === $description) {
        return 0;
    }

    return digiboard_elementlibrary_in_entity($db, (int) $element->entity, function () use ($user, $model, $element, $description) {
        $element->label       = (string) $model->label;
        $element->description = $description;
        if ($element->update($user) <= 0) {
            setEventMessages($element->error, $element->errors, 'errors');
            return -1;
        }

        return 1;
    });
}

/**
 * Create the GP/UT of a model in an entity, last of its parent
 *
 * @param  DoliDB   $db       Database handler
 * @param  User     $user     User applying the library
 * @param  stdClass $model    GP/UT model
 * @param  int      $entity   Entity
 * @param  int      $parentId Groupment of the entity to create it under, 0 for the root
 * @return int                ID of the GP/UT, < 0 on error
 */
function digiboard_elementlibrary_create_element(DoliDB $db, User $user, stdClass $model, int $entity, int $parentId): int
{
    $sql   = 'SELECT MAX(ranks) AS ranks FROM ' . MAIN_DB_PREFIX . 'digiriskdolibarr_digiriskelement';
    $sql  .= ' WHERE entity = ' . $entity . ' AND fk_parent = ' . $parentId;
    $resql = $db->query($sql);
    $obj   = $resql ? $db->fetch_object($resql) : null;
    $ranks = $obj ? (int) $obj->ranks + 1 : 1;

    return digiboard_elementlibrary_in_entity($db, $entity, function () use ($db, $user, $model, $entity, $parentId, $ranks) {
        $element                   = new DigiriskElement($db);
        $element->entity           = $entity;
        $element->element_type     = (string) $model->element_type;
        $element->label            = (string) $model->label;
        $element->description      = (string) $model->description;
        $element->fk_parent        = $parentId;
        $element->ranks            = $ranks;
        $element->show_in_selector = 1;

        $result = $element->create($user);
        if ($result <= 0) {
            setEventMessages($element->error, $element->errors, 'errors');
            return -1;
        }

        return $result;
    });
}

/**
 * Apply the risk models of a GP/UT model to one of its GP/UT, with the mechanism of #149, and withdraw from it the
 * shared risks imported from the risks those models came from: their copy now stands in for them
 *
 * @param  DoliDB                           $db         Database handler
 * @param  User                             $user       User applying the library
 * @param  stdClass                         $model      GP/UT model
 * @param  int                              $entity     Entity of the GP/UT
 * @param  int                              $elementId  GP/UT
 * @param  array<int, stdClass>             $riskModels Risk models of the library, from digiboard_risklibrary_fetch_all()
 * @param  array<int, array<int, stdClass>> $riskLinks  Applications of the risk models, from digiboard_risklibrary_fetch_links()
 * @return array{applied: int, unshared: int, errors: int} Risks created or restored, shared imports withdrawn, errors
 */
function digiboard_elementlibrary_apply_risks(DoliDB $db, User $user, stdClass $model, int $entity, int $elementId, array $riskModels, array $riskLinks): array
{
    $counts   = ['applied' => 0, 'unshared' => 0, 'errors' => 0];
    $unshared = [];

    foreach ($model->risks as $riskModelId => $sourceRisk) {
        if (!isset($riskModels[$riskModelId])) {
            continue;
        }

        $link = $riskLinks[$riskModelId][$elementId] ?? null;
        if (!$link || !$link->applied || $link->risk_ref === '' || $link->risk_status == Risk::STATUS_ARCHIVED) {
            if (digiboard_risklibrary_apply($db, $user, $riskModels[$riskModelId], $entity, $elementId, $link) <= 0) {
                $counts['errors']++;
                continue;
            }
            $counts['applied']++;
        }

        if ($sourceRisk > 0) {
            $sql  = 'DELETE FROM ' . MAIN_DB_PREFIX . "element_element WHERE sourcetype = 'digiriskdolibarr_risk' AND fk_source = " . (int) $sourceRisk;
            $sql .= " AND targettype = 'digiriskdolibarr_digiriskelement' AND fk_target = " . $elementId;
            $resql = $db->query($sql);
            if ($resql && $db->affected_rows($resql) > 0) {
                $unshared[] = (int) $sourceRisk;
            }
        }
    }

    if (!empty($unshared)) {
        // Kept on the link, to be given back when the model is withdrawn from the GP/UT
        $sql  = 'UPDATE ' . MAIN_DB_PREFIX . "digiboard_elementlibrary_element SET former_imports = CONCAT_WS(',', former_imports, '" . implode(',', $unshared) . "')";
        $sql .= ' WHERE fk_element = ' . $elementId . ' AND fk_elementlibrary = ' . (int) $model->rowid;
        if (!$db->query($sql)) {
            $counts['errors']++;
        }
        $counts['unshared'] = count($unshared);
    }

    return $counts;
}

/**
 * Withdraw risk models from a GP/UT: their risks are archived there, as #149 does
 *
 * @param  DoliDB                           $db           Database handler
 * @param  User                             $user         User applying the library
 * @param  array<int>                       $riskModelIds Risk models to withdraw
 * @param  int                              $elementId    GP/UT
 * @param  array<int, array<int, stdClass>> $riskLinks    Applications of the risk models, from digiboard_risklibrary_fetch_links()
 * @return int                                            Risks archived, < 0 on error
 */
function digiboard_elementlibrary_withdraw_risks(DoliDB $db, User $user, array $riskModelIds, int $elementId, array $riskLinks): int
{
    $withdrawn = 0;
    foreach ($riskModelIds as $riskModelId) {
        $link = $riskLinks[$riskModelId][$elementId] ?? null;
        if ($link && $link->applied) {
            if (digiboard_risklibrary_withdraw($db, $user, $link) <= 0) {
                return -1;
            }
            $withdrawn++;
        }
    }

    return $withdrawn;
}

/**
 * Link a GP/UT model to an entity: create its GP/UT there or bind an existing one, impose its label, apply its risks
 *
 * A GP/UT created before and withdrawn since is restored rather than created again.
 *
 * @param  DoliDB                           $db         Database handler
 * @param  User                             $user       User applying the library
 * @param  stdClass                         $model      GP/UT model
 * @param  int                              $entity     Entity
 * @param  string                           $mode       'create' or 'bind'
 * @param  int                              $target     Parent groupment for 'create' (0 = root), GP/UT to bind for 'bind'
 * @param  stdClass|null                    $link       Former link of the model in the entity, from digiboard_elementlibrary_fetch_links()
 * @param  array<int, stdClass>             $riskModels Risk models of the library
 * @param  array<int, array<int, stdClass>> $riskLinks  Applications of the risk models
 * @return array{result: int, unshared: int}            result 1 if OK, < 0 on error with the error in the messages
 */
function digiboard_elementlibrary_apply(DoliDB $db, User $user, stdClass $model, int $entity, string $mode, int $target, ?stdClass $link, array $riskModels, array $riskLinks): array
{
    global $conf, $langs;

    dol_include_once('/digiriskdolibarr/class/digiriskelement.class.php');
    dol_include_once('/digiriskdolibarr/class/riskanalysis/risk.class.php');

    $element = new DigiriskElement($db);
    $origin  = $mode === 'bind' ? 'bound' : 'created';

    if ($mode === 'bind') {
        if ($element->fetch($target) <= 0 || (int) $element->entity !== $entity || (int) $element->status !== DigiriskElement::STATUS_VALIDATED || $element->element_type !== $model->element_type) {
            setEventMessages($langs->trans('ElementLibraryBindNotFound', $target), null, 'errors');
            return ['result' => -1, 'unshared' => 0];
        }
    } elseif ($link && $link->origin === 'created' && $link->ref !== '' && $element->fetch($link->fk_element) > 0 && (int) $element->status === DigiriskElement::STATUS_ARCHIVED) {
        // Withdrawn before: the same GP/UT comes back, with its risks, where it is asked for now
        $result = digiboard_elementlibrary_in_entity($db, $entity, function () use ($user, $element, $target) {
            if ($element->unarchive($user) <= 0) {
                return -1;
            }
            if ((int) $element->fk_parent !== $target) {
                $element->fk_parent = $target;
                return $element->update($user);
            }

            return 1;
        });
        if ($result <= 0) {
            setEventMessages($element->error, $element->errors, 'errors');
            return ['result' => -1, 'unshared' => 0];
        }
    } else {
        $elementId = digiboard_elementlibrary_create_element($db, $user, $model, $entity, $target);
        if ($elementId <= 0 || $element->fetch($elementId) <= 0) {
            return ['result' => -1, 'unshared' => 0];
        }
    }

    // What binding replaces in the GP/UT, given back when the model is withdrawn from it; its imports follow with the risks
    $former = 'former_label = NULL, former_description = NULL, former_imports = NULL';
    $values = 'NULL, NULL';
    if ($mode === 'bind') {
        $label       = "'" . $db->escape((string) $element->label) . "'";
        $description = "'" . $db->escape((string) $element->description) . "'";
        $former      = 'former_label = ' . $label . ', former_description = ' . $description . ', former_imports = NULL';
        $values      = $label . ', ' . $description;
    }

    if (digiboard_elementlibrary_sync_element($db, $user, $model, $element) < 0) {
        return ['result' => -1, 'unshared' => 0];
    }

    // The link: a GP/UT belongs to one model, a former link of the same GP/UT to another model goes
    $db->query('DELETE FROM ' . MAIN_DB_PREFIX . 'digiboard_elementlibrary_element WHERE fk_element = ' . (int) $element->id . ' AND fk_elementlibrary <> ' . (int) $model->rowid);
    if ($link && $link->fk_element !== (int) $element->id) {
        $db->query('DELETE FROM ' . MAIN_DB_PREFIX . 'digiboard_elementlibrary_element WHERE rowid = ' . (int) $link->rowid);
        $link = null;
    }
    if ($link) {
        $sql  = 'UPDATE ' . MAIN_DB_PREFIX . "digiboard_elementlibrary_element SET applied = 1, origin = '" . $origin . "', " . $former . ',';
        $sql .= " date_sync = '" . $db->idate(dol_now()) . "', fk_user_modif = " . (int) $user->id . ' WHERE rowid = ' . (int) $link->rowid;
    } else {
        $sql  = 'INSERT INTO ' . MAIN_DB_PREFIX . 'digiboard_elementlibrary_element (entity, date_creation, fk_elementlibrary, element_entity, fk_element, origin, applied, date_sync, former_label, former_description, fk_user_creat)';
        $sql .= ' VALUES (' . (int) $conf->entity . ", '" . $db->idate(dol_now()) . "', " . (int) $model->rowid . ', ' . $entity . ', ' . (int) $element->id . ", '" . $origin . "', 1, '" . $db->idate(dol_now()) . "', " . $values . ', ' . (int) $user->id . ')';
    }
    if (!$db->query($sql)) {
        setEventMessages($db->lasterror(), null, 'errors');
        return ['result' => -1, 'unshared' => 0];
    }

    $counts = digiboard_elementlibrary_apply_risks($db, $user, $model, $entity, (int) $element->id, $riskModels, $riskLinks);

    return ['result' => $counts['errors'] > 0 ? -1 : 1, 'unshared' => $counts['unshared']];
}

/**
 * Give a bound GP/UT back what binding it took: its label, its description and its imports of shared risks
 *
 * A label or a description changed in the GP/UT since, no longer the one of the model, stays. An import whose risk is
 * gone or archived since does not come back.
 *
 * @param  DoliDB          $db      Database handler
 * @param  User            $user    User applying the library
 * @param  stdClass        $model   GP/UT model
 * @param  stdClass        $link    Link of the model to the GP/UT, from digiboard_elementlibrary_fetch_links()
 * @param  DigiriskElement $element GP/UT
 * @return int                      Imports given back, < 0 on error
 */
function digiboard_elementlibrary_give_back(DoliDB $db, User $user, stdClass $model, stdClass $link, DigiriskElement $element): int
{
    $former = [];
    foreach (['label' => $link->former_label, 'description' => $link->former_description] as $field => $value) {
        if ($value !== null && (string) $element->$field === (string) $model->$field && (string) $element->$field !== (string) $value) {
            $former[$field] = (string) $value;
        }
    }
    if (!empty($former)) {
        $result = digiboard_elementlibrary_in_entity($db, (int) $element->entity, function () use ($user, $element, $former) {
            foreach ($former as $field => $value) {
                $element->$field = $value;
            }

            return $element->update($user);
        });
        if ($result <= 0) {
            setEventMessages($element->error, $element->errors, 'errors');
            return -1;
        }
    }

    $imports = array_filter(array_map('intval', explode(',', (string) $link->former_imports)));
    if (empty($imports)) {
        return 0;
    }

    $sql   = 'INSERT INTO ' . MAIN_DB_PREFIX . 'element_element (fk_source, sourcetype, fk_target, targettype)';
    $sql  .= " SELECT r.rowid, 'digiriskdolibarr_risk', " . (int) $element->id . ", 'digiriskdolibarr_digiriskelement'";
    $sql  .= ' FROM ' . MAIN_DB_PREFIX . 'digiriskdolibarr_risk r WHERE r.status = 1 AND r.rowid IN (' . implode(',', $imports) . ')';
    $sql  .= ' AND NOT EXISTS (SELECT ee.rowid FROM ' . MAIN_DB_PREFIX . "element_element ee WHERE ee.sourcetype = 'digiriskdolibarr_risk'";
    $sql  .= " AND ee.targettype = 'digiriskdolibarr_digiriskelement' AND ee.fk_source = r.rowid AND ee.fk_target = " . (int) $element->id . ')';
    $resql = $db->query($sql);
    if (!$resql) {
        setEventMessages($db->lasterror(), null, 'errors');
        return -1;
    }

    return (int) $db->affected_rows($resql);
}

/**
 * Withdraw a GP/UT model from an entity: its risks are archived; the GP/UT it created is archived too and kept to be
 * restored, the GP/UT it bound stays and gets back what binding took from it
 *
 * @param  DoliDB                           $db        Database handler
 * @param  User                             $user      User applying the library
 * @param  stdClass                         $model     GP/UT model
 * @param  stdClass                         $link      Link of the model in the entity
 * @param  array<int, array<int, stdClass>> $riskLinks Applications of the risk models
 * @return int                                         Imports of shared risks given back, < 0 on error
 */
function digiboard_elementlibrary_withdraw(DoliDB $db, User $user, stdClass $model, stdClass $link, array $riskLinks): int
{
    dol_include_once('/digiriskdolibarr/class/digiriskelement.class.php');
    dol_include_once('/digiriskdolibarr/class/riskanalysis/risk.class.php');

    if (digiboard_elementlibrary_withdraw_risks($db, $user, array_keys($model->risks), $link->fk_element, $riskLinks) < 0) {
        return -1;
    }

    $reshared = 0;
    $element  = new DigiriskElement($db);
    if ($element->fetch($link->fk_element) > 0 && (int) $element->status === DigiriskElement::STATUS_VALIDATED) {
        if ($link->origin === 'created') {
            $result = digiboard_elementlibrary_in_entity($db, (int) $element->entity, function () use ($user, $element) {
                return $element->archive($user);
            });
            if ($result <= 0) {
                setEventMessages($element->error, $element->errors, 'errors');
                return -1;
            }
        } else {
            $reshared = digiboard_elementlibrary_give_back($db, $user, $model, $link, $element);
            if ($reshared < 0) {
                return -1;
            }
        }
    }

    return $db->query('UPDATE ' . MAIN_DB_PREFIX . 'digiboard_elementlibrary_element SET applied = 0, fk_user_modif = ' . (int) $user->id . ' WHERE rowid = ' . (int) $link->rowid) ? $reshared : -1;
}

/**
 * Change the GP/UT a model has in an entity, all or nothing: a batch cut short leaves no entity half done
 *
 * @param  DoliDB                           $db         Database handler
 * @param  User                             $user       User applying the library
 * @param  stdClass                         $model      GP/UT model
 * @param  int                              $entity     Entity
 * @param  string                           $mode       'create', 'bind' or 'withdraw'
 * @param  int                              $target     Parent groupment for 'create' (0 = root), GP/UT to bind for 'bind'
 * @param  stdClass|null                    $link       Link of the model in the entity, from digiboard_elementlibrary_fetch_links()
 * @param  array<int, stdClass>             $riskModels Risk models of the library
 * @param  array<int, array<int, stdClass>> $riskLinks  Applications of the risk models
 * @return array{result: int, unshared: int, reshared: int} result 1 if OK, < 0 on error with the error in the messages;
 *                                                          imports of shared risks withdrawn, and given back
 */
function digiboard_elementlibrary_change(DoliDB $db, User $user, stdClass $model, int $entity, string $mode, int $target, ?stdClass $link, array $riskModels, array $riskLinks): array
{
    $result   = ['result' => 1, 'unshared' => 0];
    $reshared = 0;

    $db->begin();

    if ($link && $link->applied) {
        // Withdrawn, or another GP/UT of the entity takes the place of the one linked so far
        $reshared         = digiboard_elementlibrary_withdraw($db, $user, $model, $link, $riskLinks);
        $result['result'] = $reshared < 0 ? -1 : 1;
        $link->applied    = 0;
        // Its risks were just archived: the same GP/UT restored below must see them so, to restore them too
        $riskLinks = $mode === 'withdraw' ? $riskLinks : digiboard_risklibrary_fetch_links($db);
    }
    if ($result['result'] > 0 && $mode !== 'withdraw') {
        $result = digiboard_elementlibrary_apply($db, $user, $model, $entity, $mode, $target, $link, $riskModels, $riskLinks);
    }

    if ($result['result'] <= 0) {
        $db->rollback();
        return ['result' => -1, 'unshared' => 0, 'reshared' => 0];
    }
    $db->commit();

    return $result + ['reshared' => $reshared];
}

/**
 * Report a change of a GP/UT model on its GP/UT: label and description, risk models added and withdrawn
 *
 * A GP/UT already up to date is left as is: the same batch can be sent again.
 *
 * @param  DoliDB          $db           Database handler
 * @param  User            $user         User changing the model
 * @param  stdClass        $model        Model as saved, with its risk models
 * @param  array<int>      $removedRisks Risk models the model no longer carries
 * @param  array<int>|null $elementIds   GP/UT to update, null for all those linked to the model
 * @param  float           $deadline     Time to stop at, once a GP/UT is done, 0 to go to the end
 * @return array{updated: int, errors: int, total: int, left: array<int>} GP/UT updated, in error, to update, left to update
 */
function digiboard_elementlibrary_propagate(DoliDB $db, User $user, stdClass $model, array $removedRisks, ?array $elementIds = null, float $deadline = 0): array
{
    dol_include_once('/digiriskdolibarr/class/digiriskelement.class.php');
    dol_include_once('/digiriskdolibarr/class/riskanalysis/risk.class.php');
    dol_include_once('/digiriskdolibarr/class/riskanalysis/riskassessment.class.php');

    $counts     = ['updated' => 0, 'errors' => 0];
    $riskModels = digiboard_risklibrary_fetch_all($db);
    $riskLinks  = digiboard_risklibrary_fetch_links($db);
    $links      = [];
    foreach (digiboard_elementlibrary_fetch_links($db)[(int) $model->rowid] ?? [] as $link) {
        if ($link->applied && ($elementIds === null || in_array($link->fk_element, $elementIds, true))) {
            $links[$link->fk_element] = $link;
        }
    }
    $total = count($links);

    foreach ($links as $elementId => $link) {
        if ($deadline > 0 && count($links) < $total && microtime(true) >= $deadline) {
            break;
        }
        unset($links[$elementId]);

        $element = new DigiriskElement($db);
        if ($element->fetch($elementId) <= 0 || (int) $element->status !== DigiriskElement::STATUS_VALIDATED) {
            continue;
        }

        $db->begin();
        $changed = digiboard_elementlibrary_sync_element($db, $user, $model, $element);
        $risks   = digiboard_elementlibrary_apply_risks($db, $user, $model, (int) $element->entity, (int) $element->id, $riskModels, $riskLinks);
        $removed = digiboard_elementlibrary_withdraw_risks($db, $user, $removedRisks, (int) $element->id, $riskLinks);
        if ($changed < 0 || $risks['errors'] > 0 || $removed < 0) {
            $db->rollback();
            $counts['errors']++;
            continue;
        }

        $db->query('UPDATE ' . MAIN_DB_PREFIX . "digiboard_elementlibrary_element SET date_sync = '" . $db->idate(dol_now()) . "' WHERE rowid = " . (int) $link->rowid);
        $db->commit();
        $counts['updated'] += ($changed + $risks['applied'] + $risks['unshared'] + $removed) > 0 ? 1 : 0;
    }

    return $counts + ['total' => $total, 'left' => array_keys($links)];
}

/**
 * Save a GP/UT model with its risk models
 *
 * @param  DoliDB          $db       Database handler
 * @param  User            $user     User saving the model
 * @param  stdClass|null   $previous Model to update, null to create one
 * @param  array{ref: string, element_type: string, label: string, description: string, source_entity?: int, fk_source_element?: int} $values Values
 * @param  array<int, int> $risks    Risk models it must carry, source risk (0 if none) by risk model ID
 * @return array{id: int, removed: array<int>} ID of the model (<= 0 on error), risk models it no longer carries
 */
function digiboard_elementlibrary_save_with_risks(DoliDB $db, User $user, ?stdClass $previous, array $values, array $risks): array
{
    $values['description'] = str_replace(["\r\n", "\r"], "\n", $values['description']);

    $db->begin();
    $modelId = digiboard_elementlibrary_save($db, $user, $previous, $values);
    $plan    = $modelId > 0 ? digiboard_elementlibrary_save_risks($db, $modelId, $previous ? $previous->risks : [], $risks) : -1;
    if (!is_array($plan)) {
        $db->rollback();
        return ['id' => -1, 'removed' => []];
    }
    $db->commit();

    return ['id' => $modelId, 'removed' => $plan['removed']];
}

/**
 * Check the values of a GP/UT model before saving it
 *
 * @param  array<int, stdClass> $models  GP/UT models, to keep the codes unique
 * @param  int                  $modelId Model being updated, 0 for a new one
 * @param  array{ref: string, element_type: string, label: string, description: string} $values Values
 * @return array<string>                 Errors, translated
 */
function digiboard_elementlibrary_check(array $models, int $modelId, array $values): array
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
    if (!in_array($values['element_type'], ['groupment', 'workunit'], true)) {
        $errors[] = $langs->trans('ErrorFieldRequired', $langs->transnoentities('ElementLibraryType'));
    }

    return $errors;
}

/**
 * Import the GP/UT under a groupment of any entity as GP/UT models, their risks as risk models of #149
 *
 * Each GP/UT right under the groupment gives a model of the same type, label and description; each of its active risks a
 * risk model with its category, description, cotation and the labels of its tasks as action plan. The model remembers the
 * GP/UT and the risks it came from: the GP/UT that imported their shared risks are then proposed for binding.
 *
 * Once imported, a model is managed in the library: importing again leaves it as it is and only adds the new GP/UT.
 *
 * @param  DoliDB                           $db          Database handler
 * @param  User                             $user        User importing
 * @param  int                              $groupmentId Groupment whose children are imported
 * @param  array<int, array<string, mixed>> $categories  Danger categories
 * @return array{models: int, kept: int, risks: int, errors: array<string>} GP/UT models created, GP/UT already in the
 *                                                                           library, risk models created, errors
 */
function digiboard_elementlibrary_import_groupment(DoliDB $db, User $user, int $groupmentId, array $categories): array
{
    global $langs;

    dol_include_once('/digiriskdolibarr/class/digiriskelement.class.php');

    $report    = ['models' => 0, 'kept' => 0, 'risks' => 0, 'errors' => []];
    $groupment = new DigiriskElement($db);
    if ($groupment->fetch($groupmentId) <= 0 || $groupment->element_type !== 'groupment') {
        $report['errors'][] = $langs->trans('ErrorRecordNotFound');
        return $report;
    }
    $entity = (int) $groupment->entity;
    $prefix = 'E' . $entity . '-';

    // The GP/UT that gave a model already, or whose code is taken by one
    $knownSources = [];
    $knownRefs    = [];
    foreach (digiboard_elementlibrary_fetch_all($db) as $model) {
        $knownSources[$model->fk_source_element] = true;
        $knownRefs[dol_strtolower($model->ref)]  = true;
    }

    $children = [];
    $sql      = 'SELECT rowid, ref, label, description, element_type FROM ' . MAIN_DB_PREFIX . 'digiriskdolibarr_digiriskelement';
    $sql     .= ' WHERE fk_parent = ' . (int) $groupment->id . ' AND entity = ' . $entity . ' AND status = 1 ORDER BY ranks ASC, rowid ASC';
    $resql    = $db->query($sql);
    while ($resql && ($obj = $db->fetch_object($resql))) {
        if (isset($knownSources[(int) $obj->rowid]) || isset($knownRefs[dol_strtolower($prefix . $obj->ref)])) {
            $report['kept']++;
        } else {
            $children[(int) $obj->rowid] = $obj;
        }
    }
    if (empty($children)) {
        return $report;
    }

    // Their active risks, with the cotation of their current assessment and the labels of their tasks
    $risks = [];
    $sql   = 'SELECT r.rowid, r.ref, r.fk_element, r.category, r.description, ra.cotation FROM ' . MAIN_DB_PREFIX . 'digiriskdolibarr_risk r';
    $sql  .= ' LEFT JOIN ' . MAIN_DB_PREFIX . 'digiriskdolibarr_riskassessment ra ON ra.fk_risk = r.rowid AND ra.status = 1';
    $sql  .= " WHERE r.fk_element IN (" . implode(',', array_keys($children)) . ") AND r.status = 1 AND r.type = 'risk'";
    $sql  .= ' ORDER BY r.rowid ASC';
    $resql = $db->query($sql);
    while ($resql && ($obj = $db->fetch_object($resql))) {
        $obj->tasks                 = [];
        $risks[(int) $obj->rowid] = $obj;
    }
    if (!empty($risks)) {
        $sql   = 'SELECT t.label, ef.fk_risk FROM ' . MAIN_DB_PREFIX . 'projet_task t';
        $sql  .= ' INNER JOIN ' . MAIN_DB_PREFIX . 'projet_task_extrafields ef ON ef.fk_object = t.rowid';
        $sql  .= ' WHERE ef.fk_risk IN (' . implode(',', array_keys($risks)) . ') ORDER BY t.rowid ASC';
        $resql = $db->query($sql);
        while ($resql && ($obj = $db->fetch_object($resql))) {
            $risks[(int) $obj->fk_risk]->tasks[] = dol_trunc(trim((string) $obj->label), 255, 'right', 'UTF-8', 1);
        }
    }

    // The risk models: one of the same code is left as the library has it, as the GP/UT are
    $riskModels = digiboard_risklibrary_fetch_all($db);
    $byRef      = [];
    foreach ($riskModels as $riskModel) {
        $byRef[dol_strtolower($riskModel->ref)] = $riskModel->rowid;
    }
    $riskModelOf = [];
    foreach ($risks as $riskId => $risk) {
        $ref = $prefix . $risk->ref;
        if (isset($byRef[dol_strtolower($ref)])) {
            $riskModelOf[$riskId] = $byRef[dol_strtolower($ref)];
            continue;
        }

        $description = trim(dol_string_nohtmltag((string) $risk->description, 0));
        $firstLine   = trim((string) strtok($description, "\n"));
        $category    = (int) $risk->category;
        $values      = [
            'ref'         => $ref,
            'label'       => dol_trunc($firstLine !== '' ? $firstLine : (string) ($categories[$category]['name'] ?? $risk->ref), 120, 'right', 'UTF-8', 1),
            'category'    => $category,
            'description' => $description,
            'cotation'    => (int) $risk->cotation,
        ];

        $errors = digiboard_risklibrary_check($riskModels, $categories, 0, $values);
        if (!empty($errors)) {
            $report['errors'][] = $risk->ref . ' : ' . implode(', ', $errors);
            continue;
        }
        $result = digiboard_risklibrary_save_and_propagate($db, $user, null, $values, [], array_values(array_unique(array_filter($risk->tasks))));
        if ($result['id'] <= 0) {
            $report['errors'][] = $risk->ref . ' : ' . $db->lasterror();
            continue;
        }
        $riskModelOf[$riskId] = $result['id'];
        $report['risks']++;
    }

    foreach ($children as $childId => $child) {
        $childRisks = [];
        foreach ($risks as $riskId => $risk) {
            if ((int) $risk->fk_element === $childId && isset($riskModelOf[$riskId])) {
                $childRisks[$riskModelOf[$riskId]] = $riskId;
            }
        }

        $values = [
            'ref'               => $prefix . $child->ref,
            'element_type'      => (string) $child->element_type,
            'label'             => (string) $child->label,
            'description'       => (string) $child->description,
            'source_entity'     => $entity,
            'fk_source_element' => $childId,
        ];
        if (digiboard_elementlibrary_save_with_risks($db, $user, null, $values, $childRisks)['id'] <= 0) {
            $report['errors'][] = $child->ref . ' : ' . $db->lasterror();
            continue;
        }
        $report['models']++;
    }

    return $report;
}
