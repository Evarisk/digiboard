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

-- The code of a model is its key, an import of the same GP/UT updates its model
ALTER TABLE llx_digiboard_elementlibrary ADD UNIQUE INDEX uk_digiboard_elementlibrary_ref (ref, entity);
ALTER TABLE llx_digiboard_elementlibrary ADD INDEX idx_digiboard_elementlibrary_fk_source_element (fk_source_element);
