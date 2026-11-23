-- Słownik statusów projektów (jak typy maszyn): własne statusy, kolejność i domyślne włączanie w kalkulatorze.
CREATE TABLE IF NOT EXISTS project_statuses (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  code TEXT NOT NULL UNIQUE COLLATE NOCASE,
  name TEXT NOT NULL,
  sort_order INTEGER NOT NULL DEFAULT 0,
  is_system INTEGER NOT NULL DEFAULT 0,
  default_in_calculator INTEGER NOT NULL DEFAULT 0
);

INSERT OR IGNORE INTO project_statuses (code, name, sort_order, is_system, default_in_calculator) VALUES
  ('active', 'Aktywny', 1, 1, 0),
  ('inactive', 'Nieaktywny', 2, 1, 0),
  ('RFQ', 'RFQ', 3, 1, 1);

-- Usunięcie ograniczenia CHECK (status IN ('active','inactive','RFQ')), żeby projekt mógł mieć własny status.
PRAGMA foreign_keys = OFF;
BEGIN TRANSACTION;

CREATE TABLE projects_new (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  client TEXT NOT NULL,
  name TEXT NOT NULL,
  sop TEXT NOT NULL,
  eop TEXT NOT NULL,
  status TEXT NOT NULL DEFAULT 'active',
  eop_extension TEXT,
  eop_original TEXT
);

INSERT INTO projects_new (id, client, name, sop, eop, status, eop_extension, eop_original)
SELECT id, client, name, sop, eop, status, eop_extension, eop_original FROM projects;

UPDATE sqlite_sequence
SET seq = MAX(seq, COALESCE((SELECT seq FROM sqlite_sequence WHERE name = 'projects'), 0))
WHERE name = 'projects_new';

DROP TABLE projects;
ALTER TABLE projects_new RENAME TO projects;

COMMIT;
PRAGMA foreign_keys = ON;
