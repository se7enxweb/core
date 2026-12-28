# Settings from an Exponential installation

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
platform works on the tables of Exponential (`ezcontentobject`) without renaming them.

The values are the ones Exponential itself uses, in its own order: the defaults, extensions of the siteaccess, the
siteaccess, active extensions, `settings/override`, and the additional files of its environment (`EXP_ENV`). Settings
given to Exponential as `EXP_INI__...` environment variables or in PHP code are not seen. Only the settings of this
table and the ones needed to find them are kept. Database logins, passwords and keys are never kept or shown.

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

## What has no counterpart

`exponential:settings:show` lists it: host matching by a part of the name (`HostMatchMethod` other than `strict`) or
with a port, `host_uri` with more than one path element, a `PathPrefix` without a tree root, and image aliases with
filters the platform does not have, or that use another alias with such a filter.
