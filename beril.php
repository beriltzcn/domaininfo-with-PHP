<?php
declare(strict_types=1);

$isHttps = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
session_set_cookie_params([
    'httponly' => true,
    'secure' => $isHttps,
    'samesite' => 'Strict',
]);
session_start();

if (!isset($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$dbHost = getenv('DB_HOST');
$dbName = getenv('DB_NAME');
$dbUser = getenv('DB_USER');
$dbPass = getenv('DB_PASS');
$apiKey = getenv('WHOISXML_API_KEY');
$maxDomainsPerRequest = 10;

$pdo = null;
$flash = $_SESSION['flash'] ?? ['success' => [], 'errors' => []];
unset($_SESSION['flash']);

$requiredConfig = [$dbHost, $dbName, $dbUser, $dbPass, $apiKey];
if (in_array(false, $requiredConfig, true) || trim((string) $apiKey) === '') {
    $flash['errors'][] = 'Application configuration is incomplete. Set all database variables and WHOISXML_API_KEY.';
} else {
    try {
        $dsn = "mysql:host={$dbHost};dbname={$dbName};charset=utf8mb4";
        $pdo = new PDO($dsn, (string) $dbUser, (string) $dbPass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
    } catch (PDOException $e) {
        error_log('Database connection failed: ' . $e->getMessage());
        $flash['errors'][] = 'Database connection failed. Check the server configuration.';
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!isset($_POST['csrf_token']) || !is_string($_POST['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])) {
        $flash['errors'][] = 'The form expired or could not be verified. Reload the page and try again.';
    } elseif ($pdo === null) {
        // Configuration or connection errors are already available in the flash messages.
    } elseif (!isset($_POST['domains']) || !is_string($_POST['domains'])) {
        $flash['errors'][] = 'Submit a comma-separated list of domain names.';
    } else {
        $domains = array_values(array_filter(array_map('trim', explode(',', $_POST['domains'])), static fn(string $domain): bool => $domain !== ''));
        $domains = array_values(array_unique(array_map('strtolower', $domains)));

        if (count($domains) === 0) {
            $flash['errors'][] = 'Enter at least one domain name.';
        } elseif (count($domains) > $maxDomainsPerRequest) {
            $flash['errors'][] = "Submit no more than {$maxDomainsPerRequest} domains at a time.";
        } else {
            $validDomains = true;
            foreach ($domains as $domain) {
                if (strlen($domain) > 253 || strpos($domain, '.') === false || filter_var($domain, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false) {
                    $validDomains = false;
                    break;
                }
            }

            if (!$validDomains) {
                $flash['errors'][] = 'The list contains an invalid domain. Use ASCII domain names such as example.com.';
            } else {
                $insertStmt = $pdo->prepare(
                    'INSERT INTO domains (domain, reg_ad, reg_email, reg_phone, reg_adres, domain_expire, dt_add)
                     VALUES (:domain, :reg_ad, :reg_email, :reg_phone, :reg_adres, :expire, NOW())'
                );

                foreach ($domains as $domain) {
                    $query = http_build_query([
                        'domainName' => $domain,
                        'outputFormat' => 'XML',
                    ]);
                    $url = 'https://www.whoisxmlapi.com/whoisserver/WhoisService?' . $query;
                    $context = stream_context_create([
                        'http' => [
                            'method' => 'GET',
                            'header' => "Authorization: Bearer {$apiKey}\r\nAccept: application/xml\r\n",
                            'timeout' => 100,
                            'ignore_errors' => true,
                        ],
                    ]);

                    $response = @file_get_contents($url, false, $context);
                    $statusCode = 0;
                    if (isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $matches)) {
                        $statusCode = (int) $matches[1];
                    }

                    if ($response === false || $statusCode < 200 || $statusCode >= 300) {
                        $flash['errors'][] = "Lookup failed for {$domain}. Check network access, API credentials, and account limits.";
                        continue;
                    }

                    $previousLibxmlSetting = libxml_use_internal_errors(true);
                    $xml = simplexml_load_string($response, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
                    libxml_clear_errors();
                    libxml_use_internal_errors($previousLibxmlSetting);

                    if ($xml === false) {
                        $flash['errors'][] = "The API returned an unreadable response for {$domain}.";
                        continue;
                    }

                    $record = $xml->getName() === 'WhoisRecord' ? $xml : ($xml->WhoisRecord ?? null);
                    if ($record === null) {
                        $flash['errors'][] = "The API returned no WHOIS record for {$domain}.";
                        continue;
                    }

                    $registryData = $record->registryData ?? null;
                    $registrant = $record->registrant ?? null;
                    $registryRegistrant = $registryData->registrant ?? null;
                    $readField = static function ($node, string $field): string {
                        return $node !== null && isset($node->{$field}) ? trim((string) $node->{$field}) : '';
                    };
                    $preferRegistrar = static function (string $field) use ($readField, $registrant, $registryRegistrant): string {
                        $value = $readField($registrant, $field);
                        return $value !== '' ? $value : $readField($registryRegistrant, $field);
                    };

                    $streetParts = [];
                    foreach (['street1', 'street2', 'street3', 'street4', 'city', 'state', 'postalCode', 'country'] as $field) {
                        $part = $preferRegistrar($field);
                        if ($part !== '') {
                            $streetParts[] = $part;
                        }
                    }

                    $expiration = $readField($record, 'expiresDate');
                    if ($expiration === '') {
                        $expiration = $readField($registryData, 'expiresDate');
                    }

                    try {
                        $insertStmt->execute([
                            ':domain' => $domain,
                            ':reg_ad' => $preferRegistrar('name'),
                            ':reg_email' => $preferRegistrar('email'),
                            ':reg_phone' => $preferRegistrar('telephone'),
                            ':reg_adres' => implode(', ', $streetParts),
                            ':expire' => $expiration,
                        ]);
                        $flash['success'][] = "Saved WHOIS data for {$domain}.";
                    } catch (PDOException $e) {
                        error_log("Failed to save WHOIS data for {$domain}: " . $e->getMessage());
                        $flash['errors'][] = "Could not save the result for {$domain}. Check the database schema and server logs.";
                    }
                }
            }
        }
    }

    $_SESSION['flash'] = $flash;
    header('Location: ' . strtok($_SERVER['REQUEST_URI'], '?'), true, 303);
    exit;
}

$records = [];
if ($pdo !== null) {
    try {
        $stmt = $pdo->query('SELECT id, domain, reg_ad, reg_email, reg_phone, reg_adres, domain_expire, dt_add FROM domains ORDER BY id DESC');
        $records = $stmt->fetchAll();
    } catch (PDOException $e) {
        error_log('Failed to load domain records: ' . $e->getMessage());
        $flash['errors'][] = 'Could not load saved records. Check the database schema and server logs.';
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Domain WHOIS Info</title>
    <script src="https://code.jquery.com/jquery-3.6.3.min.js"></script>
    <link rel="stylesheet" type="text/css" href="https://cdn.datatables.net/v/dt/jszip-2.5.0/dt-1.13.2/b-2.3.4/b-colvis-2.3.4/b-html5-2.3.4/r-2.4.0/sc-2.0.7/datatables.min.css"/>
    <script type="text/javascript" src="https://cdn.datatables.net/v/dt/jszip-2.5.0/dt-1.13.2/b-2.3.4/b-colvis-2.3.4/b-html5-2.3.4/r-2.4.0/sc-2.0.7/datatables.min.js"></script>
</head>
<body>
<form action="" method="post">
    <label for="domains">Domains (comma-separated, up to <?= $maxDomainsPerRequest ?>)</label><br>
    <textarea id="domains" name="domains" style="width:100%;height:150px" placeholder="example.com, example.org" required></textarea>
    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8') ?>">
    <br>
    <button type="submit">Look up domains</button>
    <br><br>
</form>

<?php foreach ($flash['success'] as $message): ?>
    <p style="color:#187a38;"><?= htmlspecialchars($message, ENT_QUOTES, 'UTF-8') ?></p>
<?php endforeach; ?>
<?php foreach ($flash['errors'] as $message): ?>
    <p style="color:#b00020;"><?= htmlspecialchars($message, ENT_QUOTES, 'UTF-8') ?></p>
<?php endforeach; ?>

<h3>Saved records</h3>
<table style="width:100%" border="1" id="t">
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
            <?php foreach ($row as $value): ?>
                <td><?= htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8') ?></td>
            <?php endforeach; ?>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>

<script>
    $("#t").DataTable({
        dom: 'Bfrtip',
        buttons: ['colvis', 'excel']
    });
</script>
</body>
</html>
