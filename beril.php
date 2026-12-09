<?php
declare(strict_types=1);

/*
 * Domain WHOIS Info — single-file tool (PHP 8.0+, ext-pdo_mysql, ext-curl, ext-simplexml, ext-mbstring)
 *
 * Environment variables:
 *   DB_HOST, DB_NAME, DB_USER, DB_PASS   database connection
 *   WHOISXML_API_KEY                     your WhoisXML API key
 *   APP_USER, APP_PASS_HASH              enables HTTP Basic auth for remote access.
 *                                        Create the hash with:
 *                                        php -r "echo password_hash('your-password', PASSWORD_DEFAULT);"
 *                                        If these are NOT set, the page only opens from localhost.
 *
 * Optional (recommended, run once after removing duplicate rows):
 *   ALTER TABLE domains ADD UNIQUE KEY uq_domain (domain);
 */

const MAX_DOMAINS_PER_REQUEST = 25;
const MAX_INPUT_LENGTH        = 10000;
const MAX_RECORDS_SHOWN       = 10000;
const MAX_API_RESPONSE_BYTES  = 2000000;

ini_set('display_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

/* ------------------------------------------------------------------ */
/* Security headers                                                    */
/* ------------------------------------------------------------------ */
$nonce = base64_encode(random_bytes(16));
header_remove('X-Powered-By');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');
header(
    "Content-Security-Policy: default-src 'none'; "
    . "script-src 'nonce-{$nonce}' https://code.jquery.com https://cdn.datatables.net; "
    . "style-src 'self' 'unsafe-inline' https://cdn.datatables.net; "
    . "img-src 'self' data: https://cdn.datatables.net; "
    . "font-src 'self' https://cdn.datatables.net; "
    . "connect-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'"
);

/* ------------------------------------------------------------------ */
/* Helpers                                                             */
/* ------------------------------------------------------------------ */
function h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function require_access(): void
{
    $user = (string) (getenv('APP_USER') ?: '');
    $hash = (string) (getenv('APP_PASS_HASH') ?: '');

    if ($user !== '' && $hash !== '') {
        $u = $_SERVER['PHP_AUTH_USER'] ?? null;
        $p = $_SERVER['PHP_AUTH_PW'] ?? null;

        if ($u === null) {
            $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
            if (is_string($auth) && stripos($auth, 'basic ') === 0) {
                $decoded = base64_decode(substr($auth, 6), true);
                if ($decoded !== false && str_contains($decoded, ':')) {
                    [$u, $p] = explode(':', $decoded, 2);
                }
            }
        }

        $passOk = password_verify((string) $p, $hash);
        $userOk = hash_equals($user, (string) $u);
        if (!($passOk && $userOk)) {
            header('WWW-Authenticate: Basic realm="Domain WHOIS", charset="UTF-8"');
            http_response_code(401);
            exit('Authentication required.');
        }
        return;
    }

    $ip = $_SERVER['REMOTE_ADDR'] ?? '';
    if (!in_array($ip, ['127.0.0.1', '::1'], true)) {
        http_response_code(403);
        exit('Access denied. Set APP_USER and APP_PASS_HASH to enable remote access.');
    }
}

function start_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'secure'   => $https,
        'httponly' => true,
        'samesite' => 'Strict',
    ]);
    session_name('whois_sid');
    session_start();
}

/** Turns a raw user entry into a clean, valid hostname or null. */
function normalize_domain(string $raw): ?string
{
    $d = strtolower(trim($raw));
    $d = (string) preg_replace('~^[a-z][a-z0-9+.-]*://~', '', $d);   // strip scheme
    $d = (string) preg_replace('~[/?#:].*$~', '', $d);               // strip path, query, port
    $d = rtrim($d, '.');

    if ($d === '') {
        return null;
    }
    if (preg_match('/[^\x00-\x7F]/', $d) === 1) {
        // Internationalized domain: convert to punycode, or reject if intl is unavailable.
        if (!function_exists('idn_to_ascii') || !defined('INTL_IDNA_VARIANT_UTF46')) {
            return null;
        }
        $ascii = idn_to_ascii($d, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTF46);
        if ($ascii === false) {
            return null;
        }
        $d = $ascii;
    }
    if (strlen($d) > 253 || !str_contains($d, '.') || filter_var($d, FILTER_VALIDATE_IP) !== false) {
        return null;
    }
    if (filter_var($d, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false) {
        return null;
    }
    return $d;
}

function clean(string $value, int $max = 255): string
{
    $value = mb_scrub($value);
    $value = (string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value);
    $value = trim((string) preg_replace('/\s+/u', ' ', $value));
    return mb_substr($value, 0, $max);
}

function normalize_date(string $value): ?string
{
    $value = trim($value);
    if ($value === '') {
        return null;
    }
    try {
        $dt = new DateTimeImmutable($value);
    } catch (Throwable) {
        return null;
    }
    return $dt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
}

/** Calls the WhoisXML API. Never includes the URL (API key) in exception messages. */
function fetch_whois(string $domain, string $apiKey): SimpleXMLElement
{
    $url = 'https://www.whoisxmlapi.com/whoisserver/WhoisService?' . http_build_query([
        'apiKey'       => $apiKey,
        'domainName'   => $domain,
        'outputFormat' => 'XML',
    ]);

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_HTTPHEADER     => ['Accept: application/xml'],
    ]);
    $body   = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);

    if ($body === false) {
        throw new RuntimeException('could not reach the WHOIS service (network error or timeout)');
    }
    if ($status === 401 || $status === 403) {
        throw new RuntimeException('the WHOIS service rejected the API key or quota');
    }
    if ($status === 429) {
        throw new RuntimeException('the WHOIS service rate limit was hit, try again later');
    }
    if ($status < 200 || $status >= 300) {
        throw new RuntimeException("the WHOIS service returned HTTP {$status}");
    }
    if (strlen((string) $body) > MAX_API_RESPONSE_BYTES) {
        throw new RuntimeException('the WHOIS response was unexpectedly large');
    }

    $prev = libxml_use_internal_errors(true);
    $xml  = simplexml_load_string((string) $body, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
    libxml_clear_errors();
    libxml_use_internal_errors($prev);

    if ($xml === false) {
        throw new RuntimeException('the WHOIS response was not valid XML');
    }
    if ($xml->getName() === 'ErrorMessage') {
        throw new RuntimeException('the WHOIS service reported an error: ' . clean((string) $xml->msg, 150));
    }
    return $xml;
}

/* ------------------------------------------------------------------ */
/* Access control, session, CSRF                                       */
/* ------------------------------------------------------------------ */
require_access();
start_session();

if (empty($_SESSION['csrf']) || !is_string($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['csrf'];

$flash = $_SESSION['flash'] ?? ['errors' => [], 'notices' => []];
unset($_SESSION['flash']);
$errors  = array_map('strval', $flash['errors'] ?? []);
$notices = array_map('strval', $flash['notices'] ?? []);

/* ------------------------------------------------------------------ */
/* Database                                                            */
/* ------------------------------------------------------------------ */
$dbHost = getenv('DB_HOST') ?: '127.0.0.1';
$dbName = getenv('DB_NAME') ?: 'domaininfo';
$dbUser = getenv('DB_USER') ?: 'root';
$dbPass = getenv('DB_PASS') ?: '';
$apiKey = getenv('WHOISXML_API_KEY') ?: 'YOUR_API_KEY';

$pdo = null;
try {
    $pdo = new PDO(
        "mysql:host={$dbHost};dbname={$dbName};charset=utf8mb4",
        $dbUser,
        $dbPass,
        [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]
    );
} catch (PDOException $e) {
    error_log('WHOIS tool: database connection failed: ' . $e->getMessage());
    $errors[] = 'Database connection failed. Check the server configuration and error log.';
}

/* ------------------------------------------------------------------ */
/* Handle lookup (POST, then redirect)                                 */
/* ------------------------------------------------------------------ */
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $token = $_POST['csrf'] ?? '';
    if (!is_string($token) || !hash_equals($csrf, $token)) {
        http_response_code(403);
        exit('Invalid or expired request. Go back, reload the page and try again.');
    }

    $newErrors  = [];
    $newNotices = [];
    $input      = $_POST['domains'] ?? '';

    if ($pdo === null) {
        $newErrors[] = 'Database connection failed. Check the server configuration and error log.';
    } elseif (!is_string($input) || trim($input) === '') {
        $newErrors[] = 'Please enter at least one domain.';
    } elseif (strlen($input) > MAX_INPUT_LENGTH) {
        $newErrors[] = 'The domain list is too long.';
    } elseif ($apiKey === '' || $apiKey === 'YOUR_API_KEY') {
        $newErrors[] = 'Please set the WHOISXML_API_KEY environment variable before running lookups.';
    } else {
        // Release the session lock while the (slow) API calls run.
        session_write_close();
        set_time_limit(MAX_DOMAINS_PER_REQUEST * 20 + 30);

        $parts   = preg_split('/[\s,;]+/', $input, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $domains = [];
        foreach ($parts as $part) {
            $domain = normalize_domain($part);
            if ($domain === null) {
                $newErrors[] = 'Skipped invalid domain: ' . mb_substr($part, 0, 80);
                continue;
            }
            $domains[$domain] = true;   // de-duplicates
        }
        $domains = array_keys($domains);

        if (count($domains) > MAX_DOMAINS_PER_REQUEST) {
            $newNotices[] = 'Only the first ' . MAX_DOMAINS_PER_REQUEST . ' domains were processed. Submit the rest in another batch.';
            $domains = array_slice($domains, 0, MAX_DOMAINS_PER_REQUEST);
        }

        $find   = $pdo->prepare('SELECT id FROM domains WHERE domain = :domain ORDER BY id DESC LIMIT 1');
        $insert = $pdo->prepare(
            'INSERT INTO domains (domain, reg_ad, reg_email, reg_phone, reg_adres, domain_expire, dt_add)
             VALUES (:domain, :reg_ad, :reg_email, :reg_phone, :reg_adres, :expire, NOW())'
        );
        $update = $pdo->prepare(
            'UPDATE domains
                SET reg_ad = :reg_ad, reg_email = :reg_email, reg_phone = :reg_phone,
                    reg_adres = :reg_adres, domain_expire = :expire
              WHERE id = :id'
        );

        foreach ($domains as $domain) {
            try {
                $xml = fetch_whois($domain, $apiKey);

                $reg = $xml->registrant;
                if (clean((string) $reg->name) === '' && isset($xml->registryData->registrant)) {
                    $reg = $xml->registryData->registrant;
                }

                $expire = normalize_date((string) $xml->registryData->expiresDate)
                       ?? normalize_date((string) $xml->expiresDate);

                $values = [
                    ':reg_ad'    => clean((string) $reg->name),
                    ':reg_email' => clean((string) $reg->email),
                    ':reg_phone' => clean((string) $reg->telephone, 64),
                    ':reg_adres' => clean(trim((string) $reg->street1 . ' ' . (string) $reg->city)),
                    ':expire'    => $expire,
                ];

                $find->execute([':domain' => $domain]);
                $existingId = $find->fetchColumn();

                if ($existingId !== false) {
                    $update->execute($values + [':id' => (int) $existingId]);
                    $newNotices[] = "{$domain}: updated existing record.";
                } else {
                    $insert->execute($values + [':domain' => $domain]);
                    $newNotices[] = "{$domain}: saved.";
                }
            } catch (RuntimeException $e) {
                $newErrors[] = "{$domain}: " . $e->getMessage() . '.';
            } catch (PDOException $e) {
                error_log("WHOIS tool: database error for {$domain}: " . $e->getMessage());
                $newErrors[] = "{$domain}: could not be saved (database error).";
            }
        }
    }

    start_session();
    $_SESSION['flash'] = ['errors' => $newErrors, 'notices' => $newNotices];

    $target = $_SERVER['SCRIPT_NAME'] ?? '/';
    header('Location: ' . $target, true, 303);
    exit;
}

/* ------------------------------------------------------------------ */
/* Load records                                                        */
/* ------------------------------------------------------------------ */
$records = [];
if ($pdo !== null) {
    try {
        $stmt = $pdo->query(
            'SELECT id, domain, reg_ad, reg_email, reg_phone, reg_adres, domain_expire, dt_add
               FROM domains ORDER BY id DESC LIMIT ' . (int) MAX_RECORDS_SHOWN
        );
        $records = $stmt->fetchAll();
    } catch (PDOException $e) {
        error_log('WHOIS tool: could not load records: ' . $e->getMessage());
        $errors[] = 'Could not load saved records. Check that the "domains" table exists.';
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Domain WHOIS Info</title>
    <style>
        #domains { width: 100%; height: 150px; }
        #t { width: 100%; }
        .msg-error  { color: #b00020; margin: 4px 0; }
        .msg-notice { color: #2e5e2e; margin: 4px 0; }
    </style>
    <script src="https://code.jquery.com/jquery-3.6.3.min.js"></script>
    <link rel="stylesheet" type="text/css" href="https://cdn.datatables.net/v/dt/jszip-2.5.0/dt-1.13.2/b-2.3.4/b-colvis-2.3.4/b-html5-2.3.4/r-2.4.0/sc-2.0.7/datatables.min.css"/>
    <script type="text/javascript" src="https://cdn.datatables.net/v/dt/jszip-2.5.0/dt-1.13.2/b-2.3.4/b-colvis-2.3.4/b-html5-2.3.4/r-2.4.0/sc-2.0.7/datatables.min.js"></script>
</head>
<body>

<form id="lookup-form" action="" method="post" autocomplete="off">
    <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
    <label for="domains">Domain List (*)</label><br>
    <textarea id="domains" name="domains" maxlength="<?= (int) MAX_INPUT_LENGTH ?>" placeholder="Enter domain names separated with , (or one per line). Max <?= (int) MAX_DOMAINS_PER_REQUEST ?> per batch." required></textarea>
    <br>
    <button type="submit">SEND</button>
    <br><br>
</form>

<?php foreach ($errors as $message): ?>
    <p class="msg-error"><?= h($message) ?></p>
<?php endforeach; ?>
<?php foreach ($notices as $message): ?>
    <p class="msg-notice"><?= h($message) ?></p>
<?php endforeach; ?>

<h3>Records :</h3>
<table border="1" id="t">
    <thead>
    <tr>
        <th>ID</th>
        <th>Domain</th>
        <th>Name</th>
        <th>E-Mail</th>
        <th>Phone</th>
        <th>Address</th>
        <th>Expire Date</th>
        <th>Add Date</th>
    </tr>
    </thead>
    <tbody>
    <?php foreach ($records as $row): ?>
        <tr>
            <td><?= h((string) $row['id']) ?></td>
            <td><?= h((string) $row['domain']) ?></td>
            <td><?= h((string) $row['reg_ad']) ?></td>
            <td><?= h((string) $row['reg_email']) ?></td>
            <td><?= h((string) $row['reg_phone']) ?></td>
            <td><?= h((string) $row['reg_adres']) ?></td>
            <td><?= h((string) $row['domain_expire']) ?></td>
            <td><?= h((string) $row['dt_add']) ?></td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>

<script nonce="<?= h($nonce) ?>">
    (function () {
        var form = document.getElementById('lookup-form');
        var btn = form.querySelector('button[type="submit"]');

        form.addEventListener('submit', function () {
            btn.disabled = true;
            btn.textContent = 'LOOKING UP...';
        });
        window.addEventListener('pageshow', function () {
            btn.disabled = false;
            btn.textContent = 'SEND';
        });

        if (window.jQuery && window.jQuery.fn.DataTable) {
            window.jQuery('#t').DataTable({
                dom: 'Bfrtip',
                buttons: ['colvis', 'excel'],
                order: [[0, 'desc']],
                pageLength: 25
            });
        }
    })();
</script>
</body>
</html>
