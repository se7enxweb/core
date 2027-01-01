CREATE TABLE IF NOT EXISTS exp_language (
    id BIGINT DEFAULT 0 NOT NULL,
    disabled INT DEFAULT 0 NOT NULL,
    locale VARCHAR(20) DEFAULT '' NOT NULL,
    name VARCHAR(255) DEFAULT '' NOT NULL,
    UNIQUE INDEX exp_language_locale (locale),
    PRIMARY KEY(id)
) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_520_ci` ENGINE = InnoDB;
-- ibexa:sql-statement-separator
CREATE TABLE IF NOT EXISTS exp_content_translation (
    contentobject_id INT DEFAULT 0 NOT NULL,
    version INT DEFAULT 0 NOT NULL,
    language_id BIGINT DEFAULT 0 NOT NULL,
    is_edited INT DEFAULT 0 NOT NULL,
    INDEX exp_content_translation_lang (language_id, contentobject_id),
    PRIMARY KEY(contentobject_id, version, language_id)
) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_520_ci` ENGINE = InnoDB;
-- ibexa:sql-statement-separator
CREATE TABLE IF NOT EXISTS exp_class_translation (
    contentclass_id INT DEFAULT 0 NOT NULL,
    contentclass_version INT DEFAULT 0 NOT NULL,
    language_id BIGINT DEFAULT 0 NOT NULL,
    name VARCHAR(255) DEFAULT '' NOT NULL,
    INDEX exp_class_translation_lang (language_id),
    PRIMARY KEY(contentclass_id, contentclass_version, language_id)
) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_520_ci` ENGINE = InnoDB;
-- ibexa:sql-statement-separator
CREATE TABLE IF NOT EXISTS exp_state_translation (
    owner_type INT DEFAULT 0 NOT NULL,
    owner_id INT DEFAULT 0 NOT NULL,
    language_id BIGINT DEFAULT 0 NOT NULL,
    description LONGTEXT DEFAULT NULL,
    name VARCHAR(45) DEFAULT '' NOT NULL,
    INDEX exp_state_translation_lang (language_id),
    PRIMARY KEY(owner_type, owner_id, language_id)
) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_520_ci` ENGINE = InnoDB;
-- ibexa:sql-statement-separator
CREATE TABLE IF NOT EXISTS exp_urlalias (
    parent INT DEFAULT 0 NOT NULL,
    text_md5 VARCHAR(32) DEFAULT '' NOT NULL,
    language_id BIGINT DEFAULT 0 NOT NULL,
    `action` VARCHAR(255) DEFAULT '' NOT NULL,
    action_type VARCHAR(32) DEFAULT '' NOT NULL,
    alias_redirects INT DEFAULT 1 NOT NULL,
    id INT DEFAULT 0 NOT NULL,
    is_alias INT DEFAULT 0 NOT NULL,
    is_original INT DEFAULT 0 NOT NULL,
    link INT DEFAULT 0 NOT NULL,
    `text` LONGTEXT NOT NULL,
    INDEX exp_urlalias_action (action, is_original),
    INDEX exp_urlalias_id (id),
    INDEX exp_urlalias_lang (language_id),
    PRIMARY KEY(parent, text_md5, language_id)
) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_520_ci` ENGINE = InnoDB;
