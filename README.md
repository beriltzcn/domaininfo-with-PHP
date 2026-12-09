# Domain WHOIS Lookup (PHP)

A small PHP application for looking up domain registration data with the [WhoisXML API](https://whois.whoisxmlapi.com/), saving selected fields in MariaDB/MySQL, and browsing or exporting saved results with DataTables.

## Features

- Submit up to 10 comma-separated domains per request.
- Fetch WHOIS/RDAP data from WhoisXML API.
- Store domain, registrant name, email, phone, address, expiration value, and lookup timestamp.
- Browse saved rows with table search, column visibility, and Excel export.
- Use PDO prepared statements for database writes.

The application is a single PHP page: `beril.php`. The initial database definition is in `domains.sql`.

## Requirements

- PHP 7.4 or newer.
- PHP extensions: PDO MySQL (`pdo_mysql`) and SimpleXML.
- PHP URL stream access enabled (`allow_url_fopen=On`).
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

Import the starter schema from the repository root:

```sh
mysql -u YOUR_DB_USER -p domaininfo < domains.sql
```

The script uses `CREATE TABLE IF NOT EXISTS`, so rerunning it will not drop existing rows. It only creates the initial table; it does not update columns in a database created from an older version of the schema. Back up existing data and prepare a migration before changing an existing installation.

### 2. Configure environment variables

Set these variables in the environment used by the PHP process. The application requires all five variables to be present; an empty database password is allowed only if your database is configured that way. Never commit real credentials to Git.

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

### 3. Start the local PHP server

Run this from the repository root:

```sh
php -S 127.0.0.1:8000
```

Open [http://127.0.0.1:8000/beril.php](http://127.0.0.1:8000/beril.php).

The PHP built-in server is for local development. Keep it bound to localhost; do not use it as a production server.

## Security and operational notes

This is still a small prototype. Before making it available to other people:

- Add authentication and authorization. The page displays all saved registrant contact details to anyone who can reach it.
- Restrict access at the web server or network layer until application authentication is implemented.
- Add rate limiting and usage controls to protect the API key and paid API quota. Requests are processed sequentially and can take a long time if the API is slow.
- Set a retention policy for registrant contact data and protect database backups and Excel exports.
- For larger workloads, move lookups to a background queue and paginate the records server-side.

The form uses POST, validates the batch, allows at most 10 domains, uses a CSRF token, and redirects after submission to avoid accidental repeat submissions on refresh. The API request has a 100-second timeout and sends the API key in an Authorization header. Database and API errors are logged or summarized without exposing raw server errors in the page.

The XML parser reads registrant and expiration fields from the WhoisXML `WhoisRecord` structure and falls back to `registryData` where available. Some domains have incomplete or privacy-redacted WHOIS data, so empty contact fields can still be a valid API result.

## Project files

| File | Purpose |
| --- | --- |
| `beril.php` | Form handling, API request, database access, and results table |
| `domains.sql` | Non-destructive starter table definition |

## Current limitations

- Repeated lookups create new historical rows; they do not update an existing domain row.
- Expiration is retained as provider text because WHOIS date formats can vary. Fresh databases use a datetime type only for the local lookup timestamp.
- The results table loads all saved rows into the page. Use server-side pagination for large datasets.
- jQuery and DataTables are loaded from public CDNs, so browsers need access to those hosts.
- No license file is included. Until the repository owner adds a license, reuse and redistribution permissions are not clearly granted.

## Contributing

Work in your own fork or feature branch. Do not commit API keys, database passwords, or real registrant data.
