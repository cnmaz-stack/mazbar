<?php
// Mazbar, version OVH : base de données de la caisse.
// Même fonctionnement que netlify/functions/data.mjs, mais les données sont des fichiers JSON
// rangés dans le dossier privé « mazbar-prive/donnees » (hors du site web), au lieu de Netlify Blobs :
//   config.json, catalogue.json, orders/AAAA-MM-JJ/<caisse>.json, pointages/AAAA-MM-JJ.json
//
// Accès :
//  - tout appel exige le code d'accès de la caisse (en-tête x-caisse-token = CAISSE_TOKEN) ;
//  - les actions « admin » exigent en plus l'empreinte du code administrateur (en-tête x-admin-hash),
//    vérifiée par le serveur ; 5 essais ratés verrouillent l'espace admin 5 minutes.
declare(strict_types=1);
require __DIR__ . '/lib.php';

const DAY_RE = '/^\d{4}-\d{2}-\d{2}$/';
const ID_RE = '/^[A-Za-z0-9_-]{6,64}$/';
const HASH_RE = '/^[A-Za-z0-9:_-]{4,100}$/';
const LOCK_AFTER = 5;
const LOCK_MS = 5 * 60 * 1000;
const MAX_CATALOGUE_BYTES = 200 * 1024;
const MAX_POINTAGE_BYTES = 100 * 1024;
const LIST_LIMIT = 1500;
const LIST_BYTES = 4 * 1024 * 1024;

// --- stockage : un fichier JSON par clé, écritures atomiques, verrou par clé -----------------------
final class Store
{
    private string $dir;

    public function __construct(string $dir)
    {
        if (!is_dir($dir) && !@mkdir($dir, 0700, true)) {
            throw new RuntimeException("Dossier de données impossible à créer : $dir");
        }
        $this->dir = $dir;
    }

    private function path(string $key): string
    {
        if (!preg_match('#^[a-z0-9][a-z0-9/_-]*$#', $key) || strpos($key, '..') !== false) {
            throw new RuntimeException("Clé invalide : $key");
        }
        return $this->dir . '/' . $key . '.json';
    }

    public function get(string $key)
    {
        $p = $this->path($key);
        if (!is_file($p)) return null;
        $txt = file_get_contents($p);
        return $txt === false ? null : json_decode($txt, true);
    }

    public function set(string $key, $value): void
    {
        $p = $this->path($key);
        $d = dirname($p);
        if (!is_dir($d) && !@mkdir($d, 0700, true) && !is_dir($d)) throw new RuntimeException("Dossier impossible à créer : $d");
        $tmp = $p . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (file_put_contents($tmp, json_out($value)) === false || !rename($tmp, $p)) {
            @unlink($tmp);
            throw new RuntimeException("Écriture impossible : $key");
        }
    }

    // Lecture, modification, écriture sous verrou exclusif : deux tablettes ne s'écrasent pas.
    // $mutate reçoit la valeur actuelle (ou null) et renvoie la nouvelle, ou null pour ne rien changer.
    public function update(string $key, callable $mutate): bool
    {
        $locks = $this->dir . '/.verrous';
        if (!is_dir($locks)) @mkdir($locks, 0700, true);
        $fh = fopen($locks . '/' . md5($key) . '.lock', 'c');
        if ($fh === false || !flock($fh, LOCK_EX)) throw fail(409, 'conflict', 'Écriture simultanée : réessayez dans un instant.');
        try {
            $next = $mutate($this->get($key));
            if ($next === null) return false;
            $this->set($key, $next);
            return true;
        } finally {
            flock($fh, LOCK_UN);
            fclose($fh);
        }
    }

    public function delete(string $key): void
    {
        @unlink($this->path($key));
    }

    /** @return string[] les clés des commandes, triées */
    public function orderKeys(): array
    {
        $files = glob($this->dir . '/orders/*/*.json') ?: [];
        $keys = [];
        foreach ($files as $f) $keys[] = substr($f, strlen($this->dir) + 1, -5);
        sort($keys);
        return $keys;
    }
}

function paris_day(int $ms): string
{
    $d = new DateTime('@' . intdiv($ms, 1000));
    $d->setTimezone(new DateTimeZone('Europe/Paris'));
    return $d->format('Y-m-d');
}

function slug($s): string
{
    $s = str($s, 200);
    if (class_exists('Normalizer')) {
        $s = preg_replace('/\p{Mn}+/u', '', Normalizer::normalize($s, Normalizer::FORM_D)) ?? $s;
    } elseif (function_exists('iconv')) {
        $t = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s);
        if ($t !== false) $s = $t;
    }
    $s = strtolower($s);
    $s = preg_replace('/[^a-z0-9]+/', '-', $s) ?? '';
    $s = substr(trim($s, '-'), 0, 30);
    return $s !== '' ? $s : 'caisse';
}

function now_ms(): int
{
    return (int) floor(microtime(true) * 1000);
}

function read_config(Store $store): array
{
    $c = $store->get('config');
    return is_array($c) ? $c : [];
}

function bump_fails(Store $store): array
{
    $state = [];
    $store->update('config', function ($cfg) use (&$state) {
        $c = is_array($cfg) ? $cfg : [];
        $now = now_ms();
        $c['fails'] = (int) ($c['fails'] ?? 0) + 1;
        if ($c['fails'] >= LOCK_AFTER) { $c['lockedUntil'] = $now + LOCK_MS; $c['fails'] = 0; }
        $state = [
            'remaining' => max(0, LOCK_AFTER - $c['fails']),
            'locked' => !empty($c['lockedUntil']) && $c['lockedUntil'] > $now,
        ];
        return $c;
    });
    return $state;
}

function assert_not_locked(array $cfg): void
{
    $left = (int) ($cfg['lockedUntil'] ?? 0) - now_ms();
    if ($left > 0) throw fail(429, 'locked', "Trop d'essais : réessayez dans quelques minutes.", ['retryAfter' => (int) ceil($left / 1000)]);
}

function require_admin(Store $store): array
{
    $cfg = read_config($store);
    if (empty($cfg['pinHash'])) throw fail(403, 'no_pin', "Créez d'abord un code administrateur.");
    assert_not_locked($cfg);
    $got = header_value('x-admin-hash');
    if ($got === '') throw fail(403, 'admin_required', 'Code administrateur requis.'); // pas une tentative : rien n'est compté
    if (!hash_equals((string) $cfg['pinHash'], $got)) {
        bump_fails($store);
        throw fail(403, 'admin_required', 'Code administrateur requis.');
    }
    return $cfg;
}

// --- validation ------------------------------------------------------------------------------------
function clean_order($id, $o): array
{
    if (!preg_match(ID_RE, str($id, 100))) throw fail(400, 'bad_order', 'Identifiant de commande invalide.');
    if (!is_array($o) || !isset($o['items']) || !is_array($o['items']) || !array_is_list_compat($o['items'])
        || count($o['items']) < 1 || count($o['items']) > 80) {
        throw fail(400, 'bad_order', 'Commande invalide.');
    }
    $ts = int_in($o['ts'] ?? null, 1500000000000, 4000000000000);
    $total = int_in($o['total'] ?? null, 0, 100000000);
    if ($ts === null || $total === null) throw fail(400, 'bad_order', 'Commande invalide.');
    $items = [];
    foreach ($o['items'] as $i) {
        $qty = int_in(is_array($i) ? ($i['qty'] ?? null) : null, 1, 9999);
        $price = int_in(is_array($i) ? ($i['price'] ?? null) : null, 0, 10000000);
        if ($qty === null || $price === null) throw fail(400, 'bad_order', 'Ligne de commande invalide.');
        $items[] = ['name' => str($i['name'] ?? '', 60), 'qty' => $qty, 'price' => $price];
    }
    return [
        'id' => (string) $id,
        'n' => int_in($o['n'] ?? null, 0, 100000000) ?? 0,
        'ts' => $ts,
        'items' => $items,
        'total' => $total,
        'method' => str($o['method'] ?? '', 40),
        'paid' => int_in($o['paid'] ?? null, 0, 100000000) ?? 0,
        'change' => int_in($o['change'] ?? null, 0, 100000000) ?? 0,
        'ref' => str($o['ref'] ?? '', 64),
        'device' => str($o['device'] ?? '', 40),
    ];
}

function array_is_list_compat(array $a): bool
{
    return $a === [] || array_keys($a) === range(0, count($a) - 1);
}

function clean_catalogue($c): array
{
    if (!is_array($c) || !isset($c['categories'], $c['drinks']) || !is_array($c['categories']) || !is_array($c['drinks'])
        || !array_is_list_compat($c['categories']) || !array_is_list_compat($c['drinks']) || count($c['categories']) === 0) {
        throw fail(400, 'bad_catalogue', 'Catalogue invalide.');
    }
    $cats = [];
    foreach (array_slice($c['categories'], 0, 60) as $x) {
        $x = is_array($x) ? $x : [];
        $cats[] = ['id' => str($x['id'] ?? '', 40), 'label' => str($x['label'] ?? '', 40), 'ico' => str($x['ico'] ?? '', 8), 'tint' => str($x['tint'] ?? '', 40)];
    }
    $drinks = [];
    foreach (array_slice($c['drinks'], 0, 1000) as $d) {
        $d = is_array($d) ? $d : [];
        $drinks[] = [
            'id' => str($d['id'] ?? '', 40),
            'cat' => str($d['cat'] ?? '', 40),
            'name' => str($d['name'] ?? '', 60),
            'ico' => str($d['ico'] ?? '', 8),
            'price' => int_in($d['price'] ?? null, 0, 100000000) ?? 0,
            'active' => !(array_key_exists('active', $d) && $d['active'] === false),
        ];
    }
    $out = ['categories' => $cats, 'drinks' => $drinks, 'device' => str($c['device'] ?? '', 40)];
    if (strlen(json_out($out)) > MAX_CATALOGUE_BYTES) throw fail(413, 'too_big', 'Catalogue trop volumineux.');
    return $out;
}

// --- actions ---------------------------------------------------------------------------------------
$actions = [
    'ping' => fn () => ['ok' => true],

    'config_get' => function (Store $store) {
        $cfg = read_config($store);
        return ['pinSet' => !empty($cfg['pinHash']), 'deviceName' => (string) ($cfg['deviceName'] ?? '')];
    },

    'settings_put' => function (Store $store, array $input) {
        $deviceName = mb_substr(trim(str($input['deviceName'] ?? '', 200)), 0, 40, 'UTF-8');
        if ($deviceName === '') throw fail(400, 'bad_name', 'Nom de caisse vide.');
        $store->update('config', fn ($cfg) => array_merge(is_array($cfg) ? $cfg : [], ['deviceName' => $deviceName]));
        return ['ok' => true];
    },

    'pin_check' => function (Store $store, array $input) {
        $hash = str($input['hash'] ?? '', 200);
        if (!preg_match(HASH_RE, $hash)) throw fail(400, 'bad_hash', 'Code invalide.');
        $cfg = read_config($store);
        if (empty($cfg['pinHash'])) return ['ok' => false, 'noPin' => true];
        assert_not_locked($cfg);
        if (hash_equals((string) $cfg['pinHash'], $hash)) {
            if (!empty($cfg['fails']) || !empty($cfg['lockedUntil'])) {
                $store->update('config', fn ($c) => array_merge(is_array($c) ? $c : [], ['fails' => 0, 'lockedUntil' => 0]));
            }
            return ['ok' => true];
        }
        $st = bump_fails($store);
        if ($st['locked']) throw fail(429, 'locked', "Trop d'essais : réessayez dans quelques minutes.", ['retryAfter' => (int) ceil(LOCK_MS / 1000)]);
        return ['ok' => false, 'remaining' => $st['remaining']];
    },

    'pin_set' => function (Store $store, array $input) {
        $hash = str($input['hash'] ?? '', 200);
        if (!preg_match(HASH_RE, $hash)) throw fail(400, 'bad_hash', 'Code invalide.');
        $cfg = read_config($store);
        if (!empty($cfg['pinHash'])) require_admin($store); // changer un code existant : il faut connaître l'ancien
        $store->update('config', fn ($c) => array_merge(is_array($c) ? $c : [], ['pinHash' => $hash, 'fails' => 0, 'lockedUntil' => 0]));
        return ['ok' => true];
    },

    'catalogue_get' => function (Store $store) {
        $data = $store->get('catalogue');
        return $data ? ['exists' => true, 'data' => $data] : ['exists' => false];
    },

    'catalogue_put' => function (Store $store, array $input) {
        require_admin($store);
        $clean = clean_catalogue($input['catalogue'] ?? null);
        $wanted = int_in(is_array($input['catalogue'] ?? null) ? ($input['catalogue']['ts'] ?? null) : null, 0, 4000000000000) ?? now_ms();
        $ts = 0;
        $store->update('catalogue', function ($cur) use ($clean, $wanted, &$ts) {
            // la version ne recule jamais, même si l'heure d'une tablette est décalée
            $ts = max($wanted, (int) (is_array($cur) ? ($cur['ts'] ?? 0) : 0) + 1);
            return $clean + ['ts' => $ts];
        });
        return ['ok' => true, 'ts' => $ts];
    },

    'order_add' => function (Store $store, array $input) {
        $order = clean_order($input['id'] ?? null, $input['order'] ?? null);
        $key = 'orders/' . paris_day($order['ts']) . '/' . slug($order['device']);
        $store->update($key, function ($cur) use ($order) {
            $list = is_array($cur) && isset($cur['orders']) && is_array($cur['orders']) ? $cur['orders'] : [];
            foreach ($list as $x) if (($x['id'] ?? null) === $order['id']) return null; // déjà reçue : on ne duplique pas
            $list[] = $order;
            return ['orders' => $list];
        });
        return ['ok' => true];
    },

    'orders_list' => function (Store $store, array $input) {
        require_admin($store);
        $fromTs = int_in($input['from_ts'] ?? null, 0, 4000000000000) ?? 0;
        $limit = min(int_in($input['limit'] ?? null, 1, LIST_LIMIT) ?? 1000, LIST_LIMIT);
        $byDay = [];
        foreach ($store->orderKeys() as $k) {
            $day = explode('/', $k)[1] ?? '';
            if (!preg_match(DAY_RE, $day)) continue;
            $byDay[$day][] = $k;
        }
        ksort($byDay);
        $fromDay = $fromTs ? paris_day($fromTs) : '0000-00-00';
        $out = [];
        $bytes = 0;
        foreach ($byDay as $day => $keys) {
            if ($day < $fromDay) continue;
            foreach ($keys as $k) {
                $s = $store->get($k);
                foreach ((is_array($s) ? ($s['orders'] ?? []) : []) as $o) {
                    if (($o['ts'] ?? 0) >= $fromTs) { $out[] = $o; $bytes += strlen(json_out($o)); }
                }
            }
            if (count($out) >= $limit || $bytes > LIST_BYTES) break; // on rend des journées entières
        }
        usort($out, fn ($a, $b) => ($a['ts'] ?? 0) <=> ($b['ts'] ?? 0));
        return ['orders' => $out];
    },

    'orders_wipe' => function (Store $store) {
        require_admin($store);
        $keys = $store->orderKeys();
        foreach ($keys as $k) $store->delete($k);
        return ['deleted' => count($keys)];
    },

    'pointage_get' => function (Store $store, array $input) {
        require_admin($store);
        $date = str($input['date'] ?? '', 20);
        if (!preg_match(DAY_RE, $date)) throw fail(400, 'bad_date', 'Date invalide.');
        $data = pointage_object($date);
        return $data !== null ? ['exists' => true, 'data' => $data] : ['exists' => false];
    },

    'pointage_put' => function (Store $store, array $input) {
        require_admin($store);
        $date = str($input['date'] ?? '', 20);
        if (!preg_match(DAY_RE, $date)) throw fail(400, 'bad_date', 'Date invalide.');
        // On relit le corps sans conversion en tableau PHP pour garder la forme exacte de l'objet (« {} » reste « {} »).
        $raw = json_decode($GLOBALS['MAZBAR_RAW_BODY'] ?? '', false);
        $rec = is_object($raw) && isset($raw->rec) ? $raw->rec : null;
        if (!is_object($rec) || strlen(json_out($rec)) > MAX_POINTAGE_BYTES) throw fail(400, 'bad_pointage', 'Pointage invalide.');
        $store->set("pointages/$date", $rec);
        return ['ok' => true];
    },
];

// Relit un pointage en objet (et non en tableau PHP) pour le renvoyer tel qu'il a été enregistré.
function pointage_object(string $date)
{
    $p = private_dir() . "/donnees/pointages/$date.json";
    $txt = is_file($p) ? file_get_contents($p) : false;
    return $txt === false ? null : json_decode($txt, false);
}

// --- point d'entrée -------------------------------------------------------------------------------
$input = read_request();
if ($input === null) return;
$action = $actions[(string) ($input['action'] ?? '')] ?? null;
if ($action === null) { reply(400, ['error' => 'Action inconnue.', 'code' => 'bad_action']); return; }
try {
    $store = new Store(private_dir() . '/donnees');
    reply(200, $action($store, $input));
} catch (ApiError $e) {
    reply($e->status, ['error' => $e->getMessage(), 'code' => $e->apiCode] + $e->extra);
} catch (Throwable $e) {
    error_log('mazbar data: ' . $e);
    reply(500, ['error' => 'Erreur interne de la base de données.', 'code' => 'internal']);
}
