CREATE TABLE IF NOT EXISTS exp_language (
    id BIGINT DEFAULT 0 NOT NULL,
    disabled INTEGER DEFAULT 0 NOT NULL,
    locale VARCHAR(20) DEFAULT '' NOT NULL,
    name VARCHAR(255) DEFAULT '' NOT NULL,
    PRIMARY KEY(id)
);
-- ibexa:sql-statement-separator
CREATE UNIQUE INDEX IF NOT EXISTS exp_language_locale ON exp_language (locale);
-- ibexa:sql-statement-separator
CREATE TABLE IF NOT EXISTS exp_content_translation (
    contentobject_id INTEGER DEFAULT 0 NOT NULL,
    version INTEGER DEFAULT 0 NOT NULL,
    language_id BIGINT DEFAULT 0 NOT NULL,
    is_edited INTEGER DEFAULT 0 NOT NULL,
    PRIMARY KEY(contentobject_id, version, language_id)
);
-- ibexa:sql-statement-separator
CREATE INDEX IF NOT EXISTS exp_content_translation_lang ON exp_content_translation (language_id, contentobject_id);
-- ibexa:sql-statement-separator
CREATE TABLE IF NOT EXISTS exp_class_translation (
    contentclass_id INTEGER DEFAULT 0 NOT NULL,
    contentclass_version INTEGER DEFAULT 0 NOT NULL,
    language_id BIGINT DEFAULT 0 NOT NULL,
    name VARCHAR(255) DEFAULT '' NOT NULL,
    PRIMARY KEY(contentclass_id, contentclass_version, language_id)
);
-- ibexa:sql-statement-separator
CREATE INDEX IF NOT EXISTS exp_class_translation_lang ON exp_class_translation (language_id);
-- ibexa:sql-statement-separator
CREATE TABLE IF NOT EXISTS exp_state_translation (
    owner_type INTEGER DEFAULT 0 NOT NULL,
    owner_id INTEGER DEFAULT 0 NOT NULL,
    language_id BIGINT DEFAULT 0 NOT NULL,
    description CLOB DEFAULT NULL,
    name VARCHAR(45) DEFAULT '' NOT NULL,
    PRIMARY KEY(owner_type, owner_id, language_id)
);
-- ibexa:sql-statement-separator
CREATE INDEX IF NOT EXISTS exp_state_translation_lang ON exp_state_translation (language_id);
-- ibexa:sql-statement-separator
CREATE TABLE IF NOT EXISTS exp_urlalias (
    parent INTEGER DEFAULT 0 NOT NULL,
    text_md5 VARCHAR(32) DEFAULT '' NOT NULL,
    language_id BIGINT DEFAULT 0 NOT NULL,
    action VARCHAR(255) DEFAULT '' NOT NULL,
    action_type VARCHAR(32) DEFAULT '' NOT NULL,
    alias_redirects INTEGER DEFAULT 1 NOT NULL,
    id INTEGER DEFAULT 0 NOT NULL,
    is_alias INTEGER DEFAULT 0 NOT NULL,
    is_original INTEGER DEFAULT 0 NOT NULL,
    link INTEGER DEFAULT 0 NOT NULL,
    text CLOB NOT NULL,
    PRIMARY KEY(parent, text_md5, language_id)
);
-- ibexa:sql-statement-separator
CREATE INDEX IF NOT EXISTS exp_urlalias_action ON exp_urlalias (action, is_original);
-- ibexa:sql-statement-separator
CREATE INDEX IF NOT EXISTS exp_urlalias_id ON exp_urlalias (id);
-- ibexa:sql-statement-separator
CREATE INDEX IF NOT EXISTS exp_urlalias_lang ON exp_urlalias (language_id);
