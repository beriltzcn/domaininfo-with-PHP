# domaininfo-with-PHP

Bulk domain WHOIS lookup tool built with PHP, WhoisXML API, MariaDB/MySQL, and jQuery DataTables with Excel export support.

## Features

- **Bulk Domain Input:** Submit multiple comma-separated domain names at once.
- **WHOIS Lookup:** Fetches registrant details (name, email, phone, address) and domain expiration date via the [WhoisXML API](https://www.whoisxmlapi.com/).
- **Database Storage:** Persists queried domain records in a MariaDB/MySQL `domains` table using PHP PDO prepared statements.
- **Interactive Table & Excel Export:** Displays stored records with [jQuery DataTables](https://datatables.net/), supporting search, column visibility (`colvis`), and Excel (`.xlsx`) export.

## Tech Stack

- **Backend:** PHP (PDO, SimpleXML)
- **Database:** MariaDB / MySQL
- **Frontend:** HTML, jQuery 3.6, DataTables 1.13 (Buttons, JSZip, Responsive, Scroller)
- **External API:** WhoisXML API

## Project Structure

- `beril.php` — Main application script (input form, WHOIS API integration, database storage, and DataTables view).
- `domains.sql` — SQL schema for the `domains` table.

## Setup & Usage

1. **Create the database and import the schema:**
   ```sql
   CREATE DATABASE domaininfo CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
   ```
   ```bash
   mysql -u root -p domaininfo < domains.sql
   ```

2. **Set environment variables:**
   ```bash
   export DB_HOST=127.0.0.1
   export DB_NAME=domaininfo
   export DB_USER=root
   export DB_PASS=your_password
   export WHOISXML_API_KEY=your_whoisxml_api_key
   ```

3. **Run locally with PHP's built-in server:**
   ```bash
   php -S localhost:8000
   ```
   Then open `http://localhost:8000/beril.php` in your browser.
