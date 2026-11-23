-- Kolory segmentu „projekty inne niż aktywne” na słupkowych wykresach wizualizacji danych
-- (osobno dla serii produkcyjnej i kontraktowej). Domyślnie jak dotychczas dla RFQ.
ALTER TABLE project_statuses ADD COLUMN chart_color_prod TEXT NOT NULL DEFAULT '#B8C400';
ALTER TABLE project_statuses ADD COLUMN chart_color_contract TEXT NOT NULL DEFAULT '#F59B47';
