-- Внешний автор 1С хранится без выдуманной почты и без локального входа.
ALTER TABLE users MODIFY COLUMN email VARCHAR(254) NULL;

-- Только профили, созданные этим source+UUID, могут получать обновления display name от 1С.
-- Все прежние/операторские привязки сохраняются с origin_owned=false.
ALTER TABLE onec_teacher_identities ADD COLUMN IF NOT EXISTS origin_owned BOOLEAN NOT NULL DEFAULT FALSE;
