#!/usr/bin/env python3
"""Write the test project's composer.json and a local Flex endpoint for the Exponential 6.x packages.

Usage: make_project.py <project-dir> <endpoint-dir> <branch>
The Flex endpoint serves the upstream 6.0 recipes under our package names;
the core package also carries the platform (oss) recipe, which the
metapackage would bring in a real skeleton.
"""
import json, os, sys, urllib.request

if sys.argv[1:2] == ["--list"]:
    project = endpoint = branch = None
else:
    project, endpoint, branch = sys.argv[1:4]
PKGS = {  # repo -> composer name
    "admin-ui": "se7enxweb/admin-ui", "admin-ui-assets": "se7enxweb/admin-ui-assets",
    "content-forms": "se7enxweb/content-forms", "core": "se7enxweb/exponential-platform-dxp-core",
    "core-persistence": "se7enxweb/core-persistence", "core-search": "se7enxweb/core-search",
    "cron": "se7enxweb/cron", "design-engine": "se7enxweb/design-engine",
    "design-system-twig": "se7enxweb/design-system-twig", "doctrine-schema": "se7enxweb/doctrine-schema",
    "doctrine-migrations": "se7enxweb/doctrine-migrations", "fieldtype-matrix": "se7enxweb/fieldtype-matrix",
    "fieldtype-query": "se7enxweb/fieldtype-query", "fieldtype-richtext": "se7enxweb/fieldtype-richtext",
    "graphql": "se7enxweb/graphql", "http-cache": "se7enxweb/http-cache", "i18n": "se7enxweb/i18n",
    "messenger": "se7enxweb/messenger", "notifications": "se7enxweb/notifications",
    "post-install": "se7enxweb/post-install", "rest": "se7enxweb/rest", "search": "se7enxweb/search",
    "solr": "se7enxweb/solr", "standard-design": "se7enxweb/standard-design",
    "system-info": "se7enxweb/system-info", "translations": "se7enxweb/translations",
    "twig-components": "se7enxweb/twig-components", "user": "se7enxweb/user",
}
if project is None:
    print(" ".join(PKGS)); sys.exit(0)
RAW = "https://raw.githubusercontent.com/ibexa/recipes/flex/main/"
GH = "https://raw.githubusercontent.com/ibexa/oss/6.0/composer.json"

def get(url):
    with urllib.request.urlopen(url, timeout=60) as r:
        return json.loads(r.read().decode())

oss = get(GH)
req = {k: v for k, v in oss["require"].items() if not k.startswith("ibexa/")}
req["php"] = ">=8.4"
req["symfony/runtime"] = "^8.0"
for ext in ("ext-gd", "ext-curl", "ext-json", "ext-xsl", "ext-xml", "ext-intl", "ext-mbstring"):
    req[ext] = "*"
ver = "6.x-dev"
for repo, name in PKGS.items():
    req[name] = ver
# The forks are cloned next to the project (git, no API calls) and read as path repositories.
pkgdir = os.path.abspath(os.path.join(project, "..", "packages"))
version = "6.x-dev"
repos = [{"type": "path", "url": os.path.join(pkgdir, r),
          "options": {"symlink": False, "versions": {n: version}}} for r, n in PKGS.items()]
composer = {
    "name": "se7enxweb/exponential-platform-dxp-v3-buildtest",
    "type": "project", "license": "GPL-2.0-only",
    "minimum-stability": "dev", "prefer-stable": True,
    "require": req, "repositories": repos,
    "autoload": {"psr-4": {"App\\": "src/"}},
    "config": {"sort-packages": True, "secure-http": False, "platform": {"php": "8.4.1"}, "allow-plugins": {"symfony/flex": True, "symfony/runtime": True, "php-http/discovery": True, "se7enxweb/post-install": True, "ibexa/post-install": True}},
    "conflict": oss.get("conflict", {}),
    "scripts": {
        "auto-scripts": {"cache:clear": "symfony-cmd", "assets:install %PUBLIC_DIR%": "symfony-cmd"},
        "post-install-cmd": ["@auto-scripts"], "post-update-cmd": ["@auto-scripts"],
    },
    "extra": {"symfony": {"allow-contrib": True, "require": "^8.0",
                          "endpoint": ["http://127.0.0.1:8099/index.json", "flex://defaults"]}},
}
os.makedirs(project, exist_ok=True)
json.dump(composer, open(os.path.join(project, "composer.json"), "w"), indent=4)

os.makedirs(endpoint, exist_ok=True)
index = {"recipes": {}, "branch": "main", "is_contrib": False,
         "_links": {"repository": "github.com/ibexa/recipes",
                    "origin_template": "{package}:{version}@github.com/ibexa/recipes:main",
                    "recipe_template": "http://127.0.0.1:8099/{package_dotted}.{version}.json"}}
osr = get(RAW + "ibexa.oss.6.0.json")["manifests"]["ibexa/oss"]
for repo, name in PKGS.items():
    try:
        rec = get(RAW + f"ibexa.{repo}.6.0.json")["manifests"][f"ibexa/{repo}"]
    except Exception:
        rec = {"manifest": {}, "files": {}, "ref": "0" * 40}
    if isinstance(rec.get("files"), list):
        rec["files"] = {}
    for k, v in list(rec.get("manifest", {}).items()):
        if v == [] and k != "gitignore":
            rec["manifest"][k] = {}
    if repo == "core":
        m = rec["manifest"]
        for key in ("bundles", "copy-from-recipe", "env", "composer-scripts"):
            merged = dict(m.get(key) or {}); merged.update(osr["manifest"].get(key) or {})
            m[key] = merged
        m["gitignore"] = m.get("gitignore", []) + osr["manifest"].get("gitignore", [])
        rec["files"] = {**rec.get("files", {}), **(osr.get("files") or {})}
    if not rec["manifest"] and not rec.get("files"):
        continue
    index["recipes"][name] = ["6.0"]
    dotted = name.replace("/", ".")
    json.dump({"manifests": {name: rec}}, open(os.path.join(endpoint, f"{dotted}.6.0.json"), "w"))
json.dump(index, open(os.path.join(endpoint, "index.json"), "w"), indent=2)
print("recipes:", ", ".join(sorted(index["recipes"])))
