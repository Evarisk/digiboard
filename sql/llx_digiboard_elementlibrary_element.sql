-- Copyright (C) 2026 EVARISK <technique@evarisk.com>
--
-- This program is free software: you can redistribute it and/or modify
-- it under the terms of the GNU General Public License as published by
-- the Free Software Foundation, either version 3 of the License, or
-- (at your option) any later version.
--
-- This program is distributed in the hope that it will be useful,
-- but WITHOUT ANY WARRANTY; without even the implied warranty of
-- MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
-- GNU General Public License for more details.
--
-- You should have received a copy of the GNU General Public License
-- along with this program.  If not, see https://www.gnu.org/licenses/.

-- Application d'un modele de GP/UT a une entite (#155) : fk_element est le GP/UT de l'entite (element_entity), cree par
-- la bibliotheque (origin = created) ou rattache parce qu'il existait deja (origin = bound). applied = 0 quand l'entite
-- a ete retiree : le GP/UT cree est archive et garde pour etre restaure, le GP/UT rattache reste.
-- former_* : ce que le rattachement a remplace ou retire dans le GP/UT (libelle, description, risques dont l'import
-- partage est parti), qui lui est rendu au retrait (#166). Un GP/UT n'est lie qu'a un modele. entity = entite qui
-- pilote la bibliotheque.
CREATE TABLE llx_digiboard_elementlibrary_element(
  rowid              integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
  entity             integer DEFAULT 1 NOT NULL,
  date_creation      datetime NOT NULL,
  tms                timestamp DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  fk_elementlibrary  integer NOT NULL,
  element_entity     integer NOT NULL,
  fk_element         integer NOT NULL,
  origin             varchar(16) DEFAULT 'created' NOT NULL,
  applied            smallint DEFAULT 1 NOT NULL,
  date_sync          datetime,
  former_label       varchar(255),
  former_description text,
  former_imports     text,
  fk_user_creat      integer NOT NULL,
  fk_user_modif      integer
) ENGINE=innodb;
