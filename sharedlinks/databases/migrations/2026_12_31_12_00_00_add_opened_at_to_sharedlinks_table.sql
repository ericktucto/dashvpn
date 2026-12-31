-- once: el link solo se abre una vez. opened_at: cuándo se abrió por primera vez.
ALTER TABLE sharedlinks ADD COLUMN once BOOLEAN NOT NULL DEFAULT 0;
ALTER TABLE sharedlinks ADD COLUMN opened_at TIMESTAMP NULL;
