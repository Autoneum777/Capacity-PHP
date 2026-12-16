-- Narzędzia: typ = faza procesu (lista rozwijana), opis, liczba referencji z narzędzia.
-- Kolumna tool_type zostaje jako dane historyczne (nieużywana przez aplikację).
ALTER TABLE tools ADD COLUMN phase_id INTEGER REFERENCES process_phases(id) ON DELETE SET NULL;
ALTER TABLE tools ADD COLUMN description TEXT;
ALTER TABLE tools ADD COLUMN references_count INTEGER;

UPDATE tools
   SET phase_id = (SELECT ph.id FROM process_phases ph WHERE LOWER(TRIM(ph.name)) = LOWER(TRIM(tools.tool_type)) LIMIT 1)
 WHERE tool_type IS NOT NULL AND TRIM(tool_type) <> '';

CREATE INDEX IF NOT EXISTS idx_tools_phase_id ON tools(phase_id);
