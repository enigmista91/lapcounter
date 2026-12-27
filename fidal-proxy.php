<?php
/**
 * Micro-proxy sicuro per l'importazione di pagine risultati/iscrizioni FIDAL (WISE).
 * Accetta esclusivamente URL sotto https://www.fidal.it/risultati/... per prevenire SSRF e abusi.
 */

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('X-Content-Type-Options: nosniff');

function sendJsonError($statusCode, $message) {
    http_response_code($statusCode);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(array('error' => $message));
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendJsonError(405, 'Metodo non consentito. Usa GET.');
}

$rawUrl = isset($_GET['url']) ? trim((string)$_GET['url']) : '';
if ($rawUrl === '' || strlen($rawUrl) > 500) {
    sendJsonError(400, 'Parametro url mancante o non valido.');
}

/**
 * Valida e canonizza un URL FIDAL.
 * Restituisce l'URL canonico sicuro oppure null se non valido.
 */
function validateAndCanonicalizeFidalUrl($url) {
    // Rimuove eventuale frammento (#g1, ecc.)
    $hashPos = strpos($url, '#');
    if ($hashPos !== false) {
        $url = substr($url, 0, $hashPos);
    }

    // Rifiuta caratteri di controllo o spazi
    if (preg_match('/[\x00-\x1F\x7F\s]/', $url)) {
        return null;
    }

    $parts = parse_url($url);
    if ($parts === false) {
        return null;
    }

    $scheme = isset($parts['scheme']) ? strtolower($parts['scheme']) : '';
    $host = isset($parts['host']) ? strtolower($parts['host']) : '';
    $path = isset($parts['path']) ? $parts['path'] : '';

    if ($scheme !== 'https' && $scheme !== 'http') {
        return null;
    }
    if ($host !== 'www.fidal.it' && $host !== 'fidal.it') {
        return null;
    }
    if (isset($parts['user']) || isset($parts['pass']) || isset($parts['port']) || isset($parts['query'])) {
        return null;
    }

    // Controllo path traversal e sequenze codificate sospette
    $lowerPath = strtolower($path);
    if (
        strpos($path, '/risultati/') !== 0 ||
        strpos($path, '..') !== false ||
        strpos($path, '//') !== false ||
        strpos($path, '\\') !== false ||
        strpos($lowerPath, '%2e') !== false ||
        strpos($lowerPath, '%2f') !== false ||
        strpos($lowerPath, '%5c') !== false
    ) {
        return null;
    }

    // Consente solo caratteri sicuri nel percorso
    if (!preg_match('#^/risultati/[A-Za-z0-9/_\.\-]+$#', $path)) {
        return null;
    }

    // Consente solo pagine .html, .htm oppure cartella finale /
    if (!preg_match('#(\.html?$|/$)#i', $path)) {
        return null;
    }

    return 'https://www.fidal.it' . $path;
}

/**
 * Risolve un header Location relativo o assoluto e lo ri-valida contro la whitelist FIDAL.
 */
function resolveRedirectUrl($currentUrl, $location) {
    $location = trim((string)$location);
    if ($location === '') {
        return null;
    }
    if (preg_match('#^https?://#i', $location)) {
        return validateAndCanonicalizeFidalUrl($location);
    }
    $parts = parse_url($currentUrl);
    $basePath = isset($parts['path']) ? $parts['path'] : '/risultati/';
    if (strpos($location, '/') === 0) {
        $resolved = 'https://www.fidal.it' . $location;
    } else {
        $dir = substr($basePath, 0, strrpos($basePath, '/') + 1);
        $resolved = 'https://www.fidal.it' . $dir . $location;
    }
    return validateAndCanonicalizeFidalUrl($resolved);
}

/**
 * Esegue una singola richiesta GET senza redirect automatici.
 * Restituisce array('status' => int, 'body' => string, 'location' => string|null, 'error' => string|null).
 */
function fetchOnce($url, $maxBytes) {
    $userAgent = 'ContagiriAtletica-FidalImporter/1.0 (+https://matteomircoli.it/contagiristatico/)';

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        if ($ch === false) {
            return array('status' => 0, 'body' => '', 'location' => null, 'error' => 'Impossibile inizializzare cURL.');
        }

        $redirectLocation = null;
        $receivedBytes = 0;
        $bodyChunks = '';
        $sizeExceeded = false;

        curl_setopt_array($ch, array(
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 6,
            CURLOPT_TIMEOUT => 12,
            CURLOPT_USERAGENT => $userAgent,
            CURLOPT_ENCODING => '',
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER => array(
                'Accept: text/html,application/xhtml+xml;q=0.9,*/*;q=0.8',
                'Accept-Language: it-IT,it;q=0.9'
            ),
            CURLOPT_HEADERFUNCTION => function ($ch, $headerLine) use (&$redirectLocation) {
                if (stripos($headerLine, 'Location:') === 0) {
                    $redirectLocation = trim(substr($headerLine, 9));
                }
                return strlen($headerLine);
            },
            CURLOPT_WRITEFUNCTION => function ($ch, $chunk) use (&$receivedBytes, &$bodyChunks, &$sizeExceeded, $maxBytes) {
                $len = strlen($chunk);
                $receivedBytes += $len;
                if ($receivedBytes > $maxBytes) {
                    $sizeExceeded = true;
                    return 0;
                }
                $bodyChunks .= $chunk;
                return $len;
            }
        ));

        $ok = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        if ($sizeExceeded) {
            return array('status' => 413, 'body' => '', 'location' => null, 'error' => 'Risposta FIDAL troppo grande.');
        }
        if ($ok === false) {
            return array('status' => 0, 'body' => '', 'location' => null, 'error' => 'Errore di connessione a FIDAL: ' . $curlError);
        }

        return array('status' => $status, 'body' => $bodyChunks, 'location' => $redirectLocation, 'error' => null);
    }

    // Fallback tramite file_get_contents se cURL non è disponibile
    if (!ini_get('allow_url_fopen')) {
        return array('status' => 0, 'body' => '', 'location' => null, 'error' => 'Server PHP senza cURL e allow_url_fopen disabilitato.');
    }

    $context = stream_context_create(array(
        'http' => array(
            'method' => 'GET',
            'timeout' => 12,
            'follow_location' => 0,
            'ignore_errors' => true,
            'header' => "User-Agent: {$userAgent}\r\nAccept: text/html,*/*;q=0.8\r\nAccept-Language: it-IT,it;q=0.9\r\n"
        ),
        'ssl' => array(
            'verify_peer' => true,
            'verify_peer_name' => true
        )
    ));

    $body = @file_get_contents($url, false, $context, 0, $maxBytes + 1);
    $headers = isset($http_response_header) && is_array($http_response_header) ? $http_response_header : array();

    if ($body === false) {
        return array('status' => 0, 'body' => '', 'location' => null, 'error' => 'Impossibile contattare il server FIDAL.');
    }
    if (strlen($body) > $maxBytes) {
        return array('status' => 413, 'body' => '', 'location' => null, 'error' => 'Risposta FIDAL troppo grande.');
    }

    $status = 0;
    $redirectLocation = null;
    foreach ($headers as $line) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#i', $line, $m)) {
            $status = (int)$m[1];
        } elseif (stripos($line, 'Location:') === 0) {
            $redirectLocation = trim(substr($line, 9));
        }
    }

    return array('status' => $status, 'body' => $body, 'location' => $redirectLocation, 'error' => null);
}

$targetUrl = validateAndCanonicalizeFidalUrl($rawUrl);
if ($targetUrl === null) {
    sendJsonError(403, 'URL non consentito: sono ammessi solo link di risultati FIDAL (https://www.fidal.it/risultati/...).');
}

$maxBytes = 2 * 1024 * 1024; // 2 MB
$maxRedirects = 2;
$response = null;

for ($attempt = 0; $attempt <= $maxRedirects; $attempt++) {
    $response = fetchOnce($targetUrl, $maxBytes);
    if ($response['error'] !== null) {
        $errCode = $response['status'] === 413 ? 413 : 502;
        sendJsonError($errCode, $response['error']);
    }

    if (in_array($response['status'], array(301, 302, 303, 307, 308), true) && $response['location'] !== null) {
        $nextUrl = resolveRedirectUrl($targetUrl, $response['location']);
        if ($nextUrl === null) {
            sendJsonError(403, 'Redirect verso un dominio o percorso non consentito.');
        }
        $targetUrl = $nextUrl;
        continue;
    }
    break;
}

if ($response['status'] === 404) {
    sendJsonError(404, 'Pagina non trovata su FIDAL (404). Verifica il link o controlla se le serie sono state pubblicate.');
}

if ($response['status'] < 200 || $response['status'] >= 300) {
    sendJsonError(502, 'Il server FIDAL ha restituito un errore (HTTP ' . $response['status'] . ').');
}

$html = $response['body'];

// Normalizza in UTF-8 se la pagina usa codifica legacy Windows-1252/ISO-8859-1
if (function_exists('mb_check_encoding') && function_exists('mb_convert_encoding')) {
    if (!mb_check_encoding($html, 'UTF-8')) {
        $html = mb_convert_encoding($html, 'UTF-8', 'Windows-1252');
    }
}

http_response_code(200);
header('Content-Type: text/html; charset=utf-8');
header('X-Fidal-Resolved-Url: ' . $targetUrl);
echo $html;
