# Settings from an Exponential installation

Deutsch: [Einstellungen einer Exponential-Installation übernehmen](ger-de/exponential-settings.md)

A platform project that uses the database of an Exponential 6 installation can read the settings that installation
already has, instead of repeating them:

```yaml
ibexa:
    shared_database:
        exponential_root: /var/www/exponential
```

Without `exponential_root` nothing is read and nothing changes. The installation is never written to, apart from the
files that are uploaded (see [Storage](#storage)). To see what was read, what the project overrides and what was left
out:

```bash
php bin/console exponential:settings:show
```

A path that is empty, does not exist, cannot be read or is not an Exponential installation is an error that names the
setting. The user that runs the platform needs read access to `settings/`, the extension directories and
`config.env.php`.

All of this needs a version of line 6 **newer than 6.0.0.6**. For the other lines see
[Lines 5 and 4.6](#lines-5-and-46).

## What is read

| Exponential | Platform |
| --- | --- |
| `site.ini`: `AvailableSiteAccessList`, `DefaultAccess` | siteaccess `list`, `default_siteaccess`, group `exponential` |
| `site.ini`: `MatchOrder` and the settings of `uri`, `host`, `host_uri`, `port` | siteaccess `match` |
| `site.ini`: `SiteLanguageList`, or `ContentObjectLocale` | `languages` |
| `site.ini`: `IndexPage`, `PathPrefixExclude`; `content.ini`: `RootNode` | `content.tree_root` |
| `site.ini`: `VarDir`, `StorageDir`, `StorageFilePermissions`, `StorageDirPermissions` | storage directory and permissions |
| `image.ini`: `AliasList`, `Reference`, `Filters` | `image_variations` |
| `content.ini`: `AvailableDataTypes` | `shared_database.opaque_field_types`, for types the platform does not have, or stores in another way (`ezmatrix`) |

`shared_database.node_or_subtree_policies` is switched on, and `shared_database.names` is set to `exponential`: the
platform works on the tables of Exponential (`ezcontentobject`) without renaming them. Is your content in the tables of
the platform (`ibexa_content`)? Then read [this section](#content-in-the-tables-of-the-platform) first.

As in Exponential, content below the tree root has its address with and without the path of the root: with the prefix
`site-a`, `/site-a/news` shows the same page as `/news`, and `/site-a` the start page. Links are written without it.

The values are the ones Exponential itself uses, in its own order: the defaults, extensions of the siteaccess, the
siteaccess, active extensions, `settings/override`, and the additional files of its environment (`EXP_ENV`). Settings
given to Exponential as `EXP_INI__...` environment variables or in PHP code are not seen. Only the settings of this
table and the ones needed to find them are kept. Database logins, passwords and keys are never kept or shown.

## Content in the tables of the platform

A project installed new on an SQL database has its content in the tables of the platform (`ibexa_content`), also when it
comes with an Exponential of its own. If you set `exponential_root` there, for example to use the settings of that
Exponential, set `names: platform` next to it:

```yaml
ibexa:
    shared_database:
        exponential_root: '%kernel.project_dir%/ezpublish_legacy'
        names: platform
```

Without this line the platform looks for the content in the tables of Exponential, which have none. The website then does
not work: its pages answer with an error or lead to the login.

| Where the content is | `names` |
| --- | --- |
| Tables of an Exponential installation (`ezcontentobject`) | Not needed, `exponential_root` sets `exponential` |
| Tables of the platform (`ibexa_content`) | `platform` |
| MongoDB | Not needed, both use the same collections |

If the database has both tables, the one with your content counts:

```sql
SELECT COUNT(*) FROM ibexa_content;
SELECT COUNT(*) FROM ezcontentobject;
```

After the change, clear the cache with `php bin/console cache:clear`.

## The project wins

A value the project configures itself is not replaced, whether it is set for the siteaccess, one of its groups,
`default` or `global`. The siteaccess lists are joined, and the matchers of the project come first.

A value the project template sets counts as well. The templates of the platform set the storage directory:

```yaml
ibexa:
    system:
        default:
            var_dir: var/site
```

With this line images and files are **not** shared: remove it. `exponential:settings:show` and
`exponential:database:adopt` name the setting as long as it is there.

The same goes for `languages`. When the project names languages that no siteaccess of Exponential uses,
`exponential:settings:show` lists them with the setting they come from. If the content is not in these languages, its
pages are not found and the administration shows no content. Without the setting, the platform takes the languages of
Exponential.

It also counts when the project names too few. The project template can have `languages: [eng-GB]` for the siteaccess
`site`, while Exponential uses `eng-GB` and `eng-US` there. Content that is only in `eng-US`, and not always available,
then answers with the status 404, also the start page. Remove the line, or add the language.
`exponential:settings:show` and `exponential:database:adopt` name the languages that are left out.

## Siteaccesses that are left out

- **Protected with a login** (`RequireUserLogin`, which is Exponential's default). The platform does not ask for a
  login before it shows a siteaccess, so these would be open.
- **Administrations and editor interfaces**, by `SiteAccessType` or by a design named `admin...` or `...editor...`.
- **Not reachable**: in `AvailableSiteAccessList`, but no matching the platform knows leads to it.

To use one of the first two, name it in `ibexa.siteaccess.list`. It is then open to everybody who may read its content;
`exponential:settings:show` points that out. A project that has a siteaccess with the same name as one of Exponential,
like `admin`, names it in this sense.

## When a change takes effect

The settings become part of the container.

- **Development** (`debug` on): with the next request. New, changed and removed settings files are noticed.
- **Production**: after `php bin/console cache:clear`. Until then `exponential:settings:show` warns that the settings
  have changed. Add the command to what is run after a change of an INI file of Exponential.

## Storage

Images and files are shared like the database: **what is uploaded in the platform is stored in the directory of the
Exponential installation**, `<exponential_root>/<VarDir>/<StorageDir>`. New files and directories get the permissions
Exponential states for its own. Both applications have to be able to read, replace and remove them, so run them as the
same user, or as users of one group with `StorageFilePermissions=0664` and `StorageDirPermissions=0775`. For a common
group on new directories, set the setgid bit once on the storage directory.

If Exponential keeps its files in a cluster (`file.ini`, `FileHandler`), only the names of the directories are taken.
Set `io.metadata_handler` and `io.binarydata_handler` to the same storage.

Both can use one cluster table, `ezdfsfile`. With `ibexa.shared_database.names: exponential` the connection of the
cluster has the names of Exponential, like those of the repositories. If the table is missing,
`exponential:database:adopt` creates it so that both can write to it. On PostgreSQL, a table the platform created earlier
has a boolean column `expired`, which Exponential cannot write; the command lists it and does not change it.

A connection the project defines for itself is not translated, as it can lead to another database. To switch the names on
for one, define a service for it:

```yaml
services:
    app.exponential_names.reports:
        class: Ibexa\Core\Persistence\Legacy\SharedDatabase\Doctrine\NamesMiddleware
        arguments: ['@Ibexa\Core\Persistence\Legacy\SharedDatabase\ExponentialNames']
        tags:
            - { name: doctrine.middleware, connection: reports, priority: -1000 }
```

### Serving the images

The platform serves images from the storage itself when the web server has no file for the request. This needs no setup,
but every image starts PHP. For a busy site, let the web server read **the image directories only**.

Apache:

```apache
Alias "/var/site/storage/images" "/var/www/exponential/var/site/storage/images"
<Directory "/var/www/exponential/var/site/storage/images">
    Options None
    AllowOverride None
    Require all granted
    <FilesMatch "\.(php\d?|phtml|phar)$">
        Require all denied
    </FilesMatch>
</Directory>
```

nginx:

```nginx
location ^~ /var/site/storage/images/ {
    root /var/www/exponential;
    try_files $uri /index.php$is_args$args;
}
```

Exponential also shows images from `storage/original/image`, SVG images for example, and its own server rules serve them
to everybody. The platform does the same for the siteaccesses that share the storage: names below
`storage/original/image/` that end in `.png`, `.jpg`, `.jpeg`, `.gif`, `.webp` or `.svg`, in lower case. SVG images get
the headers Exponential sends, so that they run and load nothing when they are opened directly. To switch it off, set
the parameter `ibexa.site_access.config.<siteaccess or group>.io.serve_original_images` to `false`.

To let the web server do it, publish these names only. Apache, with `mod_headers`:

```apache
AliasMatch "^/var/site/storage/original/image/(.+\.(png|jpe?g|gif|webp|svg))$" "/var/www/exponential/var/site/storage/original/image/$1"
<Directory "/var/www/exponential/var/site/storage/original/image">
    Options None
    AllowOverride None
    Require all denied
    <FilesMatch "\.(png|jpe?g|gif|webp|svg)$">
        Require all granted
        SetHandler none
    </FilesMatch>
    <FilesMatch "\.svg$">
        Header always set Content-Security-Policy "sandbox; default-src 'none'; style-src 'unsafe-inline'"
        Header always set X-Content-Type-Options "nosniff"
    </FilesMatch>
</Directory>
```

nginx:

```nginx
location ~ ^/var/site/storage/original/image/.+\.svg$ {
    root /var/www/exponential;
    add_header Content-Security-Policy "sandbox; default-src 'none'; style-src 'unsafe-inline'" always;
    add_header X-Content-Type-Options "nosniff" always;
    try_files $uri =404;
}
location ~ ^/var/site/storage/original/image/.+\.(png|jpe?g|gif|webp)$ {
    root /var/www/exponential;
    try_files $uri =404;
}
```

Never publish anything else of `storage/original`: the files of file fields are in it, and the platform and Exponential
check the permission to read them before a download. Never publish `var/cache` or `var/log` either. Use no symbolic link to the
whole `var` directory for the same reason.

## Tags for visitors

Exponential shows tags to everybody, the platform only to users with the policy `tags/read` (`tags/view` is not enough).
Without it, lists by topic are empty for visitors. `exponential:settings:show` and `exponential:database:adopt` say so when
the database has the tables of the tags and none of the roles of the anonymous user has the policy. Add it in the
administration of Exponential under *Roles and policies*; the commands never change roles.

## Changes made in Exponential

What is changed in Exponential shows in the platform without clearing a cache. The platform looks for changes in the
shared database, with any Exponential 6 kernel; nothing has to be installed there, and no cron job is needed. Every
server of the platform does this for itself.

```yaml
ibexa:
    shared_database:
        exponential_root: /var/www/exponential
        change_check_interval: 2     # seconds, 0 switches the check off
        content_check_interval: 30   # seconds, 0 switches the check off
```

| Changed in Exponential | Shows with the first request after |
| --- | --- |
| Content published, moved, hidden, shown, sorted, swapped, moved to the trash or deleted; locations added or removed | 2 seconds |
| Roles, policies and their assignments | 2 seconds |
| Sections, object states, languages, content types and tags themselves | 2 seconds |
| Passwords, and users enabled or disabled | 2 seconds |
| Content languages beyond the 62nd, once Exponential has switched them on, and names of object states in them | 2 seconds |
| **Another section, object state or main location for existing content** | **30 seconds** |

> **Sections and object states decide who may see content.** Exponential leaves no trace when it assigns them, so the
> platform has to compare whole tables, every 30 seconds. Until then it goes on showing the content to visitors who may
> not see it any more. To take content away from visitors at once, hide it.

Switching on the content languages beyond the 62nd is noticed within six minutes; Exponential's command waits that long.
Without this check (`change_check_interval: 0`, or no `exponential_root`), clear the cache after adding, renaming or
removing a language or an object state in Exponential, whichever number the language has:
`php bin/console cache:pool:clear cache.global_clearer`.

On a large site the second check runs less often: it takes at most 1% of the time, so a comparison of one second is
made every 100 seconds. It runs after the response was sent. Set `content_check_interval` lower for a shorter delay.

A change of content clears what belongs to it, its relations and its locations. The other changes are rare and clear the
whole persistence and HTTP cache. A deletion can also do this once, with the second check. Changes made in the platform
look the same to the check, and are cleared once more a few seconds later.

### With a proxy in front

A page that Varnish or the built-in HTTP cache has stored does not reach the check. As soon as any other request does,
the pages concerned are purged. On a site where nearly everything comes from the proxy, let something ask for this
address, which is never cached and answers with status 204:

```
/exponential/check-changes
```

With Varnish, the health check of the backend is the simplest way:

```vcl
backend platform {
    .host = "127.0.0.1";
    .port = "8080";
    .probe = {
        .url = "/exponential/check-changes";
        .expected_response = 204;
        .interval = 2s;
    }
}
```

The address looks for changes no more often than the interval, however often it is called. Where the siteaccess is part
of the address, put it in front only if the address does not work without it. With the built-in HTTP cache, any monitoring
that calls the address does the same.

### Limits

- The clocks of the servers must agree within two minutes.
- A change in Exponential that takes longer than two minutes from its first to its last write (a large import in one
  transaction) can be missed. Clear the cache pool `ibexa.cache_pool` after it.
- A URL alias that is only removed, without any change of the content, works until the cache expires.
- Solr: an edit in Exponential does not update the search index of the platform. The search in the database, which is the
  default, does not need this.
- When the check fails, for example because `var/cache` is not writable, an error is logged once and pages are served as
  without the check.

## Changes made in the platform

Exponential caches pages and parts of them. It does not see what the platform changes, and goes on showing the old content,
also content that was hidden or deleted. Let the platform tell it, with one setting on each side:

```yaml
ibexa:
    shared_database:
        announce_changes: true   # default: false
```

```ini
# settings/override/site.ini.append.php of Exponential
[ContentSettings]
SharedWithPlatform=enabled
```

An Exponential whose `settings/site.ini` does not have `SharedWithPlatform` cannot do this yet. Clear its content caches
after changes in the platform instead: `php bin/php/ezcache.php --clear-tag=content`. A project with the Exponential
kernel inside the platform and the legacy bridge does not need the setting: the bridge clears these caches itself.

After each change to content, locations, the trash, sections, object states, content types, languages, URL aliases, users
or roles, the platform writes a new random value into the entry `exp-platform-changes` of the table `ezsite_data`.
Exponential looks at it every two seconds at most, and then lets everything it has cached of the content expire. Drafts do
not count. `exponential_root` is not needed for this.

- It is written once for a transaction, after it is saved, and not after a rollback.
- When it cannot be written, the change stays saved and an error is logged once. The platform tries again at the end of
  the request and with the next change.
- Each change empties the content caches of Exponential completely. While editors work in the platform all day, its pages
  are built anew more often.
- Changes to tags themselves (TagsBundle) are not announced yet: their names and pages can stay old in Exponential until
  the next change of content, or until its content caches are cleared.
- Pages stored in front of Exponential (static pages, a proxy, a response cache) need the part `platformchanges` of its
  cron jobs as well.
- With database replicas, Exponential must read this entry and the content from the same server. Otherwise it can store
  the old content once more.

## Drafts made in Exponential

A draft made in Exponential holds only the language that is edited. When the platform publishes such a draft, for example
through REST or GraphQL, it adds the other languages of the published version, as Exponential itself does. A language
that was removed on purpose from a draft made in the platform stays removed. A field that is not translatable gets the
value of the published version when the draft is for a translation, in all languages. If that value is empty and the field
is required, it gets the default value of the content type, or the value in the draft.

Up to 6.0.0.8, the platform cannot publish a draft for a translation when the content type has a field that is not
translatable, as the folder has. It stops with an error, and nothing is stored. Publish such a draft in Exponential.

The platform recognizes the draft by the locations Exponential stores with it. Content without a location has none, so
publish a draft of such content in Exponential, or name the languages when the platform publishes it.

## What Exponential does not keep

Exponential 6.0.14 and earlier do not know three things that the platform stores. If you save in Exponential:

- a new version of the content loses the keywords that the platform had stored in its keyword fields (`ezkeyword`)
- the mark for the thumbnail field of a content type is switched off
- the date of a password change is not updated

This is corrected in the main branch of Exponential from commit `eeb5148414c8` on. Until your Exponential contains the
correction, edit content with keyword fields only on one side.

Versions that have lost their keywords can get them back. Run this once, straight after the change to an Exponential with
the correction, and before editors remove keywords there. A field that was emptied in Exponential on purpose looks the
same in the database, and would get its keywords back too.

1. `php bin/console exponential:database:repair-keywords` lists the versions and changes nothing.
2. Back up the database.
3. `php bin/console exponential:database:repair-keywords --apply` links the keywords of the version before to them. It also
   clears the content cache of the platform, so the first pages afterwards take longer.
4. `php bin/console exponential:reindex` makes the content found by these keywords again.

Versions that were saved without keywords in the platform after the loss are only listed. Check them, and enter the
keywords again where they are missing. The command is not for MongoDB.

It was seen on PostgreSQL, MySQL 8.4, MariaDB 11.4, SQL Server 2022 and Oracle AI Database 26ai Free. The correction
ran in the tests on MySQL, PostgreSQL and MongoDB, not on MariaDB, SQL Server and Oracle.

## What has no counterpart

`exponential:settings:show` lists it: host matching by a part of the name (`HostMatchMethod` other than `strict`) or
with a port, `host_uri` with more than one path element, a `PathPrefix` without a tree root, and image aliases with
filters the platform does not have, or that use another alias with such a filter.

## Lines 5 and 4.6

**Line 5** does not have this feature. Do not use line 5 on a database of Exponential, see
[Databases](databases.md#one-database-with-exponential-only-with-the-right-version).

**Line 4.6** has it from 4.6.33.5 on. It differs from line 6:

- `ibexa.shared_database.names` does not exist and is not needed: line 4.6 uses the table names of Exponential itself. There
  is no service to switch the names on for a connection either.
- On PostgreSQL, let Exponential create the cluster table `ezdfsfile`, before you run `exponential:database:adopt` if it is
  in the same database. In the table that the platform creates, `expired` is a boolean, which Exponential cannot write.
- Content languages beyond the 62nd are not supported. From 4.6.33.8 on, saving content on such a database stops with
  `Nothing was saved. This website uses more than 62 languages, ...`. Older versions do not have this check. Make the
  changes in Exponential.
