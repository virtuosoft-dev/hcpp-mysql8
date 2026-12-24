# hcpp-mysql8

Run MySQL 8 community edition side-by-side with MariaDB on HestiaCP.

## What it does

MariaDB stays Hestia's system database server (port 3306). MySQL 8.4 LTS is
installed from Oracle's generic Linux tarball into `/opt/mysql8` and runs as
an isolated systemd service (`mysql8.service`) on `127.0.0.1:3307` with its own
datadir (`/var/lib/mysql8`), config (`/etc/mysql8/my.cnf`), TLS certificates
and system user. No `.deb` is installed, so nothing conflicts with MariaDB.

The server is registered with Hestia as a second `mysql` **database host**
(`mysql8.local:3307`). Hestia is already multi-host aware: `mysql.conf` holds
one entry per host with its own port, `v-add-database` detects the fork from
`VERSION()`, and every v-* command (edit, password, suspend, delete, dump,
backup, restore) addresses the server through the database's `HOST`.

## UI integration (hcpp-mysql8 plugin)

- **Database list**: Type shows `MariaDB` or `MySQL 8` per database; the
  toolbar button is relabelled `phpMyAdmin (MariaDB)` and a second
  `phpMyAdmin (MySQL8)` button (purple icon) opens phpMyAdmin server 2.
- **Add Database**: the Type dropdown offers `MariaDB`, `MySQL 8` and
  `PostgreSQL`. Choosing MySQL 8 selects the `mysql8.local` host; the plugin
  rewrites the UI-only type on submit, so the stored db.conf stays native
  (`TYPE='mysql'`, `HOST='mysql8.local'`).
- **Edit Database**: Type shows `MariaDB` or `MySQL 8`.
- **Server screen**: a `mysql8` row appears next to MariaDB with its unit state.
- **phpMyAdmin**: `/etc/phpmyadmin/conf.d/02-mysql8.php` adds server 2;
  Hestia's per-row SSO already passes the database host.

## Install

Clone into the plugin folder named `mysql8`:

```
cd /usr/local/hestia/plugins
sudo git clone --branch v1.1.1 https://github.com/virtuosoft-dev/hcpp-mysql8 mysql8
```

Then logout/login as admin (or Server -> Configure -> Plugins -> Save) to let
HestiaCP-Pluginable run the install script, or run it by hand:

```
cd /usr/local/hestia/plugins/mysql8
sudo ./install
sudo touch /usr/local/hestia/data/hcpp/installed/mysql8
```

x86_64 and aarch64 are both supported. On x86_64 the minimal tarball is
used; Oracle ships no aarch64 `-minimal` build, so aarch64 installs the full
MySQL tarball (a larger download and footprint).

## Backups and restore

Hestia's backup and restore are host-aware: each database is archived with its
own `db.conf` (including `HOST`) and restored back to that host. The
`mysql8.local` host must exist on the target server before restoring a MySQL 8
database. Notes:

- dumps use the system `mariadb-dump` client against port 3307; verify a
  round trip on your setup before relying on it.
- MySQL 8.4 removed `mysql_native_password`; restoring a dump that carries an
  old MariaDB password hash can leave the database user unable to log in until
  the password is reset.

## Uninstall

Disabling the plugin only removes the UI hooks. Removing MySQL 8 and dropping
the host entry is a deliberate, separate step: delete databases, then
`v-delete-database-host mysql mysql8.local`, stop/disable `mysql8.service`, and
remove `/opt/mysql8`, `/var/lib/mysql8`, `/etc/mysql8`,
`/etc/phpmyadmin/conf.d/02-mysql8.php` and the `mysql8.local` hosts line.
