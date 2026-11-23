-- Znacznik statusu na kafelku kalkulatora: kolor, róg i opis (max 3 znaki).
ALTER TABLE project_statuses ADD COLUMN badge_label TEXT NOT NULL DEFAULT '';
ALTER TABLE project_statuses ADD COLUMN badge_color TEXT NOT NULL DEFAULT '#A4C400';
ALTER TABLE project_statuses ADD COLUMN badge_position TEXT NOT NULL DEFAULT 'top-right';

-- RFQ wygląda jak dotychczas: zielony znaczek „RFQ” w prawym górnym rogu.
UPDATE project_statuses
SET badge_label = 'RFQ', badge_color = '#A4C400', badge_position = 'top-right'
WHERE LOWER(code) = 'rfq';
