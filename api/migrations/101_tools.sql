-- Narzędzia (zakładka „Maszyny” → „Narzędzia”): numery, typ, gniazdowość i wymiary. Żadne pole nie jest wymagane.
CREATE TABLE IF NOT EXISTS tools (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  number_1 TEXT,
  number_2 TEXT,
  tool_type TEXT,
  nests_count INTEGER,
  width_mm REAL,
  depth_mm REAL,
  height_mm REAL,
  weight_kg REAL,
  notes TEXT,
  created_at TEXT NOT NULL DEFAULT (datetime('now')),
  updated_at TEXT NOT NULL DEFAULT (datetime('now'))
);

CREATE INDEX IF NOT EXISTS idx_tools_type ON tools(tool_type);
