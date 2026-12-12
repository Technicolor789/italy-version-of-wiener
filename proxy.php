<?php
// Proxy GTFS-RT autonomo: scarica un feed .pb, mette in cache, filtra per fermata.
//
// Feed GTFS-RT:
// ?feed=NOME                       feed completo (.pb)
// ?feed=NOME&stops=ID1,ID2         solo le corse che passano da quelle fermate (.pb)
// ?feed=NOME&stops=ID&format=json  corse filtrate in JSON leggibile
// ?feed=NOME&sample=1              elenco stop_id presenti nel feed
// ?feed=NOME&stops=PLT&like=1      cerca stop_id contenenti il testo
//
// ViaggiaTreno:
// ?feed=viaggiatreno&stops=S01700&tipo=partenze&format=json
// ?feed=viaggiatreno&stops=S01700&tipo=arrivi&format=json
// ?feed=viaggiatreno&stops=S01700&tipo=partenze
// ?feed=viaggiatreno&stops=S01700&tipo=arrivi

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');
header('Access-Control-Max-Age: 86400');

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

$FEEDS = [
    'toscana'                => 'https://regionetoscana.smartregion.toscana.it/mobility/artifacts/gtfs-rt/trip-updates',
    'atac_roma'              => 'https://romamobilita.it/sites/default/files/rome_rtgtfs_trip_updates_feed.pb',
    'actv_veneto'            => 'https://tpl.actv.it/aut/GTFSRT/tripUpdates',
    'busitalia_veneto'       => 'https://gtfs-biv.fsbusitalia.com/GTFSRT-BIV/start-gtfs-rt-trip-updates-fc.pb',
    'busitalia_tram'         => 'https://gtfs-biv.fsbusitalia.com/GTFSRT-BIV-TRAM/gtfs-rt-trip-updates.pb',
    'autoguidovie_lombardia' => 'https://proxy.busone.app/autoguidovie/gtfs-rt/trip-updates.pb',
    'trenitalia_nazionale'   => 'https://proxy.busone.app/trenitalia/gtfs-rt/trip-updates.pb',
];

const CACHE_TTL = 15;
const VIAGGIATRENO_CACHE_TTL = 30;
const VIAGGIATRENO_FALLBACK_TTL = 600;

function fail(int $code, array $data): void
{
    header('Content-Type: application/json; charset=utf-8');
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    exit;
}

// ---------- Lettura protobuf (wire format) ----------

function pb_varint(string $b, int &$p): int
{
    $r = 0;
    $s = 0;
    $n = strlen($b);

    while ($p < $n) {
        $c = ord($b[$p++]);
        $r |= ($c & 0x7f) << $s;

        if (!($c & 0x80)) {
            return $r;
        }

        $s += 7;

        if ($s > 63) {
            break;
        }
    }

    return $r;
}

function pb_fields(string $b): array
{
    $out = [];
    $p = 0;
    $n = strlen($b);

    while ($p < $n) {
        $start = $p;
        $tag = pb_varint($b, $p);
        $f = $tag >> 3;
        $w = $tag & 7;
        $v = null;
        $d = null;

        if ($w === 0) {
            $v = pb_varint($b, $p);
        } elseif ($w === 1) {
            $d = substr($b, $p, 8);
            $p += 8;
        } elseif ($w === 2) {
            $len = pb_varint($b, $p);
            $d = substr($b, $p, $len);
            $p += $len;
        } elseif ($w === 5) {
            $d = substr($b, $p, 4);
            $p += 4;
        } else {
            throw new RuntimeException('Wire type non valido: ' . $w);
        }

        if ($p > $n || $f < 1) {
            throw new RuntimeException('Dati protobuf troncati');
        }

        $out[] = [
            'f' => $f,
            'w' => $w,
            'v' => $v,
            'd' => $d,
            'raw' => substr($b, $start, $p - $start),
        ];
    }

    return $out;
}

function pb_first(array $fields, int $f)
{
    foreach ($fields as $x) {
        if ($x['f'] === $f) {
            return $x;
        }
    }

    return null;
}

function parse_feed(string $body): array
{
    $header = '';
    $entities = [];

    foreach (pb_fields($body) as $top) {
        if ($top['f'] === 1 && $top['w'] === 2) {
            $header = $top['raw'];
        } elseif ($top['f'] === 2 && $top['w'] === 2) {
            $ef = pb_fields($top['d']);
            $id = '';
            $tu = null;

            foreach ($ef as $x) {
                if ($x['f'] === 1 && $x['w'] === 2) {
                    $id = $x['d'];
                } elseif ($x['f'] === 3 && $x['w'] === 2) {
                    $tu = pb_fields($x['d']);
                }
            }

            $entities[] = [
                'raw' => $top['raw'],
                'id' => $id,
                'tu' => $tu,
            ];
        }
    }

    return [$header, $entities];
}

function entity_stop_ids(?array $tu): array
{
    $ids = [];

    if ($tu === null) {
        return $ids;
    }

    foreach ($tu as $x) {
        if ($x['f'] === 2 && $x['w'] === 2) {
            foreach (pb_fields($x['d']) as $s) {
                if ($s['f'] === 4 && $s['w'] === 2) {
                    $ids[] = $s['d'];
                }
            }
        }
    }

    return $ids;
}

function stop_matches(string $stopId, array $wanted, bool $like): bool
{
    foreach ($wanted as $w) {
        if ($like ? stripos($stopId, $w) !== false : $stopId === $w) {
            return true;
        }
    }

    return false;
}

function filter_feed(string $body, array $wanted, bool $like): string
{
    [$header, $entities] = parse_feed($body);
    $out = $header;

    foreach ($entities as $e) {
        foreach (entity_stop_ids($e['tu']) as $sid) {
            if (stop_matches($sid, $wanted, $like)) {
                $out .= $e['raw'];
                break;
            }
        }
    }

    return $out;
}

function decode_event(string $data): array
{
    $r = ['delay' => null, 'time' => null];

    foreach (pb_fields($data) as $x) {
        if ($x['f'] === 1 && $x['w'] === 0) {
            $r['delay'] = $x['v'];
        } elseif ($x['f'] === 2 && $x['w'] === 0) {
            $r['time'] = $x['v'];
        }
    }

    return $r;
}

function feed_to_json(string $body, array $wanted, bool $like): array
{
    [, $entities] = parse_feed($body);
    $res = [];

    foreach ($entities as $e) {
        if ($e['tu'] === null) {
            continue;
        }

        $trip = [
            'trip_id' => null,
            'route_id' => null,
            'start_time' => null,
        ];

        $stops = [];

        foreach ($e['tu'] as $x) {
            if ($x['f'] === 1 && $x['w'] === 2) {
                foreach (pb_fields($x['d']) as $t) {
                    if ($t['w'] !== 2) {
                        continue;
                    }

                    if ($t['f'] === 1) {
                        $trip['trip_id'] = $t['d'];
                    } elseif ($t['f'] === 2) {
                        $trip['start_time'] = $t['d'];
                    } elseif ($t['f'] === 5) {
                        $trip['route_id'] = $t['d'];
                    }
                }
            } elseif ($x['f'] === 2 && $x['w'] === 2) {
                $sf = pb_fields($x['d']);
                $sid = pb_first($sf, 4);

                if (!$sid || !stop_matches($sid['d'], $wanted, $like)) {
                    continue;
                }

                $arr = pb_first($sf, 2);
                $dep = pb_first($sf, 3);

                $a = $arr ? decode_event($arr['d']) : ['delay' => null, 'time' => null];
                $d = $dep ? decode_event($dep['d']) : ['delay' => null, 'time' => null];
                $when = $a['time'] ?? $d['time'];

                $stops[] = [
                    'stop_id' => $sid['d'],
                    'arrival_time' => $a['time'],
                    'departure_time' => $d['time'],
                    'delay' => $a['delay'] ?? $d['delay'],
                    'ora' => $when ? date('H:i', $when) : null,
                    'minuti' => $when ? (int) ceil(($when - time()) / 60) : null,
                ];
            }
        }

        if ($stops) {
            $res[] = [
                'trip' => $trip,
                'stops' => $stops,
            ];
        }
    }

    return $res;
}

// ---------- Integrazione ViaggiaTreno -> GTFS-RT (.pb) ----------

function pb_encode_varint(int $v): string
{
    $out = '';

    while ($v >= 0x80) {
        $out .= chr(($v & 0x7f) | 0x80);
        $v >>= 7;
    }

    return $out . chr($v);
}

function pb_encode_field_varint(int $f, int $v): string
{
    return pb_encode_varint(($f << 3) | 0) . pb_encode_varint($v);
}

function pb_encode_field_bytes(int $f, string $d): string
{
    return pb_encode_varint(($f << 3) | 2)
         . pb_encode_varint(strlen($d))
         . $d;
}

function viaggiatreno_normalize_tipo(string $tipo): string
{
    $tipo = strtolower(trim($tipo));

    return $tipo === 'arrivi' ? 'arrivi' : 'partenze';
}

function viaggiatreno_cache_file(string $stationId, string $tipo): string
{
    $station = preg_replace('/[^A-Za-z0-9]/', '', $stationId);
    $tipo = viaggiatreno_normalize_tipo($tipo);

    return sys_get_temp_dir() . '/viaggiatreno_' . $tipo . '_' . $station . '.json';
}

function viaggiatreno_read_cache(string $cacheFile, int $maxAge): ?array
{
    if (!is_file($cacheFile)) {
        return null;
    }

    if (time() - (int) filemtime($cacheFile) > $maxAge) {
        return null;
    }

    $raw = @file_get_contents($cacheFile);

    if ($raw === false || trim($raw) === '') {
        return null;
    }

    $data = json_decode($raw, true);

    return is_array($data) ? $data : null;
}

function viaggiatreno_request(string $stationId, string $tipo): array
{
    date_default_timezone_set('Europe/Rome');

    $tipo = viaggiatreno_normalize_tipo($tipo);
    $now = time();

    // Formato richiesto:
    // Tue Dec 1 2026 00:04:19 GMT +0100
    $dateStr = date('D M j Y H:i:s', $now) . ' GMT ' . date('O', $now);

    $url = 'http://www.viaggiatreno.it/infomobilita/resteasy/viaggiatreno/'
         . $tipo . '/'
         . rawurlencode($stationId) . '/'
         . rawurlencode($dateStr);

    $attempts = 0;
    $lastCode = 0;
    $lastError = '';
    $lastBody = '';

    while ($attempts < 2) {
        $attempts++;

        $ch = curl_init($url);

        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
            CURLOPT_ENCODING => '',
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,

            CURLOPT_HTTPHEADER => [
                'User-Agent: Mozilla/5.0 (Linux; Android 13; Pixel 7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Mobile Safari/537.36',
                'Accept: application/json, text/plain, */*',
                'Accept-Language: it-IT,it;q=0.9,en;q=0.8',
                'Referer: http://www.viaggiatreno.it/infomobilita/',
                'Origin: http://www.viaggiatreno.it',
                'Connection: keep-alive',
            ],
        ]);

        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);

        $lastCode = $code;
        $lastError = $error;
        $lastBody = (string) $body;

        // 200: anche [] è una risposta valida
        if ($body !== false && $code === 200) {
            $trains = json_decode($body, true);

            if (is_array($trains)) {
                return $trains;
            }

            break;
        }

        // 403, 429 e 5xx: un solo retry dopo 1 secondo
        if ($code === 403 || $code === 429 || $code >= 500) {
            sleep(1);
            continue;
        }

        break;
    }

    fail(502, [
        'error' => 'Viaggiatreno non raggiungibile',
        'tipo' => $tipo,
        'http_code' => $lastCode,
        'curl_error' => $lastError,
        'url' => $url,
        'response_preview' => mb_substr($lastBody, 0, 300),
    ]);
}

function viaggiatreno_to_pb(array $trains, string $stationId, string $tipo): string
{
    $tipo = viaggiatreno_normalize_tipo($tipo);
    $now = time();

    $header = pb_encode_field_bytes(1, '2.0')
            . pb_encode_field_varint(3, $now);

    $entities = '';

    foreach ($trains as $t) {
        if (!is_array($t)) {
            continue;
        }

        $num = trim((string) ($t['numeroTreno'] ?? ''));
        $cat = trim((string) ($t['categoria'] ?? ''));

        if ($num === '') {
            continue;
        }

        $label = $cat !== '' ? "{$cat} {$num}" : $num;

        if ($tipo === 'arrivi') {
            $schedMs = (int) ($t['orarioArrivo'] ?? 0);
        } else {
            $schedMs = (int) ($t['orarioPartenza'] ?? 0);
        }

        if ($schedMs <= 0) {
            continue;
        }

        $delaySec = max(0, (int) ($t['ritardo'] ?? 0)) * 60;
        $realTime = (int) round($schedMs / 1000) + $delaySec;

        $tripDesc = pb_encode_field_bytes(1, $num)
                  . pb_encode_field_bytes(5, $label);

        $event = pb_encode_field_varint(1, $delaySec)
               . pb_encode_field_varint(2, $realTime);

        $stopTimeUpdate = pb_encode_field_bytes(3, $event)
                        . pb_encode_field_bytes(4, $stationId);

        $tripUpdate = pb_encode_field_bytes(1, $tripDesc)
                    . pb_encode_field_bytes(2, $stopTimeUpdate);

        $entity = pb_encode_field_bytes(1, 'vt_' . $tipo . '_' . $num)
                . pb_encode_field_bytes(3, $tripUpdate);

        $entities .= pb_encode_field_bytes(2, $entity);
    }

    return $header . $entities;
}

function fetch_viaggiatreno(string $stationId, string $tipo = 'partenze', bool $asJson = false)
{
    $stationId = strtoupper(trim($stationId));
    $tipo = viaggiatreno_normalize_tipo($tipo);

    if (!preg_match('/^[SN]\d{5}$/', $stationId)) {
        fail(400, [
            'error' => 'Codice stazione ViaggiaTreno non valido',
            'ricevuto' => $stationId,
            'formato_atteso' => 'S01700 oppure N00001',
        ]);
    }

    $cacheFile = viaggiatreno_cache_file($stationId, $tipo);

    // 1. Cache fresca: 30 secondi
    $cached = viaggiatreno_read_cache($cacheFile, VIAGGIATRENO_CACHE_TTL);

    if ($cached !== null) {
        return $asJson
            ? $cached
            : viaggiatreno_to_pb($cached, $stationId, $tipo);
    }

    // 2. Chiamata a ViaggiaTreno
    try {
        $trains = viaggiatreno_request($stationId, $tipo);

        file_put_contents(
            $cacheFile,
            json_encode($trains, JSON_UNESCAPED_UNICODE),
            LOCK_EX
        );

        return $asJson
            ? $trains
            : viaggiatreno_to_pb($trains, $stationId, $tipo);
    } catch (Throwable $e) {
        // 3. Fallback: cache non più fresca ma utile fino a 10 minuti
        $fallback = viaggiatreno_read_cache($cacheFile, VIAGGIATRENO_FALLBACK_TTL);

        if ($fallback !== null) {
            return $asJson
                ? $fallback
                : viaggiatreno_to_pb($fallback, $stationId, $tipo);
        }

        fail(502, [
            'error' => 'ViaggiaTreno non raggiungibile e nessuna cache disponibile',
            'dettaglio' => $e->getMessage(),
            'tipo' => $tipo,
            'stazione' => $stationId,
        ]);
    }
}

// ---------- Scelta del feed ----------

$feed = strtolower($_GET['feed'] ?? '');

if ($feed === '' && !empty($_SERVER['PATH_INFO'])) {
    $segments = explode('/', trim($_SERVER['PATH_INFO'], '/'));
    $feed = strtolower(end($segments));
}

if ($feed === '') {
    fail(400, [
        'error' => 'Missing feed parameter',
        'usage' => '?feed=autoguidovie_lombardia&stops=ID',
        'available' => array_keys($FEEDS),
    ]);
}

if ($feed === 'viaggiatreno') {
    $station = trim($_GET['stops'] ?? '');
    $tipo = strtolower(trim($_GET['tipo'] ?? 'partenze'));

    if ($station === '') {
        fail(400, [
            'error' => 'Specifica il codice stazione ViaggiaTreno in &stops=',
            'esempi' => [
                'partenze Milano Centrale' => '?feed=viaggiatreno&stops=S01700&tipo=partenze&format=json',
                'arrivi Milano Centrale' => '?feed=viaggiatreno&stops=S01700&tipo=arrivi&format=json',
            ],
        ]);
    }

    if (!in_array($tipo, ['partenze', 'arrivi'], true)) {
        fail(400, [
            'error' => 'Parametro tipo non valido',
            'ricevuto' => $tipo,
            'valori_validi' => ['partenze', 'arrivi'],
        ]);
    }

    if (($_GET['format'] ?? '') === 'json') {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-cache');
        echo json_encode(
            fetch_viaggiatreno($station, $tipo, true),
            JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT
        );
        exit;
    }

    $pb = fetch_viaggiatreno($station, $tipo, false);

    header('Content-Type: application/x-protobuf');
    header('Cache-Control: no-cache, no-store, must-revalidate');
    header('Content-Length: ' . strlen($pb));
    echo $pb;
    exit;
}

$remote_url = $FEEDS[$feed] ?? null;

if (!$remote_url) {
    fail(404, [
        'error' => 'Unknown feed',
        'requested' => $feed,
        'available' => array_keys($FEEDS),
    ]);
}

// ---------- Download con cache ----------

$cache_file = sys_get_temp_dir() . '/gtfsrt_' . preg_replace('/[^a-z0-9_]/', '', $feed) . '.pb';
$body = false;
$http_code = 200;
$curl_error = '';

if (is_file($cache_file) && time() - filemtime($cache_file) < CACHE_TTL) {
    $body = file_get_contents($cache_file);
}

if ($body === false) {
    $ch = curl_init($remote_url);

    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 5,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_ENCODING => '',
        CURLOPT_USERAGENT => 'GTFS-RT-Proxy/2.0',
    ]);

    $auth = getenv('FEED_AUTH_' . strtoupper($feed));

    if ($auth) {
        curl_setopt($ch, CURLOPT_HTTPAUTH, CURLAUTH_BASIC);
        curl_setopt($ch, CURLOPT_USERPWD, $auth);
    }

    $body = curl_exec($ch);
    $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curl_error = curl_error($ch);
    curl_close($ch);

    if ($body !== false && $http_code === 200 && $body !== '') {
        file_put_contents($cache_file, $body, LOCK_EX);
    } elseif (is_file($cache_file)) {
        // Se il feed è momentaneamente giù, usa la copia precedente
        $body = file_get_contents($cache_file);
        $http_code = 200;
    } else {
        $body = false;
    }
}

if ($body === false || $http_code !== 200) {
    fail(502, [
        'error' => 'Failed to fetch feed',
        'http_code' => $http_code,
        'curl_error' => $curl_error,
        'remote_url' => $remote_url,
    ]);
}

// ---------- Elaborazione ----------

$wanted = array_values(array_filter(
    array_map('trim', explode(',', $_GET['stops'] ?? '')),
    'strlen'
));

$like = isset($_GET['like']);

try {
    if (isset($_GET['sample'])) {
        [, $entities] = parse_feed($body);
        $ids = [];

        foreach ($entities as $e) {
            foreach (entity_stop_ids($e['tu']) as $sid) {
                $ids[$sid] = true;

                if (count($ids) >= 40) {
                    break 2;
                }
            }
        }

        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'feed' => $feed,
            'entities' => count($entities),
            'stop_ids_esempio' => array_keys($ids),
        ], JSON_PRETTY_PRINT);
        exit;
    }

    if ($wanted && ($_GET['format'] ?? '') === 'json') {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-cache');

        echo json_encode([
            'feed' => $feed,
            'aggiornato' => date('H:i:s'),
            'corse' => feed_to_json($body, $wanted, $like),
        ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        exit;
    }

        if ($wanted) {
        $body = filter_feed($body, $wanted, $like);
    }

    header('Content-Type: application/x-protobuf');
    header('Cache-Control: no-cache, no-store, must-revalidate');
    header('Content-Length: ' . strlen($body));
    echo $body;
    exit;
} catch (Throwable $e) {
    fail(500, [
        'error' => 'Errore nel parsing del feed',
        'dettaglio' => $e->getMessage(),
        'feed' => $feed,
    ]);
}
