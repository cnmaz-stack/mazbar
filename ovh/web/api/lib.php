<?php
// Mazbar, version OVH : outils communs aux deux points d'accès (api/sumup.php et api/data.php).
// Ce fichier ne produit rien s'il est appelé seul ; le .htaccess en bloque de toute façon l'accès direct.
declare(strict_types=1);

if (PHP_SAPI !== 'cli' && basename($_SERVER['SCRIPT_FILENAME'] ?? '') === 'lib.php') {
    http_response_code(404);
    exit;
}

final class ApiError extends Exception
{
    public int $status;
    public string $apiCode;
    public array $extra;

    public function __construct(int $status, string $code, string $message, array $extra = [])
    {
        parent::__construct($message);
        $this->status = $status;
        $this->apiCode = $code;
        $this->extra = $extra;
    }
}

function fail(int $status, string $code, string $message, array $extra = []): ApiError
{
    return new ApiError($status, $code, $message, $extra);
}

// Dossier privé (hors du site web) : configuration secrète et données.
// Par défaut : le dossier « mazbar-prive » placé à côté du dossier du site.
function private_dir(): string
{
    $env = getenv('MAZBAR_PRIVE');
    $dir = ($env !== false && $env !== '') ? $env : dirname(__DIR__, 2) . '/mazbar-prive';
    return rtrim($dir, '/');
}

function config(): array
{
    static $cfg = null;
    if ($cfg !== null) return $cfg;
    $file = private_dir() . '/config.php';
    $cfg = [];
    if (is_file($file)) {
        try {
            $r = require $file;
            if (is_array($r)) $cfg = $r;
            else $GLOBALS['MAZBAR_CONFIG_ERROR'] = "il ne renvoie pas la liste des réglages (les lignes « return [ » et « ]; » ont-elles été modifiées ?)";
        } catch (Throwable $e) {
            // On ne donne que le numéro de ligne : le message de PHP pourrait contenir une clé secrète.
            $GLOBALS['MAZBAR_CONFIG_ERROR'] = 'erreur de syntaxe ligne ' . $e->getLine()
                . " (vérifiez les apostrophes ' autour des valeurs et la virgule en fin de ligne)";
        }
    }
    return $cfg;
}

// Lit une valeur de configuration : config.php d'abord, variable d'environnement ensuite.
function env(string $name): string
{
    $cfg = config();
    if (isset($cfg[$name]) && is_scalar($cfg[$name])) return trim((string) $cfg[$name]);
    $v = getenv($name);
    return $v === false ? '' : trim($v);
}

function reply(int $status, $body): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

function header_value(string $name): string
{
    $key = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
    return isset($_SERVER[$key]) ? (string) $_SERVER[$key] : '';
}

// Contrôle commun : méthode POST et code d'accès de la caisse (en-tête x-caisse-token = CAISSE_TOKEN).
// Renvoie le corps JSON décodé, ou null si une réponse d'erreur a déjà été envoyée.
function read_request(): ?array
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        reply(405, ['error' => 'Méthode non autorisée.', 'code' => 'method']);
        return null;
    }
    $expected = env('CAISSE_TOKEN');
    if (!empty($GLOBALS['MAZBAR_CONFIG_ERROR'])) {
        reply(500, ['error' => 'Le fichier mazbar-prive/config.php est illisible : ' . $GLOBALS['MAZBAR_CONFIG_ERROR'] . '.', 'code' => 'config']);
        return null;
    }
    if ($expected === '' || !hash_equals($expected, header_value('x-caisse-token'))) {
        reply(401, ['error' => "Code d'accès de la caisse incorrect ou non configuré.", 'code' => 'bad_token']);
        return null;
    }
    $raw = file_get_contents('php://input');
    $input = json_decode($raw === false ? '' : $raw, true);
    if (!is_array($input)) {
        reply(400, ['error' => 'Requête illisible.', 'code' => 'bad_json']);
        return null;
    }
    $GLOBALS['MAZBAR_RAW_BODY'] = $raw;
    return $input;
}

// Équivalent de String(v).slice(0, n) côté JavaScript.
function str($v, int $max): string
{
    if (is_bool($v)) $s = $v ? 'true' : 'false';
    elseif (is_scalar($v)) $s = (string) $v;
    else $s = '';
    return mb_substr($s, 0, $max, 'UTF-8');
}

// Équivalent de la fonction int() de la version Netlify : entier dans [min, max], sinon null.
function int_in($v, int $min, int $max): ?int
{
    if (is_int($v)) $n = $v;
    elseif (is_float($v) && is_finite($v) && floor($v) === $v) $n = (int) $v;
    elseif (is_string($v) && preg_match('/^\s*-?\d+\s*$/', $v)) $n = (int) trim($v);
    else return null;
    return ($n >= $min && $n <= $max) ? $n : null;
}

function json_out($v): string
{
    return json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}
