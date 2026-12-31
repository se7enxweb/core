# Tables of your own project

Your project can have entities of its own, with tables next to those of the platform. Three commands of Doctrine compare
the whole database with these entities: `doctrine:migrations:diff`, `doctrine:schema:update` and `doctrine:schema:validate`.
No entity describes the tables of the platform. So these can be in the result, up to `DROP TABLE`. `doctrine:schema:update`
drops tables only with the option `--complete`.

In versions newer than 4.6.33.9, this setting leaves them out. We recommend it for new projects:

```yaml
# config/packages/ibexa.yaml
ibexa:
    orm:
        hide_platform_tables: true
```

- **Without the setting** the commands work as before. They write a warning to the error output when tables of the
  platform are compared. The result and the exit status stay the same.
- **All other commands** see every table, with or without the setting: those of the platform, its installer and its
  migrations.
- **A table of the platform that an entity of your project describes** stays in the comparison.
- **A table of your project without an entity** is treated as before: Doctrine drops it, or writes a migration that does.
  Give it an entity, or leave it out with `schema_filter` in the settings of Doctrine.
- **`--filter-expression`** of `doctrine:migrations:diff` replaces the setting. If the expression matches tables of the
  platform, a warning says so.
- **On a database Exponential uses as well**, these commands can stop altogether. See
  [Using the database of an Exponential installation](exponential-database-adopt.md).

Read every migration before you run it. A `DROP TABLE` or `ALTER TABLE` for a table with `ibexa_` or `ez` at the
beginning of its name does not belong into a migration of your project.

`doctrine:schema:drop` removes the tables of your entities, with or without the setting. With `--full-database` it removes
every table, with all content.
