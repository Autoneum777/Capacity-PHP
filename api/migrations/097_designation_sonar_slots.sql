-- Jedna referencja może mieć do czterech numerów SONAR (z udziałem wolumenu).
-- Pierwsza para jest w kolumnach sonar_part_code / sonar_volume_share.
ALTER TABLE part_designations ADD COLUMN sonar_part_code_2 TEXT;
ALTER TABLE part_designations ADD COLUMN sonar_volume_share_2 REAL;
ALTER TABLE part_designations ADD COLUMN sonar_part_code_3 TEXT;
ALTER TABLE part_designations ADD COLUMN sonar_volume_share_3 REAL;
ALTER TABLE part_designations ADD COLUMN sonar_part_code_4 TEXT;
ALTER TABLE part_designations ADD COLUMN sonar_volume_share_4 REAL;
