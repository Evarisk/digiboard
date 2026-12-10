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

-- Action du plan d'action d'un modele de la bibliotheque partagee (#149) : chaque risque cree depuis le modele
-- en recoit une tache (llx_digiboard_risklibrary_task), dont l'avancement reste propre au GP/UT.
CREATE TABLE llx_digiboard_risklibrary_action(
  rowid           integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
  entity          integer DEFAULT 1 NOT NULL,
  date_creation   datetime NOT NULL,
  tms             timestamp DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  fk_risklibrary  integer NOT NULL,
  label           varchar(255) NOT NULL,
  position        integer DEFAULT 0 NOT NULL,
  removed         smallint DEFAULT 0 NOT NULL,
  fk_user_creat   integer NOT NULL,
  fk_user_modif   integer
) ENGINE=innodb;
