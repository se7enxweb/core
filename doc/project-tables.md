# Tables of your own project

Your project can have entities of its own, with tables next to those of the platform. Three commands of Doctrine compare
the whole database with these entities: `doctrine:migrations:diff`, `doctrine:schema:update` and `doctrine:schema:validate`.
No entity describes the tables of the platform. So these can be in the result, up to `DROP TABLE`. `doctrine:schema:update`
drops tables only with the option `--complete`.

In versions newer than 5.1.6, this setting leaves them out. We recommend it for new projects:

```yaml
# config/packages/ibexa.yaml
ibexa:
    orm:
        hide_platform_tables: true
```

- **Without the setting** the commands work as before. They write a warning to the error output when tables of the
  platform are compared. The result and the exit status stay the same.
- **All other commands** see every table, with or without the setting. The two that compare the tables of the platform are
  the exception, see below.
- **The table of the queue,** `ibexa_messenger_messages`, is left out like the others. Symfony keeps waiting jobs there.
- **A table of the platform that an entity of your project describes** stays in the comparison.
- **A table of your project without an entity** is treated as before: Doctrine drops it, or writes a migration that does.
  Give it an entity, or leave it out with `schema_filter` in the settings of Doctrine.
- **`--filter-expression`** of `doctrine:migrations:diff` replaces the setting. If the expression matches tables of the
  platform, a warning says so.
- **On a database Exponential uses as well**, these commands can stop altogether. See
  [A database Exponential uses as well](exponential-shared-database.md).

Read every migration before you run it. A `DROP TABLE` or `ALTER TABLE` for a table with `ibexa_` or `ez` at the
beginning of its name does not belong into a migration of your project.

Two commands of the platform compare its own tables with the database: `ibexa:doctrine:migrations:diff` and
`ibexa:doctrine:schema:dump-sql --compare`. In versions newer than 5.1.6 they leave out all other tables, with or without
the setting. **Up to 5.1.6 their result can contain `DROP TABLE` for the tables of your project and for
`doctrine_migration_versions`, which records its migrations: remove these lines before you run it.** The option
`--filter-expression` of `ibexa:doctrine:migrations:diff` replaces this too. If the expression matches other tables, a
warning says so.

A table that only an older version of the platform had is left out too, so these commands do not propose to remove it. That
is up to the migrations of the platform. So far they rename tables and remove none.

`doctrine:schema:drop` removes the tables of your entities, with or without the setting. It also removes
`ibexa_messenger_messages`, the table of the queue, because Symfony adds it to them. Jobs can still be waiting in it: let the
workers finish them first. With `--full-database` the command removes every table, with all content.
