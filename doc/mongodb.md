# Content on MongoDB

Deutsch: [Inhalte auf MongoDB](ger-de/mongodb.md)

The platform can keep its content in MongoDB. **This is a test version. Do not use it for a live site yet.** It needs a
version newer than 6.0.0.6, or the branch `6.x`.

A site whose `DATABASE_URL` starts with `mongodb://` keeps content, users, URLs and languages in MongoDB and searches
there. `exponential:install exponential-oss` sets up a new site in an empty database. If the database has content already,
the installer keeps it, adds only the collections and indexes that are missing, and changes neither the password nor the
search index.

`exponential:install exponential-media` sets up the demo of the media site, with its layouts. It needs an empty database
and the PHP extension `pdo_sqlite`, because the demo is read from a file of SQLite. If the database has content, it stops
and changes nothing.

Layouts and tags need versions of their packages that can use MongoDB. A part that still needs an SQL database stops with
the message "This site stores its content in MongoDB, there is no SQL database to ask."

This page is for people who try the test version or plan with it. For databases that a live site can use, see
[Databases](databases.md).

## Requirements

- MongoDB as a replica set, see the next section. The complete tests run on MongoDB 8.0. On 5.0, the storage, the
  installation and complete sites are tested.
- The PHP extension `mongodb`.
- If Exponential uses the same database: the PHP library `mongodb/mongodb`. Install it with
  `composer require mongodb/mongodb`. Without it, the pages of Exponential fail; those of the platform work.
- `se7enxweb/doctrine-schema` 6.0.0.3 or later. Older versions have no driver for MongoDB, and the site stops with
  "The given driver "mongodb" is unknown" as soon as it opens the database. To update the package, run:

  ```bash
  composer update se7enxweb/doctrine-schema
  ```

## MongoDB has to be a replica set

The platform needs transactions, and MongoDB has them only on a replica set. They make sure that a change is saved
completely or not at all, and that reads that belong together, such as a policy and its limitations, see the database at
one moment. Without a replica set, saving is refused, and so are signing in, checking permissions, searching and loading
content.

Reading at one moment takes some time. In two comparisons on busy test servers, a page with permission checks took a
third to a half longer with a cold cache (34% and 47%) and 13% to 20% longer with a warm one, a search 10% and 11%
longer with a cold cache and 5% and 18% with a warm one, and signing in 22% and 39% longer with a cold cache and no
longer with a warm one.

One server is enough: start it as a replica set with one member.

1. Set `replication.replSetName` in `mongod.conf`, for example to `rs0`.
2. If the server asks for a password, also set `security.keyFile`. The members of a replica set identify themselves to
   each other with it.
3. Restart the server and run `rs.initiate()` once in `mongosh`.

MongoDB describes this in
[Convert a Standalone mongod to a Replica Set](https://www.mongodb.com/docs/manual/tutorial/convert-standalone-to-replica-set/).
One member is no protection against the failure of the server; for that, add more members.

## Limits

This page describes four limits: how large a copy can be, how many items a search can go through, what criteria and sort
clauses of your own need, and that Doctrine entities of your own cannot be stored.

The tests of complete sites open the pages of the site and of the administration. They ran with `APP_ENV=dev` on MongoDB
5.0.33 and 8.0, and with `APP_ENV=prod` on MongoDB 8.0. On 5.0.33 with `APP_ENV=prod`, only the installation and clearing the
cache are tested, not the pages.

## Copying large subtrees

Copying a subtree is one transaction: either all of it is copied or nothing. MongoDB ends a transaction that takes
longer than the server setting `transactionLifetimeLimitSeconds`. The default is 60 seconds.

### How many Locations fit

With the default, plan for up to about 500 Locations in one copy. More can fit. It depends on

- how fast the server answers. This matters most, because a copy asks the server many times for each content item. In
  a test, a copy of about 1,000 Locations stayed below the limit on a server nearby, and exceeded it when each answer
  took one millisecond longer.
- how large the content items are: the number of fields, languages and relations.
- what else the server does at the same time.

The search index is written after the transaction and does not count.

### What the message says

A copy that takes too long is refused:

> Argument '$subtree' has a bad state: the subtree with 5000 Locations was not copied, copy smaller parts of it.
> MongoDB ended the transaction after 61 seconds, nothing was saved. The server setting
> transactionLifetimeLimitSeconds allows 60 seconds.

It names the number of Locations and the limit of your server. If the account of the site may not read the setting, the
message says "60 seconds unless it was changed". Nothing of the copy is left behind.

### What to do

As an editor, copy in parts: copy the top Location without what is below it, then copy the subtrees below it one after
the other to the new place.

As the administrator of the server, allow more time. The platform never changes this setting itself:

```javascript
db.adminCommand({ setParameter: 1, transactionLifetimeLimitSeconds: 300 })
```

- Run this on every member of the replica set, so that the limit stays the same when another member becomes the primary.
- It lasts until the server is restarted. To keep it, start the server with
  `--setParameter transactionLifetimeLimitSeconds=300` or put it into its configuration file.
- On a sharded cluster, set the same value on all members of the shards and of the config servers.
- MongoDB Atlas has a [setting of its own](https://www.mongodb.com/docs/atlas/cluster-additional-settings/#set-transaction-lifetime)
  for this.

Raise it only as far as you need. Until a transaction ends, others cannot change the same content, and the server keeps
its data in memory. If a program is killed while it saves, its transaction can block changes to the same content until
the limit is reached.

MongoDB describes the setting in
[its documentation](https://www.mongodb.com/docs/manual/reference/parameters/#mongodb-parameter-param.transactionLifetimeLimitSeconds).

## Removing large subtrees

If the removal of a large subtree is interrupted, a separate search server such as Solr can still list content that is
already gone. Repeat the removal, or build the index again with `exponential:reindex`.

## Searching very large sites

The search on MongoDB is made for up to about 50,000 content items. For larger sites, use Solr.

Some criteria, for example for fields, object states or user groups, first read the ids of all content items that fit.
These ids become a list in the next query, and MongoDB refuses a query of more than 16 MB. The platform therefore allows
1,000,000 ids in one query. A search that needs more is refused:

> The query needs a list of 1200000 ids, MongoDB takes up to 1000000 in one query. Use narrower criteria, or Solr as
> the search engine.

PHP can reach its own limit earlier: such a list takes tens of megabytes for every 100,000 items while it is read. If PHP
stops with "Allowed memory size exhausted" during a search, the ways out are the same.

## Doctrine entities of your own

A project's own Doctrine entities, for example those in `src/Entity`, cannot be stored in MongoDB. Doctrine ORM works with
SQL databases only. The site itself runs, but code that reads or saves such an entity stops with an error.

If your project needs its own entities, use an SQL database for the site.

## Criteria and sort clauses of your own

The criteria and sort clauses of the platform work on MongoDB. Handlers that you or a package wrote with Doctrine build
SQL, so they work on SQL databases only. This is about handlers of the search engine, query builders for filtering, and
field value handlers.

A search that needs such a handler is refused on MongoDB instead of giving a wrong result:

> "App\Search\ByDepth" has no handler for MongoDB, the database of this site. "App\Search\ByDepthHandler" works with SQL
> only. Write a class that implements "Ibexa\Core\Persistence\Legacy\MongoDb\Search\SortClauseHandler" and tag its
> service "ibexa.mongodb.search.sort_clause_handler".

There are two ways out:

- Use criteria and sort clauses of the platform, if they can express the same.
- Write a second handler for MongoDB. The one for SQL can stay; the database of the site decides which one is used.

### A sort clause

```php
use Ibexa\Contracts\Core\Repository\Values\Content\Query;
use Ibexa\Contracts\Core\Repository\Values\Content\Query\SortClause;
use Ibexa\Core\Persistence\Legacy\MongoDb\Search\Context;
use Ibexa\Core\Persistence\Legacy\MongoDb\Search\SortClauseHandler;
use Ibexa\Core\Persistence\Legacy\MongoDb\Search\SortKey;

final class ByDepthOnMongoDb implements SortClauseHandler
{
    public function getSortKey(
        SortClause $sortClause,
        Context $context
    ): ?SortKey {
        if (!$sortClause instanceof ByDepth) {
            return null; // another handler knows it
        }

        return SortKey::location('depth', $sortClause->direction === Query::SORT_ASC ? 1 : -1);
    }
}
```

```yaml
services:
    App\Search\ByDepthOnMongoDb:
        tags: [{ name: ibexa.mongodb.search.sort_clause_handler, priority: 10 }]
```

`SortKey::content()` sorts by a column of the content, `SortKey::location()` by one of the location, and
`SortKey::values()` by values that the handler reads itself.

### A criterion

Implement `Ibexa\Core\Persistence\Legacy\MongoDb\Search\CriterionHandler`, return a `Condition`, and tag the service
`ibexa.mongodb.search.criterion_handler`:

```php
return new Condition(['section_id' => 3]);          // a column of the content
return new Condition([], ['depth' => ['gt' => 2]]); // a column of the location
```

Return `null` for a criterion of another handler.
