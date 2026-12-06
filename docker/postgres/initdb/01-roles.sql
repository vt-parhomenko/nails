-- Ролі БД і права на схему робочої БД nails (арх. 5.1).
--
-- Виконується один раз, коли кластер ініціалізується на порожньому томі: docker-entrypoint
-- запускає файли з /docker-entrypoint-initdb.d через psql від суперкористувача (POSTGRES_USER).
-- Скрипт монтують compose.yaml, compose.dev.yaml і compose.ci.yaml. Ролі створюються тут, а не міграціями.
--
-- Паролі ролей беруться зі змінних оточення контейнера postgres (env/postgres.env):
--   NAILS_MIGRATOR_PASSWORD, NAILS_APP_PASSWORD, NAILS_OPS_PASSWORD.
-- Без них ініціалізація падає, а контейнер не стартує. Після ініціалізації змінні можна прибрати з env-файлу.
--
-- Ролі:
--   nails_migrator — власник схеми й усіх об'єктів, DDL (міграції), BYPASSRLS;
--   nails_app      — рантайм застосунку: лише DML, підпадає під RLS;
--   nails_ops      — міжтенантні операції консолі (арх. 5.5): DML без DDL, BYPASSRLS.
-- TRUNCATE і REFERENCES рантайм-ролям не видаються: на ці операції RLS не діє.

\set ON_ERROR_STOP on

\getenv migrator_pw NAILS_MIGRATOR_PASSWORD
\getenv app_pw NAILS_APP_PASSWORD
\getenv ops_pw NAILS_OPS_PASSWORD

\if :{?migrator_pw}
\else
  \set migrator_pw ''
\endif
\if :{?app_pw}
\else
  \set app_pw ''
\endif
\if :{?ops_pw}
\else
  \set ops_pw ''
\endif

SELECT (:'migrator_pw' = '' OR :'app_pw' = '' OR :'ops_pw' = '') AS nails_missing_password \gset
\if :nails_missing_password
  DO $$ BEGIN
    RAISE EXCEPTION 'NAILS_MIGRATOR_PASSWORD, NAILS_APP_PASSWORD and NAILS_OPS_PASSWORD must be set';
  END $$;
\endif

CREATE ROLE nails_migrator LOGIN PASSWORD :'migrator_pw' NOSUPERUSER NOCREATEDB NOCREATEROLE BYPASSRLS;
CREATE ROLE nails_app      LOGIN PASSWORD :'app_pw'      NOSUPERUSER NOCREATEDB NOCREATEROLE NOBYPASSRLS NOINHERIT;
CREATE ROLE nails_ops      LOGIN PASSWORD :'ops_pw'      NOSUPERUSER NOCREATEDB NOCREATEROLE BYPASSRLS NOINHERIT;

ALTER ROLE nails_app SET statement_timeout = '15s';
ALTER ROLE nails_app SET idle_in_transaction_session_timeout = '30s';
ALTER ROLE nails_migrator SET lock_timeout = '5s';

-- Робоча БД. Якщо POSTGRES_DB=nails, entrypoint уже створив її від імені суперкористувача:
-- тоді лише передаємо власність мігратору.
SELECT 'CREATE DATABASE nails OWNER nails_migrator'
 WHERE NOT EXISTS (SELECT FROM pg_database WHERE datname = 'nails') \gexec
ALTER DATABASE nails OWNER TO nails_migrator;

\connect nails

ALTER SCHEMA public OWNER TO nails_migrator;
REVOKE ALL ON SCHEMA public FROM PUBLIC;
GRANT USAGE ON SCHEMA public TO nails_app, nails_ops;

-- Права на всі майбутні таблиці й послідовності, які створить мігратор.
ALTER DEFAULT PRIVILEGES FOR ROLE nails_migrator IN SCHEMA public
  GRANT SELECT, INSERT, UPDATE, DELETE ON TABLES TO nails_app, nails_ops;
ALTER DEFAULT PRIVILEGES FOR ROLE nails_migrator IN SCHEMA public
  GRANT USAGE, SELECT ON SEQUENCES TO nails_app, nails_ops;

-- Функції виконуються лише за явним GRANT EXECUTE. Тут навмисно без IN SCHEMA: право PUBLIC на EXECUTE
-- глобальне, а глобальні права за замовчуванням не можна відкликати на рівні окремої схеми
-- (документація ALTER DEFAULT PRIVILEGES). Варіант з IN SCHEMA public нічого б не змінив.
ALTER DEFAULT PRIVILEGES FOR ROLE nails_migrator REVOKE EXECUTE ON FUNCTIONS FROM PUBLIC;
