-- Status detalu (katalog detali): nieaktywny detal zostaje w bazie i w projektach (z wolumenem i operacjami), ale nie obciaza capacity.
ALTER TABLE part_designations ADD COLUMN status TEXT NOT NULL DEFAULT 'active' CHECK (status IN ('active', 'inactive'));
