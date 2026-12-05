<?php
// Mazbar, version OVH : relais sécurisé entre la caisse et l'API Cloud de SumUp (terminal Solo).
// Même fonctionnement que netlify/functions/sumup.js : les clés restent sur le serveur.
declare(strict_types=1);
require __DIR__ . '/lib.php';

const SUMUP_API = 'https://api.sumup.com';
const UUID_RE = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';
const READER_CACHE_SECONDS = 3600;

function need(string ...$names): void
{
    foreach ($names as $n) {
        if (env($n) === '') throw fail(500, 'config', "Configuration serveur incomplète : la variable $n est manquante.");
    }
}

function sumup(string $method, string $path, ?array $body = null)
{
    $ch = curl_init(SUMUP_API . $path);
    $headers = ['Authorization: Bearer ' . env('SUMUP_API_KEY'), 'Content-Type: application/json', 'Accept: application/json'];
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT => 20,
    ]);
    if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_out($body));
    $text = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($text === false) throw fail(502, 'sumup_unreachable', 'SumUp injoignable depuis le serveur : ' . $err);
    $data = $text !== '' ? json_decode($text, true) : null;
    if ($status < 200 || $status >= 300) {
        $type = is_array($data) ? (string) ($data['type'] ?? '') : '';
        $detail = is_array($data) ? (string) ($data['detail'] ?? $data['title'] ?? '') : '';
        if ($detail === '') $detail = "Erreur SumUp $status";
        if ($status === 401 || $status === 403) throw fail(502, 'sumup_auth', 'SumUp a refusé la clé API (clé invalide ou droits insuffisants).');
        if ($status === 404) throw fail(404, 'not_found', "Ressource introuvable chez SumUp (vérifiez le code marchand et l'appairage du Solo).");
        if ($status === 422 && preg_match('/offline/i', "$type $detail")) throw fail(409, 'reader_offline', "Le Solo est hors ligne : vérifiez qu'il est allumé, branché et connecté (Wi-Fi ou 4G).");
        if ($status === 409) throw fail(409, 'conflict', 'Le Solo est occupé par un autre paiement. Patientez une minute puis réessayez.');
        throw fail(502, 'sumup_error', "SumUp a refusé la demande : $detail");
    }
    return $data;
}

function merchant(): string
{
    return rawurlencode(env('SUMUP_MERCHANT_CODE'));
}

function reader_cache_file(): string
{
    return private_dir() . '/donnees/solo-id.txt';
}

function reader_id(): string
{
    if (env('SUMUP_READER_ID') !== '') return env('SUMUP_READER_ID');
    $f = reader_cache_file();
    if (is_file($f) && time() - (int) filemtime($f) < READER_CACHE_SECONDS) {
        $id = trim((string) file_get_contents($f));
        if ($id !== '') return $id;
    }
    $list = sumup('GET', '/v0.1/merchants/' . merchant() . '/readers');
    foreach ((is_array($list) ? ($list['items'] ?? []) : []) as $x) {
        $model = $x['device']['model'] ?? '';
        if (($x['status'] ?? '') === 'paired' && ($model === 'solo' || $model === 'virtual-solo')) {
            if (is_dir(dirname($f))) @file_put_contents($f, (string) $x['id'], LOCK_EX);
            return (string) $x['id'];
        }
    }
    throw fail(404, 'no_reader', "Aucun Solo appairé à ce compte SumUp. Appairez-le depuis les Réglages de la caisse.");
}

function uuid4(): string
{
    $b = random_bytes(16);
    $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
    $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
}

function reader_path(): string
{
    return '/v0.1/merchants/' . merchant() . '/readers/' . rawurlencode(reader_id());
}

$actions = [
    'checkout' => function (array $input): array {
        need('SUMUP_MERCHANT_CODE', 'SUMUP_API_KEY', 'SUMUP_AFFILIATE_KEY', 'SUMUP_APP_ID');
        $max = (int) env('MAX_AMOUNT_CENTS');
        if ($max <= 0) $max = 100000;
        $amount = $input['amount'] ?? null;
        if (!is_int($amount) || $amount < 1 || $amount > $max) throw fail(400, 'bad_amount', 'Montant invalide.');
        $description = str($input['description'] ?? '', 100);
        if ($description === '') $description = 'Commande';
        $reference = uuid4();
        $out = sumup('POST', reader_path() . '/checkout', [
            'total_amount' => ['currency' => 'EUR', 'minor_unit' => 2, 'value' => $amount],
            'description' => $description,
            'affiliate' => ['app_id' => env('SUMUP_APP_ID'), 'key' => env('SUMUP_AFFILIATE_KEY'), 'foreign_transaction_id' => $reference],
        ]);
        $d = is_array($out) ? ($out['data'] ?? []) : [];
        if (empty($d['checkout_id'])) throw fail(502, 'sumup_error', 'Réponse inattendue de SumUp.');
        return ['checkout_id' => $d['checkout_id'], 'client_transaction_id' => $d['client_transaction_id'] ?? '', 'reference' => $reference];
    },

    'status' => function (array $input): array {
        need('SUMUP_MERCHANT_CODE', 'SUMUP_API_KEY');
        $id = str($input['checkout_id'] ?? '', 64);
        if (!preg_match(UUID_RE, $id)) throw fail(400, 'bad_id', 'Identifiant de paiement invalide.');
        $out = sumup('GET', reader_path() . '/checkout/' . $id);
        $d = is_array($out) ? ($out['data'] ?? []) : [];
        return [
            'status' => $d['status'] ?? 'pending',
            'payment_status' => $d['payment_status'] ?? null,
            'failure_reason' => $d['payment_failure_reason'] ?? null,
            'client_transaction_id' => $d['client_transaction_id'] ?? null,
        ];
    },

    'cancel' => function (): array {
        need('SUMUP_MERCHANT_CODE', 'SUMUP_API_KEY');
        sumup('POST', reader_path() . '/terminate');
        return ['ok' => true];
    },

    'reader' => function (): array {
        need('SUMUP_MERCHANT_CODE', 'SUMUP_API_KEY');
        $info = sumup('GET', reader_path());
        $st = [];
        try {
            $s = sumup('GET', reader_path() . '/status');
            $st = is_array($s) ? ($s['data'] ?? []) : [];
        } catch (ApiError $e) { /* le statut détaillé demande un firmware récent : on continue sans */ }
        $battery = $st['battery_level'] ?? null;
        return [
            'name' => is_array($info) ? ($info['name'] ?? null) : null,
            'paired' => is_array($info) && ($info['status'] ?? '') === 'paired',
            'online' => isset($st['status']) ? $st['status'] === 'ONLINE' : null,
            'state' => $st['state'] ?? null,
            'battery' => is_int($battery) || is_float($battery) ? (int) round($battery) : null,
            'connection' => $st['connection_type'] ?? null,
        ];
    },

    'pair' => function (array $input): array {
        need('SUMUP_MERCHANT_CODE', 'SUMUP_API_KEY');
        $code = strtoupper(trim(str($input['pairing_code'] ?? '', 40)));
        if (!preg_match('/^[A-Z0-9]{8,9}$/', $code)) throw fail(400, 'bad_code', "Le code d'appairage compte 8 ou 9 caractères (lettres et chiffres).");
        $name = str($input['name'] ?? '', 60);
        if ($name === '') $name = 'Caisse';
        $out = sumup('POST', '/v0.1/merchants/' . merchant() . '/readers', ['pairing_code' => $code, 'name' => $name]);
        @unlink(reader_cache_file());
        return ['id' => $out['id'] ?? null, 'status' => $out['status'] ?? null, 'name' => $out['name'] ?? null];
    },
];

$input = read_request();
if ($input === null) return;
$fn = $actions[(string) ($input['action'] ?? '')] ?? null;
if ($fn === null) { reply(400, ['error' => 'Action inconnue.', 'code' => 'bad_action']); return; }
try {
    reply(200, $fn($input));
} catch (ApiError $e) {
    reply($e->status, ['error' => $e->getMessage(), 'code' => $e->apiCode]);
} catch (Throwable $e) {
    error_log('mazbar sumup: ' . $e);
    reply(500, ['error' => 'Erreur interne.', 'code' => 'internal']);
}
