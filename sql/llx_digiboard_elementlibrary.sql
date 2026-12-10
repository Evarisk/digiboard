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

-- Modele de GP/UT de la bibliotheque partagee (#155) : un GP ou une UT generique, gere une fois depuis DigiBoard,
-- avec les modeles de risque de #149 qu'il porte (llx_digiboard_elementlibrary_risk). Applique a une entite, il y cree
-- un vrai GP/UT ou y rattache celui qui existe (llx_digiboard_elementlibrary_element) ; son libelle et sa description
-- s'imposent a tous ces GP/UT. fk_source_element : le GP/UT d'origine quand le modele vient d'un import, qui sert a
-- reperer les GP/UT des sites qui en ont importe les risques partages. entity = entite qui pilote la bibliotheque.
CREATE TABLE llx_digiboard_elementlibrary(
  rowid              integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
  entity             integer DEFAULT 1 NOT NULL,
  ref                varchar(128) NOT NULL,
  date_creation      datetime NOT NULL,
  tms                timestamp DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  element_type       varchar(50) DEFAULT 'workunit' NOT NULL,
  label              varchar(255) NOT NULL,
  description        text,
  source_entity      integer,
  fk_source_element  integer,
  fk_user_creat      integer NOT NULL,
  fk_user_modif      integer
) ENGINE=innodb;
