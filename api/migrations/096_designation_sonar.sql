-- SONAR: kod części oraz udział wolumenu (w %) przypisane do detalu z katalogu.
ALTER TABLE part_designations ADD COLUMN sonar_part_code TEXT;
ALTER TABLE part_designations ADD COLUMN sonar_volume_share REAL;
