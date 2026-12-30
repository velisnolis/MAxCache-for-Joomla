# Checks on a real Joomla

`run.sh` installs a package on a test site served by `mod_maxcache`, uses it as visitors and
editors do, and puts the site back as it was. The local tests use doubles of Joomla: they
cannot tell what the server answers. Run this before publishing a release.

```bash
docker/build-package.sh
tests/live/run.sh
```

It takes about seven minutes. The package is the one in `.docker-build/`, which must have the
current code. Other uses:

```bash
tests/live/run.sh --only purge,accents
tests/live/run.sh /path/to/pkg_maxcache-0.1.46.zip
tests/live/run.sh --restore
```

## What it checks

| Group | |
| --- | --- |
| `install` | A new installation, its settings form, and the rules applied with the button |
| `update` | From the previous release, with the plugin enabled and disabled |
| `backups` | Clearing the cache of Joomla keeps the copies of `.htaccess` |
| `devices` | Six devices get the stored page, in both server modes |
| `index.php` | The home page is never the answer to another address |
| `purge` | Saving an article renews its pages and the blogs, with six forms of URLs and languages |
| `changes` | Visitors see each change of articles, categories, modules, menus, templates, settings and YOOtheme Pro in the other pages; background tasks purge nothing; dates |
| `accents` | Addresses with accents are stored, served, purged and warmed |
| `yootheme` | Saving in the YOOtheme Pro builder, if the site has it |
| `warm` | After a purge, the site stores its pages again without visits |
| `load` | Saving and purging while others visit the site |
| `disable` | Five ways of disabling the plugin leave nothing being served |
| `uninstall` | From the administrator and the console, and with a page that cannot be deleted |

It does not cover Admin Tools, disabling through the Joomla API, or a site under maintenance.

## The test site

It needs its own hosting account, on a server with `mod_maxcache`, with SSH, `mariadb-dump`
and command-line PHP with `curl`, `mysqli` and `pcntl`. **Never use the account of a real
site:** the checks change its settings, menus, languages and `.htaccess`.

1. Copy `config.example.sh` to `config.sh` and fill it in. Git ignores it.
2. In the account, write the folder of the site in `~/.maxcache-test-site`. Without that file
   nothing runs.

## How it protects the site

- Before touching anything it saves the database, the files that MAxCache changes and a list
  of all the others in `~/maxcache-live/backup`. Afterwards it restores them and compares
  every table and file, and how the home page, the administrator and the console answer.
- The site finishes and restores itself even if this side is closed or loses the connection.
- It does not start if another run is in progress, if the site does not work, or if somebody
  has used the administrator in the last 15 minutes.
- The Joomla API answers 503 during the run, so that a remote manager cannot update extensions
  or empty the cache in the middle. Its changes would spoil the checks and be half undone.
- If the server stops halfway, the next run refuses to start. `run.sh --restore` puts the
  backup back.
