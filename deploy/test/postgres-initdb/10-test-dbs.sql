-- Лише dev і CI (compose.dev.yaml, compose.ci.yaml). Виконується після docker/postgres/initdb/01-roles.sql.
--
-- Тестові БД — копії щойно створеної порожньої nails, тож мають того самого власника (nails_migrator),
-- ті самі права на схему й ті самі права за замовчуванням:
--   nails_test          — тести без --parallel (phpunit.xml примусово ставить DB_DATABASE=nails_test);
--   nails_test_template — порожній шаблон. Кожен процес pest --parallel створює з нього власну
--                         nails_test_<N> (tests/Support/TestDatabase.php). До шаблону ніхто не підключається.

\set ON_ERROR_STOP on

-- Копіювати можна лише БД, до якої немає підключень, тож переходимо з nails (POSTGRES_DB) у postgres.
\connect postgres

CREATE DATABASE nails_test OWNER nails_migrator TEMPLATE nails;
CREATE DATABASE nails_test_template OWNER nails_migrator TEMPLATE nails;
