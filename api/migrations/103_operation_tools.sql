-- Narzędzia przypisane do operacji (0..n na operację; przypisanie nieobowiązkowe).
CREATE TABLE IF NOT EXISTS operation_tools (
  operation_id INTEGER NOT NULL REFERENCES operations(id) ON DELETE CASCADE,
  tool_id INTEGER NOT NULL REFERENCES tools(id) ON DELETE CASCADE,
  PRIMARY KEY (operation_id, tool_id)
);

CREATE INDEX IF NOT EXISTS idx_operation_tools_tool ON operation_tools(tool_id);
