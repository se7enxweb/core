-- First data of Exponential Platform Layouts for PostgreSQL.
-- The schema file of the package (tests/_fixtures/schema/schema.pgsql.sql) has the tables only.

CREATE TABLE IF NOT EXISTS "nglayouts_migration_versions" (
  "version" varchar(191) NOT NULL,
  "executed_at" timestamp(0) without time zone DEFAULT NULL,
  "execution_time" integer DEFAULT NULL,
  PRIMARY KEY ("version")
);

INSERT INTO "nglayouts_migration_versions" ("version", "executed_at", "execution_time") VALUES ('Netgen\Layouts\Migrations\Doctrine\Version000700', CURRENT_TIMESTAMP, NULL) ON CONFLICT DO NOTHING;
INSERT INTO "nglayouts_migration_versions" ("version", "executed_at", "execution_time") VALUES ('Netgen\Layouts\Migrations\Doctrine\Version000800', CURRENT_TIMESTAMP, NULL) ON CONFLICT DO NOTHING;
INSERT INTO "nglayouts_migration_versions" ("version", "executed_at", "execution_time") VALUES ('Netgen\Layouts\Migrations\Doctrine\Version000900', CURRENT_TIMESTAMP, NULL) ON CONFLICT DO NOTHING;
INSERT INTO "nglayouts_migration_versions" ("version", "executed_at", "execution_time") VALUES ('Netgen\Layouts\Migrations\Doctrine\Version001000', CURRENT_TIMESTAMP, NULL) ON CONFLICT DO NOTHING;
INSERT INTO "nglayouts_migration_versions" ("version", "executed_at", "execution_time") VALUES ('Netgen\Layouts\Migrations\Doctrine\Version001100', CURRENT_TIMESTAMP, NULL) ON CONFLICT DO NOTHING;
INSERT INTO "nglayouts_migration_versions" ("version", "executed_at", "execution_time") VALUES ('Netgen\Layouts\Migrations\Doctrine\Version001200', CURRENT_TIMESTAMP, NULL) ON CONFLICT DO NOTHING;
INSERT INTO "nglayouts_migration_versions" ("version", "executed_at", "execution_time") VALUES ('Netgen\Layouts\Migrations\Doctrine\Version001300', CURRENT_TIMESTAMP, NULL) ON CONFLICT DO NOTHING;
INSERT INTO "nglayouts_migration_versions" ("version", "executed_at", "execution_time") VALUES ('Netgen\Layouts\Migrations\Doctrine\Version010000', CURRENT_TIMESTAMP, NULL) ON CONFLICT DO NOTHING;
INSERT INTO "nglayouts_migration_versions" ("version", "executed_at", "execution_time") VALUES ('Netgen\Layouts\Migrations\Doctrine\Version010200', CURRENT_TIMESTAMP, NULL) ON CONFLICT DO NOTHING;
INSERT INTO "nglayouts_migration_versions" ("version", "executed_at", "execution_time") VALUES ('Netgen\Layouts\Migrations\Doctrine\Version010300', CURRENT_TIMESTAMP, NULL) ON CONFLICT DO NOTHING;

INSERT INTO "nglayouts_rule_group" ("id", "status", "uuid", "depth", "path", "parent_id", "name", "description") VALUES (1, 1, '00000000-0000-0000-0000-000000000000', 0, '/1/', NULL, 'Root', '') ON CONFLICT DO NOTHING;

INSERT INTO "nglayouts_rule_group_data" ("rule_group_id", "enabled", "priority") VALUES (1, true, 0) ON CONFLICT DO NOTHING;

SELECT setval('nglayouts_rule_group_id_seq', max(id)) FROM nglayouts_rule_group;
