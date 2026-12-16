-- Typ narzędzia (faza procesu) nadany automatycznie z fazy operacji (1) vs ustawiony ręcznie (0).
ALTER TABLE tools ADD COLUMN phase_auto INTEGER NOT NULL DEFAULT 0;
