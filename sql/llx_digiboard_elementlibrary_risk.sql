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

-- Modele de risque (#149) porte par un modele de GP/UT (#155) : il est applique a chaque GP/UT lie au modele.
-- fk_source_risk : le risque d'origine quand le lien vient d'un import ; son import en risque partage sur un GP/UT
-- rattache est retire quand la copie de la bibliotheque y arrive, pour ne pas le compter deux fois.
CREATE TABLE llx_digiboard_elementlibrary_risk(
  rowid               integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
  entity              integer DEFAULT 1 NOT NULL,
  date_creation       datetime NOT NULL,
  fk_elementlibrary   integer NOT NULL,
  fk_risklibrary      integer NOT NULL,
  fk_source_risk      integer
) ENGINE=innodb;
