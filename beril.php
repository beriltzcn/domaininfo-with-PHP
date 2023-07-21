<?php
declare(strict_types=1);

$dbHost = getenv('DB_HOST') ?: '127.0.0.1';
$dbName = getenv('DB_NAME') ?: 'domaininfo';
$dbUser = getenv('DB_USER') ?: 'root';
$dbPass = getenv('DB_PASS') ?: '';
$apiKey = getenv('WHOISXML_API_KEY') ?: 'YOUR_API_KEY';

$errorMessage = null;
$pdo = null;

try {
    $dsn = "mysql:host={$dbHost};dbname={$dbName};charset=utf8mb4";
    $pdo = new PDO($dsn, $dbUser, $dbPass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
} catch (PDOException $e) {
    $errorMessage = 'Database connection failed: ' . $e->getMessage();
}

if ($pdo !== null && isset($_GET['domains']) && trim((string) $_GET['domains']) !== '') {
    if ($apiKey === '' || $apiKey === 'YOUR_API_KEY') {
        $errorMessage = 'Please set the WHOISXML_API_KEY environment variable before running lookups.';
    } else {
        $domains = explode(',', (string) $_GET['domains']);
        $insertStmt = $pdo->prepare(
            'INSERT INTO domains (domain, reg_ad, reg_email, reg_phone, reg_adres, domain_expire, dt_add)
             VALUES (:domain, :reg_ad, :reg_email, :reg_phone, :reg_adres, :expire, NOW())'
        );

        foreach ($domains as $rawDomain) {
            $domain = trim($rawDomain);
            if ($domain === '') {
                continue;
            }

            $url = 'https://www.whoisxmlapi.com/whoisserver/WhoisService?apiKey='
                . urlencode($apiKey)
                . '&domainName=' . urlencode($domain);

            $data = @file_get_contents($url);
            if ($data === false) {
                $errorMessage = "Failed to fetch WHOIS data for {$domain}.";
                continue;
            }

            libxml_use_internal_errors(true);
            $xml = simplexml_load_string($data);
            libxml_clear_errors();

            if ($xml === false) {
                $errorMessage = "Invalid XML response received for {$domain}.";
                continue;
            }

            $street = trim((string) ($xml->registrant->street1 ?? ''));
            $city = trim((string) ($xml->registrant->city ?? ''));
            $address = trim($street . ' ' . $city);

            $insertStmt->execute([
                ':domain'    => $domain,
                ':reg_ad'    => (string) ($xml->registrant->name ?? ''),
                ':reg_email' => (string) ($xml->registrant->email ?? ''),
                ':reg_phone' => (string) ($xml->registrant->telephone ?? ''),
                ':reg_adres' => $address,
                ':expire'    => (string) ($xml->registryData->expiresDate ?? ''),
            ]);
        }
    }
}

$records = [];
if ($pdo !== null) {
    $stmt = $pdo->query('SELECT id, domain, reg_ad, reg_email, reg_phone, reg_adres, domain_expire, dt_add FROM domains ORDER BY id DESC');
    $records = $stmt->fetchAll();
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Domain WHOIS Info</title>
    <script src="https://code.jquery.com/jquery-3.6.3.min.js"></script>
    <link rel="stylesheet" type="text/css" href="https://cdn.datatables.net/v/dt/jszip-2.5.0/dt-1.13.2/b-2.3.4/b-colvis-2.3.4/b-html5-2.3.4/r-2.4.0/sc-2.0.7/datatables.min.css"/>
    <script type="text/javascript" src="https://cdn.datatables.net/v/dt/jszip-2.5.0/dt-1.13.2/b-2.3.4/b-colvis-2.3.4/b-html5-2.3.4/r-2.4.0/sc-2.0.7/datatables.min.js"></script>
</head>
<body>

<form action="" method="get">
    <label for="domains">Domain List (*)</label><br>
    <textarea id="domains" name="domains" style="width:100%;height:150px" placeholder="Enter domain names separated with ," required></textarea>
    <br>
    <button type="submit">SEND</button>
    <br><br>
</form>

<?php if ($errorMessage !== null): ?>
    <p style="color:#b00020;"><?= htmlspecialchars($errorMessage, ENT_QUOTES, 'UTF-8') ?></p>
<?php endif; ?>

<h3>Records :</h3>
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
