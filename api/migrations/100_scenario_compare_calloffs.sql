-- Porównanie Call offs do Call offs: punkt wyjścia (wersja A) może być listą porównań Call offs,
-- a wersja B (compare_mode = 'calloff') — inną listą porównań Call offs.
ALTER TABLE scenarios ADD COLUMN base_call_off_comparison_id INTEGER;
ALTER TABLE scenarios ADD COLUMN compare_call_off_comparison_id INTEGER;
