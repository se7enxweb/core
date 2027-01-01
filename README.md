<!-- 7x fork section -->
# se7enxweb/exponential-platform-dxp-core

**7x fork of [ibexa/core](https://github.com/ibexa/core) for the Exponential Platform DXP 4.6 line**, maintained by
[7x](https://se7enx.com).

- Composer package `se7enxweb/exponential-platform-dxp-core`. It replaces `ibexa/core`, so every package that requires the upstream name installs
  this fork instead.
- It requires 7x packages (`se7enxweb/*`) only, never the upstream `ibexa/*` names.
- Symfony comes from [7x Synergy](https://github.com/se7enxweb/synergy) `~5.4.61`, the 7x continuation of Symfony.
- PHP >=7.4 <8.8.
- Versions continue upstream's numbering with a fourth position: upstream 4.6.33 is followed by 4.6.33.1,
  4.6.33.2 and so on, so a 7x release always sorts above the upstream release it replaces.

```bash
composer require se7enxweb/exponential-platform-dxp-core:^4.6.33.1
```

A project can share the database of an Exponential 6 installation, see
[Using the database of an Exponential installation](doc/exponential-database-adopt.md), and use its settings, see
[Settings from an Exponential installation](doc/exponential-settings.md).

On SQLite, a database that Exponential up to 6.0.14 uses as well may need a repair, see
[SQLite: tables that prevent editing](doc/sqlite-keys.md).

With more than 62 content languages, see [More than 62 content languages](doc/content-languages.md).

Issues and pull requests: https://github.com/se7enxweb/core. The upstream README follows unchanged.

---
<!-- /7x fork section -->

## Copyright

Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.

The copyright notices of the original authors stay valid.
