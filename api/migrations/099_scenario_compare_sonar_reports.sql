-- Scenariusz typu "porównanie": wartości z tego scenariusza (A) zestawiane z produkcją lub innym scenariuszem (B).
ALTER TABLE scenarios ADD COLUMN compare_mode TEXT;
ALTER TABLE scenarios ADD COLUMN compare_scenario_id INTEGER;
-- Scenariusz utworzony automatycznie (np. zrzut wolumenów sprzed importu SONAR).
ALTER TABLE scenarios ADD COLUMN is_auto INTEGER NOT NULL DEFAULT 0;

-- Raporty zapisywane przy imporcie wolumenów SONAR (widoczne w Administracja → Załączniki).
CREATE TABLE IF NOT EXISTS sonar_import_reports (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    batch TEXT NOT NULL,
    kind TEXT NOT NULL,
    description TEXT NOT NULL DEFAULT '',
    original_filename TEXT NOT NULL,
    stored_path TEXT NOT NULL,
    size_bytes INTEGER NOT NULL DEFAULT 0,
    created_at TEXT NOT NULL,
    created_by TEXT,
    auto_scenario_id INTEGER
);

CREATE INDEX IF NOT EXISTS idx_sonar_import_reports_batch ON sonar_import_reports(batch);
