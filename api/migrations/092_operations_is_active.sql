-- Nieaktywna operacja zostaje w projekcie, ale nie wchodzi do obciążenia maszyn.
ALTER TABLE operations ADD COLUMN is_active INTEGER NOT NULL DEFAULT 1;
