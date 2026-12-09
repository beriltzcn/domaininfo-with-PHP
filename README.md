# Domain WHOIS Lookup (PHP)

A small PHP application for looking up domain registration records with the [WhoisXML API](https://whois.whoisxmlapi.com/), saving selected fields in MariaDB/MySQL, and viewing or exporting the saved rows in a DataTables table.

## What it does

- Accepts a comma-separated list of domains.
- Requests WHOIS/RDAP data from WhoisXML API.
- Stores domain, registrant name, email, phone, address, expiration value, and lookup time in the `domains` table.
- Displays saved rows with table search, column visibility, and Excel export.

The application is a single PHP page: `beril.php`. The initial database definition is in `domains.sql`.

## Requirements

- PHP 7.4 or newer (recommended).
- PHP extensions: PDO MySQL (`pdo_mysql`) and SimpleXML.
- PHP URL stream access enabled (`allow_url_fopen=On`) for the current API request implementation.
- MariaDB or MySQL.
- A WhoisXML API account and API key. API usage may be subject to account limits or charges.

## Local setup

### 1. Create the database

Create the database once:

```sql
CREATE DATABASE domaininfo
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;
```

Import the schema from the repository root:

```sh
mysql -u YOUR_DB_USER -p domaininfo < domains.sql
```

> **Data safety:** `domains.sql` currently contains `DROP TABLE IF EXISTS domains`. Importing it again deletes the existing `domains` table and its rows before recreating it. Back up any data first. For repeatable deployments, replace this dump-style script with a non-destructive migration.

### 2. Configure environment variables

Set the database connection values and API key in the environment of the PHP process. Do not commit real credentials to Git.

Bash:

```sh
export DB_HOST=127.0.0.1
export DB_NAME=domaininfo
export DB_USER=YOUR_DB_USER
export DB_PASS='YOUR_DB_PASSWORD'
export WHOISXML_API_KEY='YOUR_WHOISXML_API_KEY'
```

PowerShell:

```powershell
$env:DB_HOST = '127.0.0.1'
$env:DB_NAME = 'domaininfo'
$env:DB_USER = 'YOUR_DB_USER'
$env:DB_PASS = 'YOUR_DB_PASSWORD'
$env:WHOISXML_API_KEY = 'YOUR_WHOISXML_API_KEY'
```

The PHP script currently falls back to a local database host, the `root` database user, an empty database password, and a placeholder API key when variables are absent. Set every value explicitly, especially outside a local disposable development database.

### 3. Start the local PHP server

Run this from the repository root:

```sh
php -S 127.0.0.1:8000
```

Then open [http://127.0.0.1:8000/beril.php](http://127.0.0.1:8000/beril.php).

The built-in server is for local development, not production hosting. Keep it bound to localhost.

## Important security and data limitations

The current code is an early prototype. Before making it available to other people or exposing it to the internet:

- Add authentication and authorization. The page displays every saved registrant record, including contact details, to anyone who can open it.
- Change lookup submissions from GET to POST and add CSRF protection. GET requests currently trigger API calls and database writes, and put submitted domain names in the URL.
- Validate and cap batch size. The current code accepts an unlimited number of comma-separated values and processes them sequentially.
- Stop rendering raw database exception details to visitors; log diagnostic details server-side instead.
- Add request timeouts, HTTP status handling, API error handling, and clear per-domain result reporting.
- Confirm and correct the WhoisXML XML response mapping. The API response data is nested under `WhoisRecord` (with `registryData` also available); the current script reads registrant fields from the XML document root, so lookups may save empty registrant values. It also reads expiration only from `registryData`, which may be absent for some records.
- Decide how to handle repeat lookups. The current table allows duplicate rows for the same domain and stores date/time values as strings.
- Set a retention policy for registrant contact data and restrict database and export access.

These are known limitations of the current code, not features provided by this README.

## Current implementation notes

- Database writes use PDO prepared statements.
- API keys and database settings can be supplied through environment variables.
- The page loads jQuery and DataTables from public CDNs, so a browser needs access to those hosts.
- DataTables currently receives all saved rows at once; large histories should use server-side pagination.

## Project files

| File | Purpose |
| --- | --- |
| `beril.php` | Form handling, API request, database access, and results table |
| `domains.sql` | Initial `domains` table definition |

## Contributing and license

Work in your own fork or feature branch, and avoid committing API keys, database passwords, or real registrant data.

No license file is currently included. Until the repository owner selects and adds a license, reuse and redistribution permissions are not clearly granted.
