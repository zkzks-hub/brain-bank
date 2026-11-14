# Brain Bank

Multi-company knowledge platform. Private repository.

Laravel 13, PHP 8.3, MariaDB (two databases: core and public).

- Setup and deploy: [docs/SETUP.md](docs/SETUP.md)
- Tenancy model: [docs/TENANCY.md](docs/TENANCY.md)
- Data at scale: [docs/DATA-AT-SCALE.md](docs/DATA-AT-SCALE.md)

`main` is the source of truth. The Build workflow tests every push and
publishes `main` plus `vendor/` to the `deploy` branch, which the hosting
pulls. The first version, on a WordPress engine, is kept in the history up to
commit 7d13a21.
